<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use Exception;

class DnsCheckerApiValidator
{
    /** @var array<string, mixed> */
    private array $config;

    private ?string $csrfToken = null;

    private ?string $jwtToken = null;

    private int $jwtExpiresAt = 0;

    private ?string $cookieFile = null;

    private int $blockedUntil = 0;

    private int $blockedHttpCode = 0;

    private int $retryAfter = 0;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'csrf_url' => 'https://api.dnschecker.org/ajax_files/gen_csrf.php',
            'jwt_url' => 'https://dnschecker.org/gen-ref-jwt',
            'verify_url' => 'https://dnschecker.org/ajax/verify-email-address',
            'origin' => 'https://dnschecker.org',
            'referer' => 'https://dnschecker.org/email-verifier',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'timeout' => 15,
            'concurrency' => 3,
            'block_cooldown' => 900,
            'jwt_refresh_buffer' => 45,
        ], $config);

        $tmpFile = tempnam(sys_get_temp_dir(), 'kalimeromk_dnschecker_');
        $this->cookieFile = $tmpFile !== false ? $tmpFile : sys_get_temp_dir() . '/kalimeromk_dnschecker.cookie';
    }

    public function __destruct()
    {
        if ($this->cookieFile !== null && file_exists($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }

    /**
     * Validates a single email address via the DNSChecker Email Verifier API.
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
            $baseResult['sub_status'] = 'invalid_syntax';
            return $baseResult;
        }

        if ($this->isBlocked()) {
            return $this->createBlockedResult($email);
        }

        try {
            $this->ensureValidSession();
            $raw = $this->requestVerify($email);

            if ($raw['http_code'] === 401 || empty($raw['data']['result'])) {
                $this->ensureValidSession(true);
                $raw = $this->requestVerify($email);
            }

            return $this->parseApiResponse($email, $raw['data']);
        } catch (Exception $e) {
            return $this->createFailureResult($email, $e);
        }
    }

    /**
     * Validates a batch of emails in parallel using curl_multi while reusing the JWT token.
     *
     * @param array<int, string> $emails
     * @return array<int, array<string, mixed>>
     */
    public function validateBatch(array $emails): array
    {
        if ($emails === []) {
            return [];
        }

        $results = [];
        $concurrency = max(1, (int) $this->config['concurrency']);
        $chunks = array_chunk($emails, $concurrency, true);

        foreach ($chunks as $chunk) {
            if (!$this->isBlocked()) {
                try {
                    $this->ensureValidSession();
                } catch (Exception $e) {
                    foreach ($chunk as $idx => $email) {
                        $results[$idx] = $this->createFailureResult(trim($email), $e);
                    }
                    continue;
                }
            }

            if ($this->isBlocked()) {
                foreach ($chunk as $idx => $email) {
                    $results[$idx] = $this->createBlockedResult(trim($email));
                }
                continue;
            }

            $mh = curl_multi_init();
            $handles = [];

            foreach ($chunk as $idx => $email) {
                $trimmed = trim($email);
                if ($trimmed === '' || !filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                    $res = $this->createBaseResult($trimmed);
                    $res['is_valid'] = false;
                    $res['smtp_valid'] = false;
                    $res['errors'][] = 'Invalid email format';
                    $res['smtp_status_code'] = 'invalid_format';
                    $res['sub_status'] = 'invalid_syntax';
                    $results[$idx] = $res;
                    continue;
                }

                $ch = $this->buildVerifyCurlHandle($trimmed);
                $handles[$idx] = ['ch' => $ch, 'email' => $trimmed];
                curl_multi_add_handle($mh, $ch);
            }

            $active = null;
            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($active && $status === CURLM_OK);

            $retry = [];
            foreach ($handles as $idx => $info) {
                $ch = $info['ch'];
                $email = $info['email'];
                $body = curl_multi_getcontent($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_multi_remove_handle($mh, $ch);

                if ($httpCode === 403 || $httpCode === 429) {
                    $this->markBlocked($httpCode);
                    $results[$idx] = $this->createBlockedResult($email);
                    continue;
                }

                $decoded = is_string($body) ? json_decode($body, true) : null;
                if ($httpCode === 401 || !is_array($decoded) || empty($decoded['result'])) {
                    $retry[$idx] = $email;
                    continue;
                }

                $results[$idx] = $this->parseApiResponse($email, $decoded);
            }

            // Retry once, with a single session refresh for the whole chunk
            $refreshed = false;
            foreach ($retry as $idx => $email) {
                if ($this->isBlocked()) {
                    $results[$idx] = $this->createBlockedResult($email);
                    continue;
                }

                try {
                    $this->ensureValidSession(!$refreshed);
                    $refreshed = true;
                    $results[$idx] = $this->parseApiResponse($email, $this->requestVerify($email)['data']);
                } catch (Exception $e) {
                    $results[$idx] = $this->createFailureResult($email, $e);
                }
            }

            curl_multi_close($mh);
        }

        ksort($results);
        return array_values($results);
    }

    /**
     * True while DNSChecker is refusing requests; no request is sent until the cooldown ends.
     */
    public function isBlocked(): bool
    {
        return time() < $this->blockedUntil;
    }

    /**
     * Starts the cooldown after HTTP 403/429, using Retry-After when it is longer than block_cooldown.
     */
    private function markBlocked(int $httpCode): void
    {
        $cooldown = max((int) $this->config['block_cooldown'], $this->retryAfter);
        $this->blockedUntil = max($this->blockedUntil, time() + $cooldown);
        $this->blockedHttpCode = $httpCode;
    }

    private function assertNotBlocked(int $httpCode): void
    {
        if ($httpCode === 403 || $httpCode === 429) {
            $this->markBlocked($httpCode);
            throw new Exception('DNSChecker refused the request (HTTP ' . $httpCode . ')');
        }
    }

    /**
     * Header callback that records Retry-After (seconds or HTTP date).
     */
    private function captureRetryAfter(\CurlHandle $ch, string $header): int
    {
        if (stripos($header, 'Retry-After:') === 0) {
            $value = trim(substr($header, strlen('Retry-After:')));
            $seconds = ctype_digit($value) ? (int) $value : (int) strtotime($value) - time();
            $this->retryAfter = max(0, $seconds);
        }

        return strlen($header);
    }

    /**
     * @return array<string, mixed>
     */
    private function createBlockedResult(string $email): array
    {
        $result = $this->createBaseResult($email);
        $result['errors'][] = 'DNSChecker refused the request (HTTP ' . $this->blockedHttpCode . '); paused until '
            . date('Y-m-d H:i:s', $this->blockedUntil);
        $result['smtp_status_code'] = 'provider_blocked';

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function createFailureResult(string $email, Exception $e): array
    {
        if ($this->isBlocked()) {
            return $this->createBlockedResult($email);
        }

        $result = $this->createBaseResult($email);
        $result['errors'][] = 'DNSChecker API error: ' . $e->getMessage();
        $result['smtp_status_code'] = 'connection_failure';

        return $result;
    }

    /**
     * Ensures a valid CSRF token and Ref-JWT token are available (bypasses Turnstile via /gen-ref-jwt).
     */
    public function ensureValidSession(bool $force = false): void
    {
        $now = time();
        $buffer = (int) $this->config['jwt_refresh_buffer'];

        if (!$force && $this->csrfToken !== null && $this->jwtToken !== null && ($now + $buffer) < $this->jwtExpiresAt) {
            return;
        }

        $this->fetchCsrfToken();
        $this->fetchRefJwtToken();
    }

    /**
     * Fetches the CSRF token and session cookie from gen_csrf.php.
     */
    protected function fetchCsrfToken(): string
    {
        $url = $this->config['csrf_url'] . '?upd=' . mt_rand(100, 999999);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for CSRF token');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => $this->captureRetryAfter(...),
            CURLOPT_USERAGENT => (string) $this->config['user_agent'],
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => [
                'Origin: ' . $this->config['origin'],
                'Referer: ' . $this->config['referer'],
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $this->assertNotBlocked($httpCode);

        if ($response === false || $httpCode !== 200) {
            throw new Exception('Failed to fetch CSRF token (HTTP ' . $httpCode . ')');
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data) || empty($data['csrf'])) {
            throw new Exception('Invalid CSRF response from DNSChecker');
        }

        $this->csrfToken = (string) $data['csrf'];
        return $this->csrfToken;
    }

    /**
     * Fetches a valid short-lived Bearer JWT token from /gen-ref-jwt without requiring Cloudflare Turnstile.
     */
    protected function fetchRefJwtToken(): string
    {
        if ($this->csrfToken === null) {
            $this->fetchCsrfToken();
        }

        $url = $this->config['jwt_url'] . '?upd=' . mt_rand(100, 999999);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for JWT token');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => $this->captureRetryAfter(...),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => 'method=V1',
            CURLOPT_USERAGENT => (string) $this->config['user_agent'],
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => [
                'Origin: ' . $this->config['origin'],
                'Referer: ' . $this->config['referer'],
                'X-Requested-With: XMLHttpRequest',
                'Content-Type: application/x-www-form-urlencoded',
                'csrftoken: ' . $this->csrfToken,
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $this->assertNotBlocked($httpCode);

        if ($response === false || $httpCode !== 200) {
            throw new Exception('Failed to fetch Ref-JWT token (HTTP ' . $httpCode . ')');
        }

        $data = json_decode((string) $response, true);
        $token = $data['result']['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new Exception('Unable to generate DNSChecker JWT token');
        }

        $this->jwtToken = $token;
        $ttl = (int) ($data['result']['ttl'] ?? 180);
        $this->jwtExpiresAt = (int) ($data['result']['exp'] ?? (time() + $ttl));

        return $this->jwtToken;
    }

    /**
     * @return array{http_code: int, data: array<string, mixed>}
     */
    protected function requestVerify(string $email): array
    {
        $ch = $this->buildVerifyCurlHandle($email);
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            throw new Exception('cURL request failed: ' . curl_error($ch));
        }

        $this->assertNotBlocked($httpCode);

        $data = json_decode((string) $response, true);
        return [
            'http_code' => $httpCode,
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * @return \CurlHandle
     */
    private function buildVerifyCurlHandle(string $email)
    {
        $url = $this->config['verify_url'] . '?email=' . rawurlencode($email) . '&method=JwtV2';
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for email verification');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => $this->captureRetryAfter(...),
            CURLOPT_USERAGENT => (string) $this->config['user_agent'],
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => [
                'Origin: ' . $this->config['origin'],
                'Referer: ' . $this->config['referer'],
                'X-Requested-With: XMLHttpRequest',
                'Authorization: Bearer ' . $this->jwtToken,
                'csrftoken: ' . $this->csrfToken,
                'Accept: application/json',
            ],
        ]);

        return $ch;
    }

    /**
     * Parses DNSChecker's JSON payload and distinguishes genuine dead mailboxes (550/552/554)
     * from false-negative rejections caused by the target server blocking DNSChecker's IP (rDNS/SPF/RBL/Greylist).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function parseApiResponse(string $email, array $payload): array
    {
        $result = $this->createBaseResult($email);

        if (!empty($payload['errors']) && is_array($payload['errors'])) {
            $result['errors'] = array_merge($result['errors'], $payload['errors']);
        }

        $d = $payload['result'] ?? null;
        if (!is_array($d)) {
            if ($result['errors'] === []) {
                $result['errors'][] = 'Empty result from DNSChecker API';
            }
            $result['smtp_status_code'] = 'api_error';
            return $result;
        }

        $status = (string) ($d['status'] ?? 'unknown');
        $smtpStatus = (string) ($d['smtp_status'] ?? 'unknown');
        $subStatus = isset($d['sub_status']) ? (string) $d['sub_status'] : null;
        $reason = isset($d['reason']) ? (string) $d['reason'] : null;
        $rcptAccepted = (bool) ($d['checks']['rcpt_accepted'] ?? false);
        $mxFound = (bool) ($d['checks']['mx_found'] ?? (!empty($d['mx'])));

        // Extract RCPT TO transcript response if present
        $smtpCode = (int) ($d['smtp']['code'] ?? 0);
        $smtpResponse = null;
        if (!empty($d['transcript']) && is_array($d['transcript'])) {
            foreach ($d['transcript'] as $step) {
                if (is_array($step) && isset($step['cmd']) && str_starts_with((string) $step['cmd'], 'RCPT TO')) {
                    $smtpCode = (int) ($step['code'] ?? $smtpCode);
                    $smtpResponse = isset($step['response']) ? (string) $step['response'] : null;
                    break;
                }
            }
            if ($smtpResponse === null) {
                $last = end($d['transcript']);
                if (is_array($last)) {
                    $smtpCode = (int) ($last['code'] ?? $smtpCode);
                    $smtpResponse = isset($last['response']) ? (string) $last['response'] : null;
                }
            }
        }

        $isConfirmedDeadMailbox = $this->isConfirmedDeadMailbox($status, $smtpStatus, $subStatus, (string) $smtpResponse);
        $isBlockedByTargetPolicy = $this->isTargetServerPolicyBlock($status, $smtpStatus, $subStatus, (string) $smtpResponse);

        $result['status'] = $status;
        $result['smtp_status'] = $smtpStatus;
        $result['sub_status'] = $subStatus;
        $result['reason'] = $reason;
        $result['rcpt_accepted'] = $rcptAccepted;
        $result['catch_all'] = (bool) ($d['catch_all'] ?? false);
        $result['did_you_mean'] = $d['did_you_mean'] ?? null;
        $result['deliverability_confidence'] = $d['deliverability_confidence'] ?? null;
        $result['mx_records'] = is_array($d['mx'] ?? null) ? $d['mx'] : [];
        $result['risk_score'] = $d['risk']['score'] ?? null;
        $result['risk_label'] = $d['risk']['label'] ?? null;
        $result['risk_factors'] = $d['risk']['factors'] ?? [];
        $result['free_provider'] = (bool) ($d['classification']['free_provider'] ?? false);
        $result['role_account'] = (bool) ($d['classification']['role_account']['flag'] ?? false);
        $result['is_disposable'] = (bool) (($d['classification']['disposable_first_pass'] ?? false) || ($d['classification']['disposable_second_pass'] ?? false));
        $result['domain_age_days'] = $d['dns']['domain_age_days'] ?? null;
        $result['has_spf'] = (bool) ($d['dns']['auth']['spf']['present'] ?? false);
        $result['has_dmarc'] = (bool) ($d['dns']['auth']['dmarc']['present'] ?? false);
        $result['smtp_code'] = $smtpCode;
        $result['smtp_response'] = $smtpResponse;
        $result['confirmed_dead_mailbox'] = $isConfirmedDeadMailbox;
        $result['probe_blocked_by_policy'] = $isBlockedByTargetPolicy;
        $result['raw'] = $d;

        if ($subStatus === 'invalid_syntax') {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = 'invalid_format';
            $result['errors'][] = 'Invalid email format';
            return $result;
        }

        if ($subStatus === 'no_mx' || !$mxFound) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = 'no_mx_records';
            $result['errors'][] = 'No MX records found for domain';
            return $result;
        }

        if ($isConfirmedDeadMailbox) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = $subStatus ?? 'mailbox_not_found';
            $result['errors'][] = 'Mailbox rejected by SMTP server: ' . ($smtpResponse ?? ($subStatus ?? 'mailbox_not_found'));
            return $result;
        }

        if ($smtpStatus === 'deliverable' || $rcptAccepted) {
            $result['is_valid'] = true;
            $result['smtp_valid'] = true;
            $result['smtp_status_code'] = $result['catch_all'] ? 'catch_all' : 'success';
            return $result;
        }

        // Probe was greylisted, unauthenticated, or blocked by target server rDNS/RBL policy,
        // but syntax and MX are valid and mailbox was NOT rejected as non-existent.
        $result['is_valid'] = true;
        $result['smtp_valid'] = null;
        $result['smtp_status_code'] = $subStatus ?? 'probe_inconclusive';
        $result['warnings'][] = 'SMTP mailbox probe inconclusive (' . ($subStatus ?? 'unknown') . '); domain MX is valid';

        return $result;
    }

    /**
     * Checks whether an undeliverable verdict is a genuine mailbox rejection (550 NoSuchUser, DisabledUser, Mailbox full)
     * rather than a block of DNSChecker's probe IP.
     */
    private function isConfirmedDeadMailbox(string $status, string $smtpStatus, ?string $subStatus, string $smtpResponse): bool
    {
        if ($status !== 'undeliverable' && $smtpStatus !== 'undeliverable' && !in_array($subStatus, ['mailbox_not_found', 'mailbox_disabled', 'mailbox_full'], true)) {
            return false;
        }

        if ($this->isTargetServerPolicyBlock($status, $smtpStatus, $subStatus, $smtpResponse)) {
            return false;
        }

        $resp = strtolower($smtpResponse);
        if ($resp === '') {
            return false;
        }

        $userRejectionMarkers = [
            'does not exist',
            'user unknown',
            'no such user',
            'no such mailbox',
            'no such recipient',
            'no such alastyr user',
            "user doesn't exist",
            'recipient unknown',
            'mailbox unavailable',
            'inactive',
            'out of storage space',
            'mailbox is full',
            'recipient address lookup failed',
            '5.4.1 recipient address rejected: access denied',
            '5.1.1',
            '5.1.2',
            '5.2.1',
            '5.2.2',
        ];

        foreach ($userRejectionMarkers as $marker) {
            if (str_contains($resp, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the target mail server rejected DNSChecker's IP due to rDNS, SPF, RBL, or Greylisting.
     */
    private function isTargetServerPolicyBlock(string $status, string $smtpStatus, ?string $subStatus, string $smtpResponse): bool
    {
        $resp = strtolower($smtpResponse);
        if ($resp === '') {
            return false;
        }

        $policyMarkers = [
            'spamhaus',
            'rbl',
            'reverse hostname',
            'reverse dns',
            'rdns',
            'spf validation failed',
            'greylisted',
            'magicspam',
            'poor reputation',
            'malware.expert',
            'listed_as_abusive',
        ];

        foreach ($policyMarkers as $marker) {
            if (str_contains($resp, $marker)) {
                return true;
            }
        }

        return false;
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
            'smtp_status' => 'unknown',
            'sub_status' => null,
            'reason' => null,
            'rcpt_accepted' => false,
            'catch_all' => false,
            'confirmed_dead_mailbox' => false,
            'probe_blocked_by_policy' => false,
            'did_you_mean' => null,
            'deliverability_confidence' => null,
            'mx_records' => [],
            'risk_score' => null,
            'risk_label' => null,
            'risk_factors' => [],
            'free_provider' => false,
            'role_account' => false,
            'is_disposable' => false,
            'domain_age_days' => null,
            'has_spf' => false,
            'has_dmarc' => false,
            'smtp_code' => 0,
            'smtp_response' => null,
            'errors' => [],
            'warnings' => [],
            'timestamp' => date('Y-m-d H:i:s'),
        ];
    }

    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function setConfig(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }
}
