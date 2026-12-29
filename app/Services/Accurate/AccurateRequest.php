<?php

namespace App\Services\Accurate;

use RuntimeException;

/**
 * Panggilan Accurate untuk modul Cash Advance & Project. Melempar exception
 * kalau Accurate menolak, supaya kegagalan tidak dilaporkan sebagai "berhasil".
 */
class AccurateRequest
{
    public static function send(string $method, string $path, ?array $body = null): array
    {
        $client = app(AccurateApiTokenClient::class);
        if (!$client->isConfigured()) {
            throw new RuntimeException(implode(' ', $client->configurationErrorMessages()));
        }

        $response = $client->request($method, $path, $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES));
        $decoded = json_decode((string) ($response['body'] ?? ''), true);

        if ($response['outcome_unknown'] ?? false) {
            throw new RuntimeException('Accurate tidak memberi jawaban yang pasti, transaksi mungkin sudah tercatat. Cek dulu di Accurate sebelum mencoba lagi.');
        }

        if (!($response['ok'] ?? false)) {
            $detail = is_array($decoded) ? ($decoded['d'] ?? $decoded['message'] ?? null) : null;
            $detail = is_array($detail) ? implode(' ', array_filter($detail, 'is_string')) : $detail;

            throw new RuntimeException('Accurate: ' . ($detail ?: ($response['error'] ?? null) ?: 'permintaan ditolak.'));
        }

        return is_array($decoded) ? $decoded : [];
    }
}
