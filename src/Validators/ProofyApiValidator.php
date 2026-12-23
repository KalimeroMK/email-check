<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use Exception;

class ProofyApiValidator
{
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'cap_endpoint' => 'https://cap.proofy.io/0cb8c3760a/',
            'verify_url' => 'https://apis.proofy.io/public/verify/single',
            'origin' => 'https://proofy.io',
            'referer' => 'https://proofy.io/',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'timeout' => 25,
            'node_binary' => 'node',
        ], $config);
    }

    /**
     * Validates an email address via Proofy's Free Email Checker API (experimental).
     * Automatically solves the Cap.js SHA-256 Proof-of-Work & VM instrumentation challenge.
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

        try {
            $capToken = $this->acquireCapToken();
            $raw = $this->requestVerify($email, $capToken);
            return $this->parseApiResponse($email, $raw['data'], $raw['http_code']);
        } catch (Exception $e) {
            $baseResult['errors'][] = 'Proofy API error: ' . $e->getMessage();
            $baseResult['smtp_status_code'] = 'connection_failure';
            return $baseResult;
        }
    }

    /**
     * Validates a batch of emails sequentially (each Proofy request requires a fresh single-use PoW token).
     *
     * @param array<int, string> $emails
     * @return array<int, array<string, mixed>>
     */
    public function validateBatch(array $emails): array
    {
        $results = [];
        foreach ($emails as $idx => $email) {
            $results[$idx] = $this->validate($email);
        }
        return array_values($results);
    }

    /**
     * Acquires a single-use Cap.js PoW token from cap.proofy.io.
     */
    public function acquireCapToken(): string
    {
        $challengeData = $this->fetchChallenge();
        $token = (string) ($challengeData['token'] ?? '');
        $c = (int) ($challengeData['challenge']['c'] ?? 100);
        $s = (int) ($challengeData['challenge']['s'] ?? 32);
        $d = (int) ($challengeData['challenge']['d'] ?? 5);

        if ($token === '') {
            throw new Exception('Missing challenge token from Proofy Cap endpoint');
        }

        $solutions = [];
        for ($idx = 1; $idx <= $c; $idx++) {
            $salt = $this->capPrng($token . $idx, $s);
            $target = $this->capPrng($token . $idx . 'd', $d);
            $solutions[] = $this->solvePoW($salt, $target);
        }

        $instr = null;
        if (!empty($challengeData['instrumentation']) && is_string($challengeData['instrumentation'])) {
            $instr = $this->solveInstrumentation($challengeData['instrumentation']);
        }

        return $this->redeemChallenge($token, $solutions, $instr);
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchChallenge(): array
    {
        $url = rtrim((string) $this->config['cap_endpoint'], '/') . '/challenge';
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Proofy challenge');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => $this->getDefaultHeaders(),
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false || $httpCode !== 200) {
            throw new Exception('Failed to fetch Proofy Cap challenge (HTTP ' . $httpCode . ')');
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data) || !empty($data['error'])) {
            throw new Exception('Proofy Cap challenge error: ' . ($data['error'] ?? 'Invalid JSON'));
        }

        return $data;
    }

    /**
     * @param array<int, int> $solutions
     * @param array<string, mixed>|null $instr
     */
    protected function redeemChallenge(string $token, array $solutions, ?array $instr): string
    {
        $url = rtrim((string) $this->config['cap_endpoint'], '/') . '/redeem';
        $payload = [
            'token' => $token,
            'solutions' => $solutions,
        ];
        if ($instr !== null) {
            $payload['instr'] = $instr;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Proofy redeem');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode($payload),
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => array_merge($this->getDefaultHeaders(), ['Content-Type: application/json']),
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false || $httpCode !== 200) {
            throw new Exception('Failed to redeem Proofy Cap challenge (HTTP ' . $httpCode . ')');
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data) || empty($data['success']) || empty($data['token'])) {
            throw new Exception('Proofy Cap redeem rejected: ' . ($data['error'] ?? 'Unknown error'));
        }

        return (string) $data['token'];
    }

    /**
     * @return array{http_code: int, data: array<string, mixed>}
     */
    protected function requestVerify(string $email, string $capToken): array
    {
        $ch = curl_init((string) $this->config['verify_url']);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Proofy verify');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode([
                'email' => $email,
                'response' => $capToken,
            ]),
            CURLOPT_TIMEOUT => (int) $this->config['timeout'],
            CURLOPT_HTTPHEADER => array_merge($this->getDefaultHeaders(), ['Content-Type: application/json']),
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            throw new Exception('Proofy verify cURL failed: ' . curl_error($ch));
        }

        $data = json_decode((string) $response, true);
        return [
            'http_code' => $httpCode,
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * Parses Proofy's verification response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function parseApiResponse(string $email, array $payload, int $httpCode = 200): array
    {
        $result = $this->createBaseResult($email);

        if ($httpCode !== 200 || isset($payload['Error']) || isset($payload['error'])) {
            $err = (string) ($payload['Error'] ?? $payload['error'] ?? $payload['message'] ?? ('HTTP ' . $httpCode));
            $result['errors'][] = 'Proofy API error: ' . $err;
            $result['smtp_status_code'] = 'api_error';
            return $result;
        }

        if (!isset($payload['status']) && !isset($payload['mx'])) {
            $result['errors'][] = 'Empty result from Proofy API';
            $result['smtp_status_code'] = 'api_error';
            return $result;
        }

        $status = (string) ($payload['status'] ?? 'unknown');
        $deliverability = is_array($payload['deliverability'] ?? null) ? $payload['deliverability'] : [];
        $mx = is_array($payload['mx'] ?? null) ? $payload['mx'] : [];

        $deliverable = (bool) ($deliverability['deliverable'] ?? false);
        $canConnect = (bool) ($deliverability['canConnect'] ?? false);
        $catchAll = (bool) ($deliverability['catchAll'] ?? false);
        $fullInbox = (bool) ($deliverability['fullInbox'] ?? false);
        $disabled = (bool) ($deliverability['disabled'] ?? false);
        $acceptsMail = (bool) ($mx['acceptsMail'] ?? false);

        $result['status'] = $status;
        $result['deliverable'] = $deliverable;
        $result['can_connect'] = $canConnect;
        $result['catch_all'] = $catchAll;
        $result['full_inbox'] = $fullInbox;
        $result['disabled'] = $disabled;
        $result['free_provider'] = (bool) ($payload['free'] ?? false);
        $result['role_account'] = (bool) ($payload['roleAccount'] ?? false);
        $result['is_disposable'] = (bool) ($payload['disposable'] ?? false);
        $result['possible_spam_trap'] = (bool) ($payload['possibleSpamTrap'] ?? false);
        $result['mx_records'] = is_array($mx['records'] ?? null) ? $mx['records'] : [];
        $result['accepts_mail'] = $acceptsMail;
        $result['raw'] = $payload;

        if (!($payload['syntax']['valid'] ?? true)) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = 'invalid_format';
            $result['errors'][] = 'Invalid email format';
            return $result;
        }

        if (!$acceptsMail) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['smtp_status_code'] = 'no_mx_records';
            $result['errors'][] = 'Domain does not accept mail';
            return $result;
        }

        if ($status === 'invalid' || $disabled || $fullInbox || ($canConnect && !$deliverable && !$catchAll && $status !== 'unknown')) {
            $result['is_valid'] = false;
            $result['smtp_valid'] = false;
            $result['confirmed_dead_mailbox'] = true;
            $result['smtp_status_code'] = $fullInbox ? 'mailbox_full' : ($disabled ? 'mailbox_disabled' : 'mailbox_not_found');
            $result['errors'][] = 'Mailbox rejected by Proofy SMTP check (' . $result['smtp_status_code'] . ')';
            return $result;
        }

        if ($status === 'valid' || $deliverable) {
            $result['is_valid'] = true;
            $result['smtp_valid'] = true;
            $result['smtp_status_code'] = $catchAll ? 'catch_all' : 'success';
            return $result;
        }

        $result['is_valid'] = true;
        $result['smtp_valid'] = $catchAll ? true : null;
        $result['smtp_status_code'] = $catchAll ? 'catch_all' : 'probe_inconclusive';
        return $result;
    }

    /**
     * FNV-1a + Xorshift32 PRNG used by Cap.js to expand challenge salt and target strings.
     */
    public function capPrng(string $seed, int $length): string
    {
        $t = 2166136261;
        $len = strlen($seed);
        for ($i = 0; $i < $len; $i++) {
            $t ^= ord($seed[$i]);
            $t = ($t + ($t << 1) + ($t << 4) + ($t << 7) + ($t << 8) + ($t << 24)) & 0xFFFFFFFF;
        }
        $s = '';
        while (strlen($s) < $length) {
            $t ^= ($t << 13) & 0xFFFFFFFF;
            $t ^= ($t >> 17) & 0x7FFF;
            $t ^= ($t << 5) & 0xFFFFFFFF;
            $s .= str_pad(dechex($t), 8, '0', STR_PAD_LEFT);
        }
        return substr($s, 0, $length);
    }

    /**
     * Solves a single Cap.js SHA-256 prefix Proof-of-Work challenge.
     */
    public function solvePoW(string $salt, string $targetHex): int
    {
        for ($nonce = 0; ; $nonce++) {
            if (str_starts_with(hash('sha256', $salt . $nonce), $targetHex)) {
                return $nonce;
            }
        }
    }

    /**
     * Decompresses the deflate-raw Cap.js instrumentation script and evaluates its state object.
     *
     * @return array<string, mixed>
     */
    protected function solveInstrumentation(string $base64Deflated): array
    {
        $raw = base64_decode($base64Deflated, true);
        if ($raw === false) {
            throw new Exception('Failed to base64 decode Cap instrumentation');
        }

        $jsCode = @gzinflate($raw);
        if ($jsCode === false) {
            throw new Exception('Failed to inflate Cap instrumentation');
        }

        $tableEnd = strpos($jsCode, ';(function(){');
        $posAfterBlock = strpos($jsCode, 'blocked:!0}');
        $posVar = $posAfterBlock !== false ? strpos($jsCode, ';return}var ', $posAfterBlock) : false;
        $mathEnd = $posVar !== false ? strpos($jsCode, '})();if(!', $posVar) : false;

        if ($tableEnd === false || $posVar === false || $mathEnd === false) {
            throw new Exception('Unexpected Cap instrumentation structure');
        }

        $tableJs = substr($jsCode, 0, $tableEnd + 1);
        $mathJs = substr($jsCode, $posVar + 8, $mathEnd - ($posVar + 8));

        if (!preg_match('/nonce:(_T[a-z0-9_]+\[\d+\])/', substr($jsCode, $mathEnd), $nonceMatch)) {
            throw new Exception('Could not locate instrumentation nonce');
        }
        $nonceExpr = $nonceMatch[1];

        $nodeScript = <<<JS
const navigator = { userAgent: "Mozilla/5.0" };
class FakeNode {
  constructor() { this.children = []; this.parentNode = null; this.innerText = ""; this.style = {}; }
  appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
  removeChild(c) { const i = this.children.indexOf(c); if (i > -1) this.children.splice(i, 1); c.parentNode = null; return c; }
  get lastElementChild() { return this.children[this.children.length - 1] || null; }
}
const document = {
  body: new FakeNode(),
  createElement: () => new FakeNode()
};
$tableJs
const state = (function() {
  $mathJs
})();
process.stdout.write(JSON.stringify({ i: $nonceExpr, state, ts: Date.now() }));
JS;

        $cmd = escapeshellcmd((string) $this->config['node_binary']) . ' -e ' . escapeshellarg($nodeScript);
        $out = shell_exec($cmd);
        $decoded = is_string($out) ? json_decode($out, true) : null;

        if (!is_array($decoded) || empty($decoded['i']) || empty($decoded['state'])) {
            throw new Exception('Failed to evaluate Cap instrumentation state');
        }

        return $decoded;
    }

    /**
     * @return array<int, string>
     */
    private function getDefaultHeaders(): array
    {
        return [
            'Origin: ' . $this->config['origin'],
            'Referer: ' . $this->config['referer'],
            'User-Agent: ' . $this->config['user_agent'],
            'Accept: */*',
            'Accept-Language: en-US,en;q=0.9',
            'Sec-Fetch-Dest: empty',
            'Sec-Fetch-Mode: cors',
            'Sec-Fetch-Site: same-site',
        ];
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
            'deliverable' => false,
            'can_connect' => false,
            'catch_all' => false,
            'full_inbox' => false,
            'disabled' => false,
            'confirmed_dead_mailbox' => false,
            'free_provider' => false,
            'role_account' => false,
            'is_disposable' => false,
            'possible_spam_trap' => false,
            'mx_records' => [],
            'accepts_mail' => false,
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
