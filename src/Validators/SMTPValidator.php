<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use Exception;
use Socket;

class SMTPValidator
{
    /** @var array<string, mixed> */
    private array $config;

    private readonly int $timeout;

    private readonly int $maxConnections;

    private readonly int $maxChecks;

    private readonly int $rateLimitDelay;

    /** @var array<string, string> Mail providers that refused this machine, with their status code */
    private array $refusedBy = [];

    /** @var array<string, bool> Whether a domain accepts mail for any address */
    private array $catchAllDomains = [];

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'timeout' => 10,
            'max_connections' => 3,
            'max_checks' => 50,
            'rate_limit_delay' => 3,
            'port' => 25,
            'check_catch_all' => true,
            'greylist_retries' => 0,
            'greylist_retry_delay' => 60,
            'helo_host' => null,
            'from_email' => null,
            'proxy' => null,
        ], $config);

        $this->timeout = (int)$this->config['timeout'];
        $this->maxConnections = (int)$this->config['max_connections'];
        $this->maxChecks = (int)$this->config['max_checks'];
        $this->rateLimitDelay = (int)$this->config['rate_limit_delay'];
    }

    /**
     * Validates email using SMTP connection
     *
     * smtp_valid is true when the server confirms the mailbox, false when it says the
     * mailbox does not exist, and null when it gives no answer about the mailbox.
     *
     * @param string $email Email address to validate
     * @return array<string, mixed> Validation result
     */
    public function validate(string $email): array
    {
        $result = [
            'email' => $email,
            'is_valid' => false,
            'smtp_valid' => false,
            'smtp_status_code' => 'disabled',
            'errors' => [],
            'warnings' => [],
            'smtp_response' => null,
            'retry_after' => null,
            'timestamp' => date('Y-m-d H:i:s'),
        ];

        try {
            // Extract domain from email
            $domain = $this->extractDomain($email);
            if ($domain === '' || $domain === '0') {
                $result['errors'][] = 'Invalid email format';
                $result['smtp_status_code'] = 'invalid_format';
                return $result;
            }

            // Get MX records for domain
            $mxRecords = $this->getMxRecords($domain);
            if ($mxRecords === []) {
                $result['errors'][] = 'No MX records found for domain';
                $result['smtp_status_code'] = 'no_mx_records';
                return $result;
            }

            // Try SMTP validation
            $smtpResult = $this->performSmtpValidation($email, $domain, $mxRecords);

            $result['smtp_valid'] = $smtpResult['valid'];
            $result['is_valid'] = $smtpResult['valid'];
            $result['smtp_response'] = $smtpResult['response'];
            $result['smtp_status_code'] = $smtpResult['status_code'];
            if ($smtpResult['status_code'] === 'greylisted') {
                // Greylisting accepts the same probe once some minutes have passed
                $result['retry_after'] = max(1, (int)$this->config['greylist_retry_delay']);
            }

            if ($smtpResult['error'] !== null) {
                $key = $smtpResult['valid'] === false ? 'errors' : 'warnings';
                $result[$key][] = $smtpResult['error'];
            }

        } catch (Exception $exception) {
            $result['is_valid'] = null;
            $result['smtp_valid'] = null;
            $result['warnings'][] = 'SMTP validation error: ' . $exception->getMessage();
            $result['smtp_status_code'] = 'connection_failure';
        }

        return $result;
    }

    /**
     * Asks the MX servers in priority order until one gives an answer
     *
     * @param array<string> $mxRecords MX records for the domain
     * @return array{valid: bool|null, response: string|null, error: string|null, status_code: string}
     */
    private function performSmtpValidation(string $email, string $domain, array $mxRecords): array
    {
        $result = $this->noAnswer('connection_failure', 'No MX server could be reached');

        foreach ($mxRecords as $mxRecord) {
            $provider = $this->providerOf($mxRecord);
            if (isset($this->refusedBy[$provider])) {
                return $this->noAnswer($this->refusedBy[$provider], $provider . ' already refused this machine');
            }

            $result = $this->connectToSmtpServer($mxRecord, $email, $domain);

            for ($retry = 0; $retry < (int)$this->config['greylist_retries'] && $result['status_code'] === 'greylisted'; $retry++) {
                sleep(max(0, (int)$this->config['greylist_retry_delay']));
                $result = $this->connectToSmtpServer($mxRecord, $email, $domain);
            }

            // Another MX is worth trying only when this one was unreachable
            if ($result['status_code'] !== 'connection_failure') {
                return $result;
            }
        }

        return $result;
    }

    /**
     * Connects to SMTP server and validates email
     *
     * @return array{valid: bool|null, response: string|null, error: string|null, status_code: string}
     */
    private function connectToSmtpServer(string $mxRecord, string $email, string $domain): array
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return $this->noAnswer('connection_failure', 'Failed to create socket');
        }

        try {
            socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $this->timeout, 'usec' => 0]);
            socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => $this->timeout, 'usec' => 0]);

            $proxy = $this->proxy();
            if ($proxy === null) {
                if (!@socket_connect($socket, $mxRecord, (int)$this->config['port'])) {
                    return $this->noAnswer('connection_failure', 'Failed to connect to SMTP server ' . $mxRecord);
                }
            } else {
                if (!@socket_connect($socket, $proxy['host'], $proxy['port'])) {
                    return $this->noAnswer('connection_failure', 'Failed to connect to the SOCKS5 proxy ' . $proxy['host'] . ':' . $proxy['port']);
                }

                $refusal = $this->connectThroughProxy($socket, $proxy, $mxRecord, (int)$this->config['port']);
                if ($refusal !== null) {
                    return $this->noAnswer('connection_failure', $refusal);
                }
            }

            $steps = [
                'Connection' => null,
                'EHLO' => 'EHLO ' . $this->heloHost(),
                'MAIL FROM' => 'MAIL FROM:<' . $this->envelopeSender() . '>',
            ];
            foreach ($steps as $step => $command) {
                $response = $this->exchange($socket, $command);

                // A server that does not know EHLO answers 5xx and expects HELO (RFC 5321, 4.1.1.1)
                if ($step === 'EHLO' && str_starts_with($response, '5') && !$this->isIpBlocked($response)) {
                    $step = 'HELO';
                    $response = $this->exchange($socket, 'HELO ' . $this->heloHost());
                }

                if (!$this->isPositiveResponse($response)) {
                    return $this->refusedBeforeRecipient($mxRecord, $step, $response);
                }
            }

            $response = $this->exchange($socket, 'RCPT TO:<' . $email . '>');
            $statusCode = $response === '' ? 'connection_failure' : $this->analyzeSmtpResponse($response);

            $catchAllUnchecked = false;
            if ($statusCode === 'success') {
                $catchAll = $this->isCatchAll($socket, $domain);
                if ($catchAll === true) {
                    $statusCode = 'catch_all';
                } elseif ($catchAll === null) {
                    // Without that answer an accepted RCPT TO does not confirm the mailbox
                    $statusCode = 'unknown';
                    $catchAllUnchecked = true;
                }
            }
            if ($statusCode === 'ip_blocked') {
                $this->refusedBy[$this->providerOf($mxRecord)] = $statusCode;
            }

            $this->sendCommand($socket, 'QUIT');

            return [
                'valid' => match ($statusCode) {
                    'success' => true,
                    // A full mailbox exists, so it is not a rejected address
                    'mailbox_not_found', 'mailbox_disabled' => false,
                    default => null,
                },
                'response' => $response,
                'error' => match ($statusCode) {
                    'success' => null,
                    'catch_all' => 'The domain accepts mail for any address, so the mailbox is not confirmed',
                    'unknown' => $catchAllUnchecked
                        ? 'The server accepted the address but did not say whether it accepts any address'
                        : 'RCPT TO command failed: ' . $response,
                    default => 'RCPT TO command failed: ' . $response,
                },
                'status_code' => $statusCode,
            ];
        } finally {
            socket_close($socket);
        }
    }

    /**
     * The SOCKS5 proxy the SMTP session goes through, so that the mail server sees
     * the address of the proxy. Format: socks5://[user:password@]host:port
     *
     * @return array{host: string, port: int, user: string|null, password: string|null}|null
     */
    private function proxy(): ?array
    {
        $proxy = $this->config['proxy'] ?? null;
        if (!is_string($proxy) || trim($proxy) === '') {
            return null;
        }

        $parts = parse_url(trim($proxy));
        if (!is_array($parts) || !isset($parts['host']) || !in_array($parts['scheme'] ?? 'socks5', ['socks5', 'socks5h'], true)) {
            throw new Exception('Invalid proxy, expected socks5://host:port');
        }

        return [
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 1080,
            'user' => isset($parts['user']) ? rawurldecode($parts['user']) : null,
            'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
        ];
    }

    /**
     * Asks the SOCKS5 proxy (RFC 1928) to connect to the mail server.
     * Returns null on success, or the reason the proxy gave no connection.
     *
     * @param array{host: string, port: int, user: string|null, password: string|null} $proxy
     */
    private function connectThroughProxy(Socket $socket, array $proxy, string $host, int $port): ?string
    {
        $withLogin = $proxy['user'] !== null;
        @socket_write($socket, $withLogin ? "\x05\x02\x00\x02" : "\x05\x01\x00");

        $method = $this->readBytes($socket, 2);
        if ($method === null || $method[0] !== "\x05" || $method[1] === "\xff") {
            return 'The SOCKS5 proxy refused the connection';
        }

        if ($method[1] === "\x02") {
            if (!$withLogin) {
                return 'The SOCKS5 proxy asks for a user name and password';
            }

            // User name and password (RFC 1929)
            $user = (string)$proxy['user'];
            $password = (string)$proxy['password'];
            @socket_write($socket, "\x01" . chr(strlen($user)) . $user . chr(strlen($password)) . $password);

            $login = $this->readBytes($socket, 2);
            if ($login === null || $login[1] !== "\x00") {
                return 'The SOCKS5 proxy rejected the user name or password';
            }
        }

        // The proxy resolves the host name, so the lookup also happens on its side
        @socket_write($socket, "\x05\x01\x00\x03" . chr(strlen($host)) . $host . pack('n', $port));

        $reply = $this->readBytes($socket, 4);
        if ($reply === null || $reply[1] !== "\x00") {
            return 'The SOCKS5 proxy could not connect to ' . $host
                . ($reply === null ? '' : ' (reply code ' . ord($reply[1]) . ')');
        }

        // The rest of the reply is the address the proxy connected from
        $addressLength = match ($reply[3]) {
            "\x01" => 4,
            "\x04" => 16,
            default => ord($this->readBytes($socket, 1) ?? "\x00"),
        };

        return $this->readBytes($socket, $addressLength + 2) === null
            ? 'The SOCKS5 proxy closed the connection to ' . $host
            : null;
    }

    private function readBytes(Socket $socket, int $length): ?string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = @socket_read($socket, $length - strlen($bytes));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /**
     * The server refused the session before the mailbox was mentioned
     *
     * @return array{valid: null, response: string|null, error: string, status_code: string}
     */
    private function refusedBeforeRecipient(string $mxRecord, string $step, string $response): array
    {
        if ($response === '') {
            return $this->noAnswer('connection_failure', $step . ' got no reply from ' . $mxRecord);
        }

        $statusCode = $this->isIpBlocked($response) ? 'ip_blocked' : 'server_error';
        if ($statusCode === 'ip_blocked' || str_starts_with($response, '5')) {
            // The refusal does not depend on the recipient, so asking again would not help
            $this->refusedBy[$this->providerOf($mxRecord)] = $statusCode;
        }

        return $this->noAnswer($statusCode, $step . ' refused: ' . $response, $response);
    }

    /**
     * @return array{valid: null, response: string|null, error: string, status_code: string}
     */
    private function noAnswer(string $statusCode, string $error, ?string $response = null): array
    {
        return ['valid' => null, 'response' => $response, 'error' => $error, 'status_code' => $statusCode];
    }

    /**
     * Checks in the open session whether the domain also accepts an address that cannot exist.
     *
     * Null when the server gave no usable answer: some servers hold back the reply for an
     * unknown recipient longer than the timeout, and that silence is not a rejection.
     */
    private function isCatchAll(Socket $socket, string $domain): ?bool
    {
        if (!$this->config['check_catch_all']) {
            return false;
        }

        $domain = strtolower($domain);
        if (isset($this->catchAllDomains[$domain])) {
            return $this->catchAllDomains[$domain];
        }

        $response = $this->exchange($socket, 'RCPT TO:<no-such-user-' . bin2hex(random_bytes(6)) . '@' . $domain . '>');
        $statusCode = $response === '' ? 'connection_failure' : $this->analyzeSmtpResponse($response);

        if ($statusCode === 'success') {
            return $this->catchAllDomains[$domain] = true;
        }
        if (str_starts_with($response, '5') && $statusCode !== 'ip_blocked') {
            return $this->catchAllDomains[$domain] = false;
        }

        return null;
    }

    /**
     * Part of the MX hostname shared by all customers of a mail provider,
     * e.g. mail.protection.outlook.com
     */
    private function providerOf(string $mxRecord): string
    {
        $host = strtolower(rtrim($mxRecord, '.'));
        $parent = substr((string)strstr($host, '.'), 1);

        // Keep the whole host when the parent could be a public suffix such as co.uk
        return preg_match('/^[^.]{4,}\.|\..+\./', $parent) === 1 ? $parent : $host;
    }

    /**
     * Sends a command (null only reads the greeting) and returns the reply
     */
    private function exchange(Socket $socket, ?string $command): string
    {
        if ($command !== null) {
            $this->sendCommand($socket, $command);
        }

        return $this->readSocketResponse($socket);
    }

    /**
     * Hostname announced in HELO.
     *
     * Mail servers reject "localhost", so use the configured helo_host, then
     * this machine's own name when it is fully qualified, then the domain of
     * from_email. "localhost" is only the last resort. helo_host may also be a
     * public IP address in brackets, e.g. "[203.0.113.5]" (RFC 5321, 4.1.3).
     */
    private function heloHost(): string
    {
        $candidates = [
            $this->config['helo_host'] ?? null,
            gethostname() ?: null,
        ];

        $sender = $this->envelopeSender();
        if ($sender !== '') {
            $candidates[] = substr((string)strrchr($sender, '@'), 1);
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && ($this->isFullyQualifiedHost($candidate) || $this->isAddressLiteral($candidate))) {
                return $candidate;
            }
        }

        return 'localhost';
    }

    /**
     * Address used in MAIL FROM, or an empty string for the null sender.
     *
     * Without a configured from_email the probe uses the null sender "<>",
     * which RFC 5321 requires servers to accept. A made-up address on a
     * domain that cannot receive mail gets the probe rejected instead.
     */
    private function envelopeSender(): string
    {
        $from = $this->config['from_email'] ?? null;
        if (!is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return $from;
    }

    private function isAddressLiteral(string $host): bool
    {
        return preg_match('/^\[([\d.]+)\]$/', $host, $matches) === 1
            && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function isFullyQualifiedHost(string $host): bool
    {
        return str_contains($host, '.')
            && !str_ends_with($host, '.local')
            && !str_ends_with($host, '.localdomain')
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Maps the reply to RCPT TO to a status code
     */
    private function analyzeSmtpResponse(string $response): string
    {
        $response = trim($response);

        if (preg_match('/^([245])\d{2}/', $response, $matches) !== 1) {
            return 'unknown';
        }
        if ($matches[1] === '2') {
            // 252 means "cannot verify the user, will try to deliver" and confirms nothing
            return str_starts_with($response, '252') ? 'unknown' : 'success';
        }
        if ($this->isIpBlocked($response)) {
            return 'ip_blocked';
        }
        // 4xx is temporary (greylisting, overload) and says nothing about the mailbox
        if ($matches[1] === '4') {
            return preg_match('/gr[ae]y-?list|(try|come back)( again)? (later|soon)|temporary deferral/i', $response) === 1 ? 'greylisted' : 'server_error';
        }

        if (preg_match('/\b5\.2\.2\b|mailbox (is )?full|over ?quota|out of storage/i', $response) === 1) {
            return 'mailbox_full';
        }
        if (preg_match('/\b5\.2\.1\b|(account|mailbox|user)( is| has been)? (disabled|inactive)/i', $response) === 1) {
            return 'mailbox_disabled';
        }

        $notFound = preg_match(
            '/\b5\.1\.(1|10)\b|5\.4\.1 recipient address rejected|NoSuchUser|does(n\'t| not) exist'
            . '|(user|recipient|mailbox|address|addressee) (is )?(unknown|not found)|(unknown|invalid) (user|recipient|mailbox)'
            . '|no such (user|recipient|mailbox|address)|no mailbox here|unrouteable address|undeliverable address/i',
            $response
        ) === 1;

        // These texts are also used for policy refusals, so they count only when the reply names no policy
        $notFound = $notFound || (
            preg_match('/mailbox unavailable|(address|recipient|mailbox|user) (is )?invalid/i', $response) === 1
            && preg_match('/spam|policy|relay|denied|blocked|reputation|authenticat|not permitted|not allowed/i', $response) !== 1
        );

        return $notFound ? 'mailbox_not_found' : 'server_error';
    }

    /**
     * True when the reply is about this machine (blocklist, reverse DNS, HELO name), not the mailbox
     */
    private function isIpBlocked(string $response): bool
    {
        return preg_match(
            '/spamhaus|spamcop|barracudacentral|\b(rbl|dnsbl|pbl|ptr|rdns)\b|block ?list|black ?list|blocked using'
            . '|reverse[- ](dns|host)|5\.7\.25\b|(invalid|bad) helo|helo (name|command) rejected|(poor|bad|low) reputation'
            . '|host network not allowed|access denied for \S*\[[\d.]+\]/i',
            $response
        ) === 1;
    }

    /**
     * Sends command to SMTP server
     *
     * @param Socket $socket Socket connection
     * @param string $command Command to send
     */
    private function sendCommand(Socket $socket, string $command): void
    {
        $command .= "\r\n";
        @socket_write($socket, $command, strlen($command));
    }

    /**
     * Reads response from SMTP server
     *
     * @param Socket $socket Socket connection
     * @return string Server response
     */
    private function readSocketResponse(Socket $socket): string
    {
        $response = '';
        while (($data = @socket_read($socket, 1024)) !== false) {
            if ($data === '') {
                break;
            }

            $response .= $data;
            // "250-" lines continue the reply, "250 " ends it
            if (preg_match('/(^|\n)\d{3}( [^\n]*)?\r?\n$/', $response) === 1) {
                break;
            }
        }

        return trim($response);
    }

    /**
     * Checks if SMTP response is positive
     *
     * @param string $response SMTP response
     * @return bool True if response is positive
     */
    private function isPositiveResponse(string $response): bool
    {
        $code = substr($response, 0, 3);
        return in_array($code, ['250', '220', '221'], true);
    }

    /**
     * Gets MX records for domain
     *
     * @param string $domain Domain name
     * @return array<string> MX records
     */
    protected function getMxRecords(string $domain): array
    {
        $mxRecords = [];
        $mxWeights = [];

        if (getmxrr($domain, $mxRecords, $mxWeights)) {
            // Sort by priority (weight)
            array_multisort($mxWeights, SORT_ASC, $mxRecords);

            // An empty host is a null MX: the domain accepts no mail (RFC 7505)
            return array_values(array_filter($mxRecords, static fn (string $host): bool => trim($host, " .") !== ''));
        }

        // Without MX records, mail goes to the domain's own address (RFC 5321, 5.1)
        return gethostbyname($domain) !== $domain ? [$domain] : [];
    }

    /**
     * Extracts domain from email address
     *
     * @param string $email Email address
     * @return string Domain name
     */
    private function extractDomain(string $email): string
    {
        $atPos = strrchr($email, "@");
        return $atPos ? substr($atPos, 1) : '';
    }

    /**
     * Validates multiple emails using SMTP
     *
     * @param array<string> $emails Array of email addresses
     * @return array<array<string, mixed>> Array of validation results
     */
    public function validateBatch(array $emails): array
    {
        $results = [];
        $connectionCount = 0;
        $checkCount = 0;

        foreach ($emails as $email) {
            // Rate limiting
            if ($checkCount >= $this->maxChecks) {
                $results[] = [
                    'email' => $email,
                    'is_valid' => null,
                    'smtp_valid' => null,
                    'smtp_status_code' => 'not_checked',
                    'errors' => ['Rate limit exceeded'],
                    'warnings' => [],
                    'smtp_response' => null,
                    'timestamp' => date('Y-m-d H:i:s'),
                ];
                continue;
            }

            // Connection limiting
            if ($connectionCount >= $this->maxConnections) {
                sleep($this->rateLimitDelay);
                $connectionCount = 0;
            }

            $results[] = $this->validate($email);
            $connectionCount++;
            $checkCount++;

            // Small delay between checks
            usleep(100000); // 0.1 second
        }

        return $results;
    }

    /**
     * Gets configuration value
     *
     * @param string $key Configuration key
     * @param mixed $default Default value
     * @return mixed Configuration value
     */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    /**
     * Sets configuration value
     *
     * @param string $key Configuration key
     * @param mixed $value Configuration value
     */
    public function setConfig(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }
}
