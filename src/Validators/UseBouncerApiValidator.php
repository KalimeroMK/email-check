<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use CurlHandle;
use Exception;

/**
 * Mailbox verification through the official UseBouncer real-time API.
 *
 * @see https://docs.usebouncer.com/api-reference/real-time/verify-email
 */
class UseBouncerApiValidator
{
    /** @var array<string, mixed> */
    private array $config;

    private int $pausedUntil = 0;

    private string $pauseReason = '';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'api_key' => null,
            'verify_url' => 'https://api.usebouncer.com/v1.1/email/verify',
            'timeout' => 10,
            'concurrency' => 5,
            'pause_seconds' => 60,
        ], $config);
    }

    /**
     * Verifies one address. is_valid is null when UseBouncer gives no verdict.
     *
     * @return array<string, mixed>
     */
    public function validate(string $email): array
    {
        return $this->validateBatch([$email])[0];
    }

    /**
     * Verifies addresses in parallel, keeping the input order.
     *
     * Sending stops when the API refuses the key (401/403), runs out of credits (402)
     * or rate limits the client (429); the remaining addresses get no verdict.
     *
     * @param array<int, string> $emails
     * @return array<int, array<string, mixed>>
     */
    public function validateBatch(array $emails): array
    {
        $results = [];
        $pending = [];

        foreach (array_values($emails) as $idx => $email) {
            $email = trim($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $results[$idx] = $this->createBaseResult($email);
                $results[$idx]['is_valid'] = false;
                $results[$idx]['smtp_valid'] = false;
                $results[$idx]['smtp_status_code'] = 'invalid_format';
                $results[$idx]['errors'][] = 'Invalid email format';
                continue;
            }
            $pending[$idx] = $email;
        }

        foreach (array_chunk($pending, max(1, (int) $this->config['concurrency']), true) as $chunk) {
            $results += $this->verifyChunk($chunk);
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * True while no request is sent because the API refused an earlier one.
     */
    public function isPaused(): bool
    {
        return time() < $this->pausedUntil;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function parseApiResponse(string $email, array $payload, int $httpCode = 200): array
    {
        $status = $payload['status'] ?? null;

        if ($httpCode !== 200 || !in_array($status, ['deliverable', 'risky', 'undeliverable', 'unknown'], true)) {
            $message = $payload['message'] ?? $payload['error'] ?? null;

            return $this->createNoVerdictResult(
                $email,
                'api_error',
                'HTTP ' . $httpCode . (is_string($message) ? ': ' . $message : '')
            );
        }

        $domain = is_array($payload['domain'] ?? null) ? $payload['domain'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $dns = is_array($payload['dns'] ?? null) ? $payload['dns'] : [];
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : 'unknown';

        $result = $this->createBaseResult($email);
        $result['status'] = $status;
        $result['reason'] = $reason;
        $result['score'] = isset($payload['score']) ? (int) $payload['score'] : null;
        $result['catch_all'] = ($domain['acceptAll'] ?? null) === 'yes';
        $result['is_disposable'] = ($domain['disposable'] ?? null) === 'yes';
        $result['free_provider'] = ($domain['free'] ?? null) === 'yes';
        $result['role_account'] = ($account['role'] ?? null) === 'yes';
        $result['disabled'] = ($account['disabled'] ?? null) === 'yes';
        $result['full_inbox'] = ($account['fullMailbox'] ?? null) === 'yes';
        $result['mx_records'] = isset($dns['record']) ? [$dns['record']] : [];
        $result['provider'] = $payload['provider'] ?? null;
        $result['retry_after'] = $payload['retryAfter'] ?? null;
        $result['did_you_mean'] = $payload['didYouMean'] ?? null;
        $result['raw'] = $payload;

        if ($status === 'deliverable') {
            $result['is_valid'] = true;
            $result['smtp_valid'] = true;
            $result['smtp_status_code'] = $result['catch_all'] ? 'catch_all' : 'success';
        } elseif ($status === 'undeliverable') {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['confirmed_dead_mailbox'] = $reason === 'rejected_email';
            $result['smtp_status_code'] = match (true) {
                $reason === 'invalid_email' => 'invalid_format',
                $reason === 'invalid_domain' => 'no_mx_records',
                $result['disabled'] => 'mailbox_disabled',
                default => 'mailbox_not_found',
            };
            $result['errors'][] = 'UseBouncer: undeliverable (' . $reason . ')';
        } elseif ($status === 'risky') {
            // The address may exist, but UseBouncer could not confirm this mailbox
            $result['is_valid'] = true;
            $result['smtp_status_code'] = match (true) {
                $result['is_disposable'] => 'disposable',
                $result['full_inbox'] => 'mailbox_full',
                $result['catch_all'] => 'catch_all',
                default => 'risky',
            };
            $result['warnings'][] = 'UseBouncer: risky (' . $reason . ')';
        } else {
            $result['smtp_status_code'] = 'probe_inconclusive';
            $result['errors'][] = 'UseBouncer: no verdict (' . $reason . ')';
        }

        return $result;
    }

    /**
     * @param array<int, string> $emails
     * @return array<int, array<string, mixed>>
     */
    private function verifyChunk(array $emails): array
    {
        $refusal = match (true) {
            $this->apiKey() === '' => ['not_configured', 'API key is not configured'],
            $this->isPaused() => ['provider_blocked', $this->pauseReason],
            default => null,
        };
        if ($refusal !== null) {
            return array_map(fn (string $email): array => $this->createNoVerdictResult($email, ...$refusal), $emails);
        }

        $results = [];
        $handles = [];
        $multi = curl_multi_init();

        foreach ($emails as $idx => $email) {
            try {
                $handles[$idx] = $this->buildCurlHandle($email);
                curl_multi_add_handle($multi, $handles[$idx]);
            } catch (Exception $e) {
                $results[$idx] = $this->createNoVerdictResult($email, 'connection_failure', $e->getMessage());
            }
        }

        $curlErrors = [];
        do {
            $status = curl_multi_exec($multi, $active);
            while (($info = curl_multi_info_read($multi)) !== false) {
                $idx = array_search($info['handle'], $handles, true);
                if ($idx !== false && $info['result'] !== CURLE_OK) {
                    $curlErrors[$idx] = curl_strerror($info['result']) ?? 'cURL error';
                }
            }
            if ($active) {
                curl_multi_select($multi, 1.0);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $idx => $handle) {
            $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $payload = json_decode((string) curl_multi_getcontent($handle), true);
            curl_multi_remove_handle($multi, $handle);

            if (isset($curlErrors[$idx]) || $httpCode === 0) {
                $results[$idx] = $this->createNoVerdictResult(
                    $emails[$idx],
                    'connection_failure',
                    $curlErrors[$idx] ?? 'No response'
                );
                continue;
            }

            $results[$idx] = $this->parseApiResponse($emails[$idx], is_array($payload) ? $payload : [], $httpCode);

            if (in_array($httpCode, [401, 402, 403, 429], true)) {
                $results[$idx]['smtp_status_code'] = 'provider_blocked';
                $this->pausedUntil = time() + (int) $this->config['pause_seconds'];
                $this->pauseReason = 'paused after HTTP ' . $httpCode;
            }
        }

        curl_multi_close($multi);

        return $results;
    }

    private function buildCurlHandle(string $email): CurlHandle
    {
        $timeout = max(1, (int) $this->config['timeout']);
        $query = http_build_query(['email' => $email, 'timeout' => $timeout], '', '&', PHP_QUERY_RFC3986);
        $handle = curl_init($this->config['verify_url'] . '?' . $query);
        if ($handle === false) {
            throw new Exception('Failed to initialize cURL');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            // Leave the API time to answer after its own verification timeout
            CURLOPT_TIMEOUT => $timeout + 10,
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $this->apiKey(),
                'Accept: application/json',
            ],
        ]);

        return $handle;
    }

    private function apiKey(): string
    {
        return trim((string) ($this->config['api_key'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function createNoVerdictResult(string $email, string $statusCode, string $message): array
    {
        $result = $this->createBaseResult($email);
        $result['smtp_status_code'] = $statusCode;
        $result['errors'][] = 'UseBouncer API error: ' . $message;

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
            'reason' => null,
            'score' => null,
            'catch_all' => false,
            'is_disposable' => false,
            'free_provider' => false,
            'role_account' => false,
            'disabled' => false,
            'full_inbox' => false,
            'confirmed_dead_mailbox' => false,
            'mx_records' => [],
            'provider' => null,
            'retry_after' => null,
            'did_you_mean' => null,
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
