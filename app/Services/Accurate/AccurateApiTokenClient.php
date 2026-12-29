<?php

namespace App\Services\Accurate;

use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\Log;

class AccurateApiTokenClient
{
    /** @var string */
    protected $host;

    /** @var string */
    protected $token;

    /** @var string */
    protected $signingSecret;

    /** @var string */
    protected $signatureKey;

    /** @var string */
    protected $timezone;

    /** @var string */
    protected $signMode;

    /** @var string */
    protected $applicationName;

    /** @var int */
    protected $timeout;

    /** @var bool */
    protected $verifySsl;

    public function __construct()
    {
        $this->host = (string) config('accurate.host', 'https://zeus.accurate.id');
        if ($this->host === '') {
            $this->host = (string) getenv('ACCURATE_API_HOST');
        }

        $this->token = trim((string) config('accurate.token', ''));
        if ($this->token === '') {
            $this->token = trim((string) getenv('ACCURATE_API_TOKEN'));
        }

        $this->signingSecret = trim((string) config('accurate.signing_secret', ''));
        if ($this->signingSecret === '') {
            $this->signingSecret = trim((string) getenv('ACCURATE_API_SIGNING_SECRET'));
        }

        // Signature key must come from Accurate Application credentials.
        // Do not silently fallback to signing secret because it can produce
        // a valid HMAC format with the wrong key and endless 200+error-body responses.
        $this->signatureKey = trim((string) config('accurate.signature_key', ''));
        if ($this->signatureKey === '') {
            $this->signatureKey = trim((string) getenv('ACCURATE_API_SIGNATURE_KEY'));
        }

        $this->timezone = (string) config('accurate.timezone', 'UTC');
        $this->signMode = (string) config('accurate.sign_mode', 'TIMESTAMP_ONLY');
        $this->applicationName = trim((string) config('accurate.application_name', 'UUDP New'));
        if ($this->applicationName === '') {
            $this->applicationName = trim((string) getenv('ACCURATE_API_APPLICATION_NAME'));
        }
        if ($this->applicationName === '') {
            // Accurate app signature is required for this tenant.
            $this->applicationName = 'UUDP New';
        }
        $this->timeout = (int) config('accurate.timeout', 60);
        $this->verifySsl = (bool) config('accurate.verify_ssl', true);
    }

    /**
     * Whether API Token credentials are configured (non-empty).
     *
     * @return bool
     */
    public function isConfigured()
    {
        return $this->token !== '' && $this->signatureKey !== '';
    }

    /**
     * Lightweight single-attempt connectivity check, meant for a purely
     * cosmetic "Accurate Status: Online/Offline" display (see
     * AppServiceProvider::boot()). Unlike request(), it does not retry across
     * every signature mode/key combination — that retry loop is appropriate
     * for an actual write operation, but multiplied by request()'s default
     * 60s-per-attempt timeout it could take minutes and blow past PHP's own
     * max_execution_time on every single page load whenever Accurate is slow
     * or unreachable. This uses a short, fixed timeout and a single attempt.
     *
     * @return bool
     */
    public function quickStatusCheck($timeoutSeconds = 5)
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $method = 'GET';
        $url = $this->absoluteUrl('/accurate/api/department/list.do');
        $pathForSign = $this->extractPathAndQuery($url);
        $timestamp = $this->buildTimestampString();
        $signingKeys = $this->buildSigningKeys();

        // request() always tries TIMESTAMP_ONLY first regardless of the
        // configured sign_mode, and that is the mode Accurate actually
        // accepts for this tenant -- sign with the configured mode here
        // instead and every check gets rejected as a bad signature,
        // permanently showing "Offline" even though real API calls succeed.
        $configuredSignMode = $this->signMode;
        $this->signMode = 'TIMESTAMP_ONLY';
        $signature = $this->buildSignature($method, $pathForSign, $timestamp, '', $signingKeys[0]);
        $this->signMode = $configuredSignMode;

        $headers = [
            'Accept: application/json',
            'Authorization: Bearer '.$this->token,
            'X-Api-Timestamp: '.$timestamp,
            'X-Api-Signature: '.$signature,
        ];
        if ($this->applicationName !== '') {
            $headers[] = 'X-Api-Application: '.$this->applicationName;
            $headers[] = 'X-Api-Application-Name: '.$this->applicationName;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->verifySsl ? 2 : 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->verifySsl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_HTTPGET, true);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return false;
        }

        $bodyStr = is_string($body) ? $body : '';

        return $status >= 200 && $status < 400 && $this->responseBodyIndicatesAccurateSuccess($bodyStr, $status);
    }

    /**
     * @return string[]
     */
    public function configurationErrorMessages()
    {
        $errors = [];
        if ($this->token === '') {
            $errors[] = 'ACCURATE_API_TOKEN is not set.';
        }
        if ($this->signatureKey === '') {
            $errors[] = 'ACCURATE_API_SIGNATURE_KEY is not set (required for application signature UUDP New).';
        }

        return $errors;
    }

    /**
     * X-Api-Timestamp value in ISO8601 UTC format (Postman toISOString style).
     *
     * @return string
     */
    public function buildTimestampString()
    {
        $dt = new DateTime('now', new DateTimeZone($this->timezone));
        $dt->setTimezone(new DateTimeZone('UTC'));

        // Example: 2026-05-05T08:33:12.123Z
        return $dt->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param string $method GET|POST|PUT|DELETE
     * @param string $pathWithQuery e.g. /accurate/api/department/list.do?page=1
     * @param string $timestampString same as X-Api-Timestamp header
     * @param string $rawBody exact request body (empty for GET)
     * @return string Base64-encoded HMAC-SHA256
     */
    public function buildSignature($method, $pathWithQuery, $timestampString, $rawBody, $hmacKey = null)
    {
        $method = strtoupper($method);
        $pathWithQuery = $this->normalizePathForSigning($pathWithQuery);
        $rawBody = (string) $rawBody;
        $hmacKey = $hmacKey === null ? $this->signingSecret : (string) $hmacKey;

        $signString = $this->buildSignString($method, $pathWithQuery, $timestampString, $rawBody);

        return base64_encode(hash_hmac('sha256', $signString, $hmacKey, true));
    }

    /**
     * Build the canonical string used for signing based on current signMode.
     *
     * @return string
     */
    protected function buildSignString($method, $pathWithQuery, $timestampString, $rawBody)
    {
        switch ($this->signMode) {
            case 'TIMESTAMP_ONLY':
                return $timestampString;
            case 'TIMESTAMP_METHOD_PATH_BODY':
                return $timestampString.$method.$pathWithQuery.$rawBody;
            case 'APPLICATION_TIMESTAMP_METHOD_PATH_BODY':
                return $this->applicationName.$timestampString.$method.$pathWithQuery.$rawBody;
            case 'APPLICATION_METHOD_PATH_TIMESTAMP_BODY':
                return $this->applicationName.$method.$pathWithQuery.$timestampString.$rawBody;
            case 'METHOD_PATH_TIMESTAMP_BODY':
            default:
                return $method.$pathWithQuery.$timestampString.$rawBody;
        }
    }

    /**
     * Sends the request, trying the other signature modes only when Accurate
     * rejected the signature. A write (anything but GET/HEAD) that may have
     * reached Accurate without a clear answer is never sent again: it comes back
     * with outcome_unknown = true, because repeating it could book it twice.
     *
     * @param string $method
     * @param string $pathWithQuery path starting with /accurate/ or full URL
     * @param string|null $rawBody for POST/PUT
     * @return array{ok:bool,status:int,body:string,error:?string,outcome_unknown:bool}
     */
    public function request($method, $pathWithQuery, $rawBody = null)
    {
        $configuredSignMode = $this->signMode;

        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '',
                'error' => implode(' ', $this->configurationErrorMessages()),
                'outcome_unknown' => false,
            ];
        }

        $method = strtoupper($method);
        $url = $this->absoluteUrl($pathWithQuery);
        $pathForSign = $this->extractPathAndQuery($url);
        $rawBody = $rawBody === null ? '' : (string) $rawBody;
        $signatureModes = array_values(array_unique(array_filter([
            'TIMESTAMP_ONLY',
            $this->signMode,
            'APPLICATION_METHOD_PATH_TIMESTAMP_BODY',
            'APPLICATION_TIMESTAMP_METHOD_PATH_BODY',
            'METHOD_PATH_TIMESTAMP_BODY',
            'TIMESTAMP_METHOD_PATH_BODY',
        ])));
        $signingKeys = $this->buildSigningKeys();

        $lastResponse = [
            'ok' => false,
            'status' => 0,
            'body' => '',
            'error' => 'Unable to call Accurate API.',
            'outcome_unknown' => false,
        ];
        $isWrite = !in_array($method, ['GET', 'HEAD'], true);

        foreach ($signatureModes as $signatureMode) {
            $this->signMode = $signatureMode;
            foreach ($signingKeys as $signingKey) {
                $timestamp = $this->buildTimestampString();
                $signature = $this->buildSignature($method, $pathForSign, $timestamp, $rawBody, $signingKey);

                $headers = [
                    'Accept: application/json',
                    'Authorization: Bearer '.$this->token,
                    'X-Api-Timestamp: '.$timestamp,
                    'X-Api-Signature: '.$signature,
                ];
                if ($this->applicationName !== '') {
                    $headers[] = 'X-Api-Application: '.$this->applicationName;
                    $headers[] = 'X-Api-Application-Name: '.$this->applicationName;
                }
                $needsJsonContentType = in_array($method, ['POST', 'PUT', 'PATCH'], true)
                    || ($method === 'DELETE' && $rawBody !== '');
                if ($needsJsonContentType) {
                    $headers[] = 'Content-Type: application/json';
                }

                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->verifySsl ? 2 : 0);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->verifySsl);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

                if ($method === 'GET' || $method === 'HEAD') {
                    curl_setopt($ch, CURLOPT_HTTPGET, true);
                } elseif ($method === 'DELETE') {
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                    if ($rawBody !== '') {
                        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
                    }
                } else {
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
                }

                $body = curl_exec($ch);
                $errno = curl_errno($ch);
                $errstr = curl_error($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                // Bukan CURLINFO_REQUEST_SIZE: libcurl 8.7 melaporkan 0 saat timeout walau request sudah terkirim.
                $requestSent = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;
                curl_close($ch);

                if ($errno !== 0) {
                    $lastResponse = [
                        'ok' => false,
                        'status' => $status,
                        'body' => is_string($body) ? $body : '',
                        'error' => $errstr !== '' ? $errstr : 'curl error '.$errno,
                        'outcome_unknown' => $isWrite && $requestSent,
                    ];
                    if ($isWrite) {
                        $this->logFailedWrite($method, $pathForSign, $lastResponse);

                        return $lastResponse;
                    }
                    continue;
                }

                $bodyStr = is_string($body) ? $body : '';
                $httpOk = $status >= 200 && $status < 400;
                $businessOk = $this->responseBodyIndicatesAccurateSuccess($bodyStr, $status);

                $lastResponse = [
                    'ok' => $httpOk && $businessOk,
                    'status' => $status,
                    'body' => $bodyStr,
                    'error' => null,
                    'outcome_unknown' => $isWrite && !($httpOk && $businessOk)
                        && ($status >= 500 || ($httpOk && !is_array(json_decode($bodyStr, true)))),
                ];

                if ($lastResponse['ok']) {
                    return $lastResponse;
                }

                if ($lastResponse['outcome_unknown'] || !$this->responseLooksLikeSignatureError($bodyStr, $status)) {
                    if ($isWrite) {
                        $this->logFailedWrite($method, $pathForSign, $lastResponse);
                    }

                    return $lastResponse;
                }

                Log::warning('Accurate signature rejected', [
                    'mode' => $this->signMode,
                    'response_status' => $status,
                    'response_body' => substr($bodyStr, 0, 500),
                ]);
            }
        }
        $this->signMode = $configuredSignMode;

        return $lastResponse;
    }

    /** Never logs the token, the signature or the request body. */
    protected function logFailedWrite($method, $path, array $response)
    {
        Log::warning('Accurate write not confirmed', [
            'method' => $method,
            'path' => $path,
            'status' => $response['status'],
            'error' => $response['error'],
            'outcome_unknown' => $response['outcome_unknown'],
            'body' => substr($response['body'], 0, 500),
        ]);
    }

    /**
     * @return string[]
     */
    protected function buildSigningKeys()
    {
        $keys = [];

        if ($this->signatureKey !== '') {
            $keys[] = $this->signatureKey;
        }

        $decoded = base64_decode($this->signatureKey, true);
        if ($decoded !== false && $decoded !== '' && !in_array($decoded, $keys, true)) {
            $keys[] = $decoded;
        }

        if (empty($keys)) {
            $keys[] = '';
        }

        return $keys;
    }

    /**
     * Accurate JSON uses "s" and/or "success"; list responses include "d" + "sp".
     * Non-JSON or empty body with 200 is not treated as success (avoids false "Online" in UI).
     *
     * @param string $rawBody
     * @param int    $httpStatus
     * @return bool
     */
    protected function responseBodyIndicatesAccurateSuccess($rawBody, $httpStatus)
    {
        if ($rawBody === '') {
            return $httpStatus === 204;
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return false;
        }

        if (array_key_exists('s', $decoded)) {
            return (bool) $decoded['s'];
        }
        if (array_key_exists('success', $decoded)) {
            return (bool) $decoded['success'];
        }

        return isset($decoded['d']) && is_array($decoded['d'])
            && isset($decoded['sp']) && is_array($decoded['sp']);
    }

    /**
     * Detect signature/application mismatches so we can retry with another sign mode.
     *
     * @param string $rawBody
     * @param int $httpStatus
     * @return bool
     */
    protected function responseLooksLikeSignatureError($rawBody, $httpStatus)
    {
        if (in_array($httpStatus, [401, 403], true)) {
            return true;
        }

        if ($rawBody === '') {
            return false;
        }

        return stripos($rawBody, 'X-Api-Signature invalid') !== false
            || stripos($rawBody, 'Require Application') !== false
            || stripos($rawBody, 'signature') !== false;
    }

    /**
     * @param string $pathWithQuery
     * @return string
     */
    protected function absoluteUrl($pathWithQuery)
    {
        if (preg_match('#^https?://#i', $pathWithQuery)) {
            return $pathWithQuery;
        }
        if ($pathWithQuery === '' || $pathWithQuery[0] !== '/') {
            $pathWithQuery = '/'.$pathWithQuery;
        }

        return $this->host.$pathWithQuery;
    }

    /**
     * @param string $absoluteUrl
     * @return string path + query, e.g. /accurate/api/department/list.do
     */
    protected function extractPathAndQuery($absoluteUrl)
    {
        $parts = parse_url($absoluteUrl);
        $path = isset($parts['path']) ? $parts['path'] : '/';
        if (!empty($parts['query'])) {
            $path .= '?'.$parts['query'];
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * @param string $pathWithQuery
     * @return string
     */
    protected function normalizePathForSigning($pathWithQuery)
    {
        if (preg_match('#^https?://#i', $pathWithQuery)) {
            return $this->extractPathAndQuery($pathWithQuery);
        }
        if ($pathWithQuery === '' || $pathWithQuery[0] !== '/') {
            return '/'.$pathWithQuery;
        }

        return $pathWithQuery;
    }
}
