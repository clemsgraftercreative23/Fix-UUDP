<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around Google's Gemini API (generateContent), used to OCR a
 * receipt/invoice photo into a small structured payload (No. Invoice/
 * Receipt + amount). Mirrors FonnteMessenger's shape: config-driven,
 * never throws, logs and returns a failure array instead.
 */
class GeminiOcrClient implements OcrClientInterface
{
    /**
     * Delays (ms) between retries when Gemini reports the model is overloaded --
     * per Google, these spikes are "usually temporary". Kept short enough that
     * 4 attempts at REQUEST_TIMEOUT_SECONDS each plus every delay still lands
     * comfortably under PHP's own max_execution_time (60s on this app's dev
     * server) -- this call runs synchronously inside a controller request, so
     * it must never risk fataling the whole page the way an unbounded Accurate
     * API retry loop once did (see AppServiceProvider::boot()).
     */
    private const RETRY_DELAYS_MS = [1000, 2000, 3000];

    /** Per-attempt curl timeout. Short on purpose: a healthy Gemini response (success or a fast 503 rejection) takes a few seconds -- anything hitting this is a stalled connection, not worth waiting out at the old 45s. */
    private const REQUEST_TIMEOUT_SECONDS = 10;

    private const PROMPT = <<<'PROMPT'
You are reading a receipt or invoice photo for an expense reimbursement system.
Extract exactly five fields and reply with STRICT JSON only, no prose, no markdown
code fences, matching this shape:
{"no_invoice": "<the invoice/receipt/transaction number printed on it, or null if none is visible>", "amount": <the total amount paid as a plain number with no currency symbol or thousands separator, or null if unreadable>, "transaction_date": "<the transaction/checkout date printed on it, formatted as YYYY-MM-DD, or null if unreadable>", "merchant_name": "<the merchant, hotel, or business name printed on it, or null if unreadable>", "currency": "<the 3-letter ISO currency code the amount is in, e.g. IDR/USD/JPY, your best guess from symbols or country context, or null if you cannot tell>"}
If the image is not a receipt/invoice at all, reply with all five fields set to null.
PROMPT;

    public function isConfigured(): bool
    {
        return !empty(config('services.gemini.api_key'));
    }

    /**
     * @return array{ok: bool, no_invoice: ?string, amount: ?float, transaction_date: ?string, merchant_name: ?string, currency: ?string, error: ?string, raw: array}
     */
    public function extract(string $absoluteFilePath, string $mimeType): array
    {
        $apiKey = config('services.gemini.api_key');
        if (empty($apiKey)) {
            return $this->failure('Gemini API key not configured');
        }

        if (!is_file($absoluteFilePath)) {
            return $this->failure('File not found');
        }

        $bytes = @file_get_contents($absoluteFilePath);
        if ($bytes === false) {
            return $this->failure('Unable to read file');
        }

        $base64 = base64_encode($bytes);
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $model = config('services.gemini.ocr_model', 'gemini-3.8-flash');
        $url = $baseUrl . '/models/' . $model . ':generateContent?key=' . urlencode($apiKey);

        $maxAttempts = count(self::RETRY_DELAYS_MS) + 1;
        $result = [];
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($attempt > 0) {
                Log::warning('Gemini OCR: retrying after overloaded response', ['attempt' => $attempt]);
                usleep(self::RETRY_DELAYS_MS[$attempt - 1] * 1000);
            }

            $result = $this->sendRequest($url, $mimeType, $base64);
            if ($result['ok'] || !$this->isOverloaded($result)) {
                return $result;
            }
        }

        // Every attempt hit the same "model overloaded" condition -- give up and let the
        // caller fail open. Google's own guidance is that these spikes are temporary, so
        // this isn't treated as a hard error, just an unavailable-for-now result.
        return $result;
    }

    private function failure(string $error): array
    {
        return [
            'ok' => false,
            'no_invoice' => null,
            'amount' => null,
            'transaction_date' => null,
            'merchant_name' => null,
            'currency' => null,
            'error' => $error,
            'raw' => [],
        ];
    }

    /** Trim a nullable OCR string field, treating blank/the literal "null" as absent. */
    private function nullableString($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        return ($value === '' || strtolower($value) === 'null') ? null : $value;
    }

    /** Gemini reports model overload as HTTP 503 / status "UNAVAILABLE" -- per Google, these spikes are usually temporary and worth a quick retry. */
    private function isOverloaded(array $result): bool
    {
        $raw = $result['raw']['error'] ?? null;
        if (!is_array($raw)) {
            return false;
        }

        return (int) ($raw['code'] ?? 0) === 503 || ($raw['status'] ?? '') === 'UNAVAILABLE';
    }

    private function sendRequest(string $url, string $mimeType, string $base64): array
    {
        try {
            $decoded = \Curl::to($url)
                ->withData([
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                ['text' => self::PROMPT],
                                ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'temperature' => 0,
                    ],
                ])
                ->asJson(true)
                ->withTimeout(self::REQUEST_TIMEOUT_SECONDS)
                ->post();

            if (!is_array($decoded)) {
                Log::warning('Gemini OCR: non-JSON response');
                return $this->failure('Invalid response from OCR service');
            }

            if (isset($decoded['error'])) {
                Log::warning('Gemini OCR: API error', ['error' => $decoded['error']]);
                $message = is_array($decoded['error']) ? ($decoded['error']['message'] ?? 'OCR API error') : (string) $decoded['error'];
                return array_merge($this->failure($message), ['raw' => $decoded]);
            }

            $content = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if (!is_string($content) || $content === '') {
                Log::warning('Gemini OCR: empty content in response', ['finish_reason' => $decoded['candidates'][0]['finishReason'] ?? null]);
                return $this->failure('OCR service returned no content');
            }

            $extracted = $this->extractJsonObject($content);
            if ($extracted === null) {
                Log::warning('Gemini OCR: could not parse JSON from model reply', ['content_length' => strlen($content)]);
                return $this->failure('Could not parse OCR result');
            }

            $noInvoice = $this->nullableString($extracted['no_invoice'] ?? null);

            $amount = isset($extracted['amount']) && is_numeric($extracted['amount'])
                ? (float) $extracted['amount']
                : null;

            $transactionDate = $this->nullableString($extracted['transaction_date'] ?? null);
            if ($transactionDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $transactionDate)) {
                // Model didn't follow the requested YYYY-MM-DD shape closely enough to trust blindly.
                $transactionDate = null;
            }

            $merchantName = $this->nullableString($extracted['merchant_name'] ?? null);

            $currency = $this->nullableString($extracted['currency'] ?? null);
            if ($currency !== null) {
                $currency = strtoupper($currency);
                if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                    $currency = null;
                }
            }

            return [
                'ok' => true,
                'no_invoice' => $noInvoice,
                'amount' => $amount,
                'transaction_date' => $transactionDate,
                'merchant_name' => $merchantName,
                'currency' => $currency,
                'error' => null,
                'raw' => $decoded,
            ];
        } catch (\Throwable $e) {
            Log::error('Gemini OCR: request failed', ['error' => $e->getMessage()]);
            return $this->failure('OCR request failed: ' . $e->getMessage());
        }
    }

    /** Pull the first {...} JSON object out of a model reply that may be wrapped in prose or code fences. */
    private function extractJsonObject(string $content): ?array
    {
        $direct = json_decode(trim($content), true);
        if (is_array($direct)) {
            return $direct;
        }

        if (preg_match('/\{.*\}/s', $content, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
