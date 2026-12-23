<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use Exception;

class HunterApiValidator
{
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'api_key' => null,
            'velen_url' => 'https://velen.hunter.io/minimal-domain-info',
            'verifier_url' => 'https://api.hunter.io/v2/email-verifier',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'timeout' => 15,
            'concurrency' => 25,
        ], $config);
    }

    /**
     * Validates an email via Hunter.io:
     * 1. Queries the free unauthenticated Velen endpoint (`velen.hunter.io/minimal-domain-info`) for disposable & webmail status.
     * 2. If `api_key` is configured, also queries `api.hunter.io/v2/email-verifier` for full SMTP mailbox verification.
     *
     * @return array<string, mixed>
     */
    public function validate(string $email): array
    {
        $email = trim($email);
        $baseResult = $this->createBaseResult($email);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $baseResult['is_valid'] = false;
            $baseResult['smtp_valid'] = false;
            $baseResult['errors'][] = 'Invalid email format';
            $baseResult['smtp_status_code'] = 'invalid_format';
            return $baseResult;
        }

        $atPos = strrchr($email, '@');
        $domain = $atPos !== false ? strtolower(substr($atPos, 1)) : '';

        try {
            $velenData = $this->checkDomainVelen($domain);
            $baseResult['webmail'] = (bool) ($velenData['webmail'] ?? false);
            $baseResult['is_disposable'] = (bool) ($velenData['disposable'] ?? false);

            if ($baseResult['is_disposable']) {
                $baseResult['is_valid'] = false;
                $baseResult['status'] = 'disposable';
                $baseResult['smtp_status_code'] = 'disposable';
                $baseResult['errors'][] = 'Disposable email domain detected by Hunter Velen';
                return $baseResult;
            }

            $apiKey = (string) ($this->config['api_key'] ?? '');
            if ($apiKey !== '') {
                $verifierRaw = $this->requestEmailVerifier($email, $apiKey);
                return $this->parseVerifierApiResponse($email, $verifierRaw['data'], $verifierRaw['http_code'], $baseResult);
            }

            $baseResult['is_valid'] = true;
            $baseResult['status'] = 'domain_checked';
            $baseResult['smtp_valid'] = null;
            $baseResult['smtp_status_code'] = 'velen_domain_ok';
            return $baseResult;
        } catch (Exception $e) {
            $baseResult['errors'][] = 'Hunter API error: ' . $e->getMessage();
            $baseResult['smtp_status_code'] = 'connection_failure';
            return $baseResult;
        }
    }

    /**
     * Checks domain metadata (`webmail`, `disposable`) via Hunter's free public Velen API.
     *
     * @return array<string, mixed>
     */
    public function checkDomainVelen(string $domain): array
    {
        $url = $this->config['velen_url'] . '?domain=' . rawurlencode($domain) . '&format=json';
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Hunter Velen');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => (string) $this->config['user_agent'],
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => [
                'Origin: https://hunter.io',
                'Referer: https://hunter.io/email-verifier',
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false || $httpCode !== 200) {
            throw new Exception('Hunter Velen request failed (HTTP ' . $httpCode . ')');
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data)) {
            throw new Exception('Invalid JSON from Hunter Velen');
        }

        return $data;
    }

    /**
     * @return array{http_code: int, data: array<string, mixed>}
     */
    protected function requestEmailVerifier(string $email, string $apiKey): array
    {
        $url = $this->config['verifier_url'] . '?email=' . rawurlencode($email) . '&api_key=' . rawurlencode($apiKey);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Hunter Email Verifier');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => (string) $this->config['user_agent'],
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            throw new Exception('Hunter Verifier cURL failed: ' . curl_error($ch));
        }

        $data = json_decode((string) $response, true);
        return [
            'http_code' => $httpCode,
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $baseResult
     * @return array<string, mixed>
     */
    public function parseVerifierApiResponse(string $email, array $payload, int $httpCode = 200, ?array $baseResult = null): array
    {
        $result = $baseResult ?? $this->createBaseResult($email);

        if ($httpCode !== 200 || !empty($payload['errors'])) {
            $errMsg = isset($payload['errors'][0]['details'])
                ? (string) $payload['errors'][0]['details']
                : ('HTTP ' . $httpCode);
            $result['errors'][] = 'Hunter API error: ' . $errMsg;
            $result['smtp_status_code'] = 'api_error';
            return $result;
        }

        $d = $payload['data'] ?? null;
        if (!is_array($d)) {
            $result['errors'][] = 'Empty data from Hunter Verifier API';
            $result['smtp_status_code'] = 'api_error';
            return $result;
        }

        $status = (string) ($d['status'] ?? 'unknown');
        $score = isset($d['score']) ? (int) $d['score'] : null;
        $mxRecords = (bool) ($d['mx_records'] ?? false);
        $smtpServer = (bool) ($d['smtp_server'] ?? false);
        $smtpCheck = (bool) ($d['smtp_check'] ?? false);
        $acceptAll = (bool) ($d['accept_all'] ?? false);
        $block = (bool) ($d['block'] ?? false);
        $disposable = (bool) ($d['disposable'] ?? $result['is_disposable']);
        $webmail = (bool) ($d['webmail'] ?? $result['webmail']);

        $result['status'] = $status;
        $result['score'] = $score;
        $result['webmail'] = $webmail;
        $result['is_disposable'] = $disposable;
        $result['mx_records'] = $mxRecords;
        $result['smtp_server'] = $smtpServer;
        $result['smtp_check'] = $smtpCheck;
        $result['catch_all'] = $acceptAll;
        $result['block'] = $block;
        $result['raw'] = $d;

        if ($disposable) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = 'disposable';
            $result['errors'][] = 'Disposable email address detected by Hunter';
            return $result;
        }

        if ($status === 'invalid' || !$mxRecords) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['confirmed_dead_mailbox'] = $mxRecords && !$smtpCheck;
            $result['smtp_status_code'] = !$mxRecords ? 'no_mx_records' : 'mailbox_not_found';
            $result['errors'][] = !$mxRecords ? 'No MX records found for domain' : 'Mailbox rejected by Hunter SMTP check';
            return $result;
        }

        if ($status === 'valid') {
            $result['is_valid'] = true;
            $result['smtp_valid'] = true;
            $result['smtp_status_code'] = 'success';
            return $result;
        }

        if ($status === 'accept_all' || $acceptAll) {
            $result['is_valid'] = true;
            $result['smtp_valid'] = true;
            $result['smtp_status_code'] = 'catch_all';
            return $result;
        }

        $result['is_valid'] = true;
        $result['smtp_valid'] = null;
        $result['smtp_status_code'] = $status;
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function createBaseResult(string $email): array
    {
        return [
            'email' => $email,
            // null means the provider gave no verdict
            'is_valid' => null,
            'smtp_valid' => null,
            'smtp_status_code' => 'unknown',
            'status' => 'unknown',
            'score' => null,
            'webmail' => false,
            'is_disposable' => false,
            'mx_records' => false,
            'smtp_server' => false,
            'smtp_check' => false,
            'catch_all' => false,
            'block' => false,
            'confirmed_dead_mailbox' => false,
            'errors' => [],
            'warnings' => [],
            'timestamp' => date('Y-m-d H:i:s'),
        ];
    }

    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }
}
