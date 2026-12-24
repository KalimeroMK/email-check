<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck;

use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Data\EnvFile;
use KalimeroMK\EmailCheck\Detectors\DisposableEmailDetector;
use KalimeroMK\EmailCheck\Detectors\FreeProviderDetector;
use KalimeroMK\EmailCheck\Detectors\RoleAccountDetector;
use KalimeroMK\EmailCheck\Validators\DNSValidator;
use KalimeroMK\EmailCheck\Validators\DnsCheckerApiValidator;
use KalimeroMK\EmailCheck\Validators\HunterApiValidator;
use KalimeroMK\EmailCheck\Validators\ProofyApiValidator;
use KalimeroMK\EmailCheck\Validators\SMTPValidator;
use KalimeroMK\EmailCheck\Validators\UseBouncerApiValidator;
use KalimeroMK\EmailCheck\Validators\PatternValidator;
use KalimeroMK\EmailCheck\Detectors\DomainSuggestion;
use Exception;
use Throwable;

class EmailValidator
{
    private readonly DnsCheckerInterface $dnsValidator;

    private readonly DisposableEmailDetector $disposableDetector;

    private readonly SMTPValidator $smtpValidator;

    private readonly DnsCheckerApiValidator $dnsCheckerApiValidator;

    private readonly ProofyApiValidator $proofyApiValidator;

    private readonly HunterApiValidator $hunterApiValidator;

    private readonly UseBouncerApiValidator $useBouncerApiValidator;

    private readonly PatternValidator $patternValidator;

    private readonly RoleAccountDetector $roleAccountDetector;

    private readonly FreeProviderDetector $freeProviderDetector;

    private readonly DomainSuggestion $domainSuggestion;

    /** @var array<string, mixed> */
    private array $config;


    /** @param array<string, mixed> $config */
    public function __construct(
        array $config = [],
        ?DnsCheckerInterface $dnsValidator = null,
        ?DnsCheckerApiValidator $dnsCheckerApiValidator = null,
        ?ProofyApiValidator $proofyApiValidator = null,
        ?HunterApiValidator $hunterApiValidator = null,
        ?UseBouncerApiValidator $useBouncerApiValidator = null,
        ?SMTPValidator $smtpValidator = null,
    ) {
        // Load configuration from .env file if available
        $envConfig = [];
        try {
            $envConfig = $this->loadEnvConfig();
        } catch (Exception) {
            // If .env file doesn't exist or has errors, continue with defaults
        }

        // Merge configurations: defaults < .env < user provided
        $this->config = array_merge([
            'check_mx' => true,
            'check_a' => true,
            'check_spf' => false,
            'check_dmarc' => false,
            'use_advanced_validation' => true,
            'check_disposable' => false,
            'disposable_strict' => true,
            'check_smtp' => false,
            'experimental' => false,
            'experimental_providers' => ['dnschecker'],
            'check_dnschecker' => false,
            'dnschecker_timeout' => 15,
            'dnschecker_concurrency' => 3,
            'check_proofy' => false,
            'proofy_timeout' => 25,
            'check_hunter' => false,
            'hunter_api_key' => null,
            'hunter_timeout' => 15,
            'check_usebouncer' => false,
            'usebouncer_api_key' => null,
            'usebouncer_timeout' => 10,
            'enable_pattern_filtering' => true,
            'pattern_strict_mode' => false,
            'smtp_timeout' => 10,
            'smtp_max_connections' => 3,
            'smtp_max_checks' => 50,
            'smtp_rate_limit_delay' => 3,
            'smtp_helo_host' => null,
            'smtp_proxy' => null,
            'smtp_check_catch_all' => true,
            'smtp_greylist_retries' => 0,
            'smtp_greylist_retry_delay' => 60,
            'smtp_from_email' => null,
        ], $envConfig, $config);

        if (!empty($this->config['experimental']) && is_array($this->config['experimental_providers'])) {
            foreach ($this->config['experimental_providers'] as $expProvider) {
                $p = strtolower(trim((string) $expProvider));
                if ($p === 'dnschecker') {
                    $this->config['check_dnschecker'] = true;
                } elseif ($p === 'proofy') {
                    $this->config['check_proofy'] = true;
                } elseif ($p === 'hunter') {
                    $this->config['check_hunter'] = true;
                }
            }
        }

        $this->dnsValidator = $dnsValidator ?? new DNSValidator($this->config);
        $this->disposableDetector = new DisposableEmailDetector();
        $this->patternValidator = new PatternValidator($this->config);
        $this->roleAccountDetector = new RoleAccountDetector();
        $this->freeProviderDetector = new FreeProviderDetector();
        $this->domainSuggestion = new DomainSuggestion();

        // Initialize SMTP validator with SMTP-specific config
        $smtpConfig = [
            'timeout' => $this->config['smtp_timeout'],
            'max_connections' => $this->config['smtp_max_connections'],
            'max_checks' => $this->config['smtp_max_checks'],
            'rate_limit_delay' => $this->config['smtp_rate_limit_delay'],
            'helo_host' => $this->config['smtp_helo_host'],
            'proxy' => $this->config['smtp_proxy'],
            'check_catch_all' => $this->config['smtp_check_catch_all'],
            'greylist_retries' => $this->config['smtp_greylist_retries'],
            'greylist_retry_delay' => $this->config['smtp_greylist_retry_delay'],
            'from_email' => $this->config['smtp_from_email'],
        ];
        $this->smtpValidator = $smtpValidator ?? new SMTPValidator($smtpConfig);
        $this->dnsCheckerApiValidator = $dnsCheckerApiValidator ?? new DnsCheckerApiValidator([
            'timeout' => $this->config['dnschecker_timeout'],
            'concurrency' => $this->config['dnschecker_concurrency'],
        ]);
        $this->proofyApiValidator = $proofyApiValidator ?? new ProofyApiValidator([
            'timeout' => $this->config['proofy_timeout'],
        ]);
        $this->hunterApiValidator = $hunterApiValidator ?? new HunterApiValidator([
            'api_key' => $this->config['hunter_api_key'],
            'timeout' => $this->config['hunter_timeout'],
        ]);
        $this->useBouncerApiValidator = $useBouncerApiValidator ?? new UseBouncerApiValidator([
            'api_key' => $this->config['usebouncer_api_key'],
            'timeout' => $this->config['usebouncer_timeout'],
        ]);
    }

    /**
     * Loads configuration from .env file
     *
     * @return array<string, mixed>
     */
    private function loadEnvConfig(): array
    {
        $env = EnvFile::load(__DIR__ . '/../.env');
        if ($env === []) {
            return [];
        }

        // Convert .env values to config array
        $config = [];

        // SMTP validation configuration
        if (isset($env['CHECK_SMTP'])) {
            $config['check_smtp'] = filter_var($env['CHECK_SMTP'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['SMTP_TIMEOUT'])) {
            $config['smtp_timeout'] = (int)$env['SMTP_TIMEOUT'];
        }

        if (isset($env['SMTP_GREYLIST_RETRIES'])) {
            $config['smtp_greylist_retries'] = (int)$env['SMTP_GREYLIST_RETRIES'];
        }

        if (isset($env['SMTP_GREYLIST_RETRY_DELAY'])) {
            $config['smtp_greylist_retry_delay'] = (int)$env['SMTP_GREYLIST_RETRY_DELAY'];
        }

        if (isset($env['SMTP_PROXY']) && $env['SMTP_PROXY'] !== '') {
            $config['smtp_proxy'] = $env['SMTP_PROXY'];
        }

        if (isset($env['SMTP_HELO_HOST'])) {
            $config['smtp_helo_host'] = $env['SMTP_HELO_HOST'];
        }

        if (isset($env['SMTP_FROM_EMAIL'])) {
            $config['smtp_from_email'] = $env['SMTP_FROM_EMAIL'];
        }

        if (isset($env['CHECK_DNSCHECKER'])) {
            $config['check_dnschecker'] = filter_var($env['CHECK_DNSCHECKER'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['DNSCHECKER_TIMEOUT'])) {
            $config['dnschecker_timeout'] = (int)$env['DNSCHECKER_TIMEOUT'];
        }

        if (isset($env['DNSCHECKER_CONCURRENCY'])) {
            $config['dnschecker_concurrency'] = (int)$env['DNSCHECKER_CONCURRENCY'];
        }

        if (isset($env['EXPERIMENTAL'])) {
            $config['experimental'] = filter_var($env['EXPERIMENTAL'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['EXPERIMENTAL_PROVIDERS']) && $env['EXPERIMENTAL_PROVIDERS'] !== '') {
            $config['experimental_providers'] = array_values(array_filter(array_map('trim', explode(',', $env['EXPERIMENTAL_PROVIDERS']))));
        }

        if (isset($env['CHECK_PROOFY'])) {
            $config['check_proofy'] = filter_var($env['CHECK_PROOFY'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['PROOFY_TIMEOUT'])) {
            $config['proofy_timeout'] = (int)$env['PROOFY_TIMEOUT'];
        }

        if (isset($env['CHECK_HUNTER'])) {
            $config['check_hunter'] = filter_var($env['CHECK_HUNTER'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['HUNTER_API_KEY']) && $env['HUNTER_API_KEY'] !== '') {
            $config['hunter_api_key'] = $env['HUNTER_API_KEY'];
        }

        if (isset($env['HUNTER_TIMEOUT'])) {
            $config['hunter_timeout'] = (int)$env['HUNTER_TIMEOUT'];
        }

        if (isset($env['CHECK_USEBOUNCER'])) {
            $config['check_usebouncer'] = filter_var($env['CHECK_USEBOUNCER'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['USEBOUNCER_API_KEY']) && $env['USEBOUNCER_API_KEY'] !== '') {
            $config['usebouncer_api_key'] = $env['USEBOUNCER_API_KEY'];
        }

        if (isset($env['USEBOUNCER_TIMEOUT'])) {
            $config['usebouncer_timeout'] = (int)$env['USEBOUNCER_TIMEOUT'];
        }

        if (isset($env['CHECK_DISPOSABLE'])) {
            $config['check_disposable'] = filter_var($env['CHECK_DISPOSABLE'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['DISPOSABLE_STRICT'])) {
            $config['disposable_strict'] = filter_var($env['DISPOSABLE_STRICT'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['ENABLE_PATTERN_FILTERING'])) {
            $config['enable_pattern_filtering'] = filter_var($env['ENABLE_PATTERN_FILTERING'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($env['PATTERN_STRICT_MODE'])) {
            $config['pattern_strict_mode'] = filter_var($env['PATTERN_STRICT_MODE'], FILTER_VALIDATE_BOOLEAN);
        }

        return $config;
    }

    /**
     * Validates an email address with advanced checks
     * @return mixed[]
     */
    public function validate(string $email): array
    {
        $result = $this->createBaseResult($email);

        // The checks run on the address without surrounding whitespace and with an ASCII domain
        $email = $this->normalizeEmail($email);
        $result['role_account'] = $this->roleAccountDetector->isRoleAccount($email);
        $result['free_provider'] = $this->freeProviderDetector->isFreeProvider($email);

        // 0. Pattern filtering (fast rejection of known invalid patterns)
        if ($this->config['enable_pattern_filtering']) {
            $patternResult = $this->patternValidator->validate($email);
            $result['pattern_valid'] = $patternResult['pattern_valid'];
            $result['pattern_status'] = $patternResult['pattern_status'];
            $result['matched_pattern'] = $patternResult['matched_pattern'];

            if (!$patternResult['pattern_valid']) {
                $result['errors'] = array_merge($result['errors'], $patternResult['errors']);
                $result['smtp_status_code'] = 'invalid_format';
                return $this->withVerdict($result, $email, 'undeliverable', 'invalid_email');
            }

            if (!empty($patternResult['warnings'])) {
                $result['warnings'] = array_merge($result['warnings'], $patternResult['warnings']);
            }
        }

        // 1. Basic format validation
        if (!$this->isValidFormat($email)) {
            $result['errors'][] = 'Invalid email format';
            $result['smtp_status_code'] = 'invalid_format';
            return $this->withVerdict($result, $email, 'undeliverable', 'invalid_email');
        }

        // 1.1. Disposable email check (if enabled)
        if ($this->config['check_disposable']) {
            $isDisposable = $this->disposableDetector->isDisposable($email);
            $result['is_disposable'] = $isDisposable;

            if ($isDisposable) {
                if ($this->config['disposable_strict']) {
                    $result['errors'][] = 'Disposable email address not allowed';
                    return $this->withVerdict($result, $email, 'risky', 'low_quality');
                }

                $result['warnings'][] = 'Disposable email address detected';
            }
        }

        // 2. Extract domain
        $atPos = strrchr($email, "@");
        $domain = $atPos ? substr($atPos, 1) : '';
        if ($domain === '' || $domain === '0') {
            $result['errors'][] = 'No domain found';
            return $this->withVerdict($result, $email, 'undeliverable', 'invalid_email');
        }

        // 2.1. Handle IDN (Internationalized Domain Names) conversion
        $domain = $this->normalizeDomainForValidation($domain);

        // 3. DNS checks
        $dnsResult = $this->dnsValidator->validateDomain($domain);
        $result['dns_checks'] = $dnsResult;

        // Without MX records mail goes to the domain's own address (RFC 5321, 5.1),
        // unless the domain publishes a null MX (RFC 7505)
        $hasMx = (bool)($dnsResult['has_mx'] ?? false);
        $domainValid = $hasMx || (($dnsResult['has_a'] ?? false) && !($dnsResult['has_null_mx'] ?? false));
        $lookupFailed = !$domainValid && !empty($dnsResult['lookup_failed']);
        $result['domain_valid'] = $domainValid;

        $dnsWarnings = [];

        if ($domainValid && !$hasMx) {
            $dnsWarnings[] = 'Domain has no MX record, mail goes to its A record';
        }

        if (($this->config['check_spf'] ?? false) && !($dnsResult['has_spf'] ?? false)) {
            $dnsWarnings[] = 'Domain is missing SPF record';
        }

        if (($this->config['check_dmarc'] ?? false) && !($dnsResult['has_dmarc'] ?? false)) {
            $dnsWarnings[] = 'Domain is missing DMARC record';
        }

        if ($dnsWarnings !== []) {
            $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], $dnsWarnings)));
        }

        // 4. Advanced checks
        if ($this->config['use_advanced_validation']) {
            $advancedResult = $this->performAdvancedValidation($email);
            $result['advanced_checks'] = $advancedResult;
        }

        // 5. SMTP validation (if enabled)
        if ($this->config['check_smtp'] && $domainValid) {
            try {
                $smtpResult = $this->smtpValidator->validate($email);
                $result['smtp_valid'] = $smtpResult['smtp_valid'];
                $result['smtp_response'] = $smtpResult['smtp_response'];
                $result['smtp_status_code'] = $smtpResult['smtp_status_code'];
                $result['retry_after'] = $smtpResult['retry_after'] ?? null;

                if ($smtpResult['smtp_valid'] !== true) {
                    $reasons = array_merge($smtpResult['errors'], $smtpResult['warnings']);
                    $result['warnings'][] = 'SMTP validation: ' . ($reasons[0] ?? $smtpResult['smtp_status_code']);
                }
            } catch (Exception $e) {
                $result['smtp_valid'] = null;
                $result['smtp_response'] = 'Error: ' . $e->getMessage();
                $result['smtp_status_code'] = 'connection_failure';
                $result['warnings'][] = 'SMTP validation error: ' . $e->getMessage();
            }
        }

        // 5.1. Experimental remote verifiers (DNSChecker, Proofy, Hunter)
        $providerFailed = false;
        if ($this->config['check_dnschecker'] && $domainValid) {
            try {
                $dcResult = $this->dnsCheckerApiValidator->validate($email);
                $result['dnschecker_checks'] = $dcResult;

                if ($result['smtp_valid'] === null) {
                    $result['smtp_valid'] = $dcResult['smtp_valid'];
                    $result['smtp_response'] = $dcResult['smtp_response'];
                    $result['smtp_status_code'] = $dcResult['smtp_status_code'];
                }

                if (!empty($dcResult['confirmed_dead_mailbox']) || $dcResult['is_valid'] === false) {
                    $providerFailed = true;
                    $result['errors'] = array_values(array_unique(array_merge($result['errors'], $dcResult['errors'])));
                } elseif ($dcResult['is_valid'] === null) {
                    // No verdict from the provider says nothing about the mailbox
                    $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], $dcResult['errors'])));
                }

                if (!empty($dcResult['warnings'])) {
                    $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], $dcResult['warnings'])));
                }
            } catch (Exception $e) {
                $result['warnings'][] = 'DNSChecker validation error: ' . $e->getMessage();
            }
        }

        if ($this->config['check_proofy'] && $domainValid) {
            try {
                $proofyResult = $this->proofyApiValidator->validate($email);
                $result['proofy_checks'] = $proofyResult;

                if ($result['smtp_valid'] === null) {
                    $result['smtp_valid'] = $proofyResult['smtp_valid'];
                    $result['smtp_status_code'] = $proofyResult['smtp_status_code'];
                }

                if (!empty($proofyResult['confirmed_dead_mailbox']) || $proofyResult['is_valid'] === false) {
                    $providerFailed = true;
                    $result['errors'] = array_values(array_unique(array_merge($result['errors'], $proofyResult['errors'])));
                } elseif ($proofyResult['is_valid'] === null) {
                    // No verdict from the provider says nothing about the mailbox
                    $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], $proofyResult['errors'])));
                }
            } catch (Exception $e) {
                $result['warnings'][] = 'Proofy validation error: ' . $e->getMessage();
            }
        }

        if ($this->config['check_hunter'] && $domainValid) {
            try {
                $hunterResult = $this->hunterApiValidator->validate($email);
                $result['hunter_checks'] = $hunterResult;

                if (!empty($hunterResult['is_disposable'])) {
                    $result['is_disposable'] = true;
                }

                if ($result['smtp_valid'] === null && $hunterResult['smtp_valid'] !== null) {
                    $result['smtp_valid'] = $hunterResult['smtp_valid'];
                    $result['smtp_status_code'] = $hunterResult['smtp_status_code'];
                }

                if (!empty($hunterResult['confirmed_dead_mailbox']) || $hunterResult['is_valid'] === false) {
                    $providerFailed = true;
                    $result['errors'] = array_values(array_unique(array_merge($result['errors'], $hunterResult['errors'])));
                } elseif ($hunterResult['is_valid'] === null) {
                    // No verdict from the provider says nothing about the mailbox
                    $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], $hunterResult['errors'])));
                }
            } catch (Exception $e) {
                $result['warnings'][] = 'Hunter validation error: ' . $e->getMessage();
            }
        }

        // 5.2. UseBouncer mailbox verification (official API, needs an API key)
        if ($this->config['check_usebouncer'] && $domainValid) {
            $bouncerResult = $this->useBouncerApiValidator->validate($email);
            $result['usebouncer_checks'] = $bouncerResult;

            // A UseBouncer verdict replaces the local SMTP probe, which fails when this machine's IP is blocked
            if ($bouncerResult['smtp_valid'] !== null || $result['smtp_valid'] === null) {
                $result['smtp_valid'] = $bouncerResult['smtp_valid'];
                $result['smtp_status_code'] = $bouncerResult['smtp_status_code'];
            }

            if ($bouncerResult['is_disposable']) {
                $result['is_disposable'] = true;
            }

            if ($bouncerResult['retry_after'] !== null) {
                $result['retry_after'] = $bouncerResult['retry_after'];
            }

            if ($bouncerResult['is_valid'] === false) {
                $providerFailed = true;
                $result['errors'] = array_values(array_unique(array_merge($result['errors'], $bouncerResult['errors'])));
            } elseif ($bouncerResult['is_valid'] === null) {
                $result['warnings'] = array_merge($result['warnings'], $bouncerResult['errors']);
            }

            $result['warnings'] = array_merge($result['warnings'], $bouncerResult['warnings']);
        }

        // If SMTP is disabled, smtp_valid remains null and smtp_response remains null

        // The mail server itself said that the mailbox does not exist
        if ($result['smtp_valid'] === false && $result['smtp_status_code'] !== 'no_mx_records') {
            $providerFailed = true;
            if ($result['errors'] === []) {
                $result['errors'][] = 'Mailbox rejected by the mail server (' . $result['smtp_status_code'] . ')';
            }
        }

        // 6. Final validation result
        if ($domainValid && !$providerFailed) {
            $result['is_valid'] = true;
        } elseif ($lookupFailed) {
            $result['errors'][] = 'DNS lookup failed, the domain could not be checked';
        } elseif (!$domainValid) {
            $result['errors'][] = 'Domain has no valid MX or A records';
        }

        if ($result['warnings'] !== []) {
            $result['warnings'] = array_values(array_unique($result['warnings']));
        }

        [$status, $reason] = $this->verdict($result, $domainValid, $lookupFailed, $providerFailed);

        return $this->withVerdict($result, $email, $status, $reason);
    }

    /**
     * Status and reason of a fully checked address.
     *
     * deliverable: a mail server confirmed the mailbox. risky: the address may bounce
     * (the domain accepts any address, the mailbox is full, the address is disposable).
     * undeliverable: the domain takes no mail or the mail server rejected the mailbox.
     * unknown: nobody answered the question.
     *
     * @param array<string, mixed> $result
     * @return array{string, string}
     */
    private function verdict(array $result, bool $domainValid, bool $lookupFailed, bool $providerFailed): array
    {
        $bouncer = $result['usebouncer_checks'] ?? null;
        if (is_array($bouncer) && in_array($bouncer['status'], ['deliverable', 'risky', 'undeliverable'], true)) {
            return [$bouncer['status'], (string)$bouncer['reason']];
        }

        if ($lookupFailed) {
            return ['unknown', 'dns_error'];
        }

        if (!$domainValid) {
            return ['undeliverable', 'invalid_domain'];
        }

        if ($providerFailed) {
            return ['undeliverable', 'rejected_email'];
        }

        if ($result['is_disposable']) {
            return ['risky', 'low_quality'];
        }

        if ($result['smtp_valid'] === true) {
            return ['deliverable', 'accepted_email'];
        }

        return match ($result['smtp_status_code']) {
            'catch_all', 'mailbox_full' => ['risky', 'low_deliverability'],
            null => ['unknown', 'not_checked'],
            'connection_failure' => ['unknown', 'unavailable_smtp'],
            default => ['unknown', 'unknown'],
        };
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function withVerdict(array $result, string $email, string $status, string $reason): array
    {
        $result['status'] = $status;
        $result['reason'] = $reason;

        if ($status === 'undeliverable') {
            $suggestion = $this->domainSuggestion->suggestDomainCorrection($email);
            if ($suggestion !== null && strcasecmp($suggestion, $email) !== 0) {
                // Not verified, the caller should validate the suggestion before using it
                $result['did_you_mean'] = $suggestion;
            }
        }

        return $result;
    }

    /**
     * Removes surrounding whitespace and converts an internationalized domain to ASCII
     */
    private function normalizeEmail(string $email): string
    {
        $email = trim($email);
        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return $email;
        }

        $domain = substr($email, $atPos + 1);
        if ($domain === '' || preg_match('/[^\x20-\x7e]/', $domain) !== 1 || !function_exists('idn_to_ascii')) {
            return $email;
        }

        $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false ? $email : substr($email, 0, $atPos + 1) . $ascii;
    }

    /**
     * Advanced format validation
     */
    private function isValidFormat(string $email): bool
    {
        // Basic validation
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        // Additional checks
        if ($this->config['use_advanced_validation']) {
            return $this->performAdvancedFormatValidation($email);
        }

        return true;
    }

    /**
     * Advanced format validation
     */
    private function performAdvancedFormatValidation(string $email): bool
    {
        // Check length
        if (strlen($email) > 254) {
            return false;
        }

        // Check that it has @ symbol
        if (substr_count($email, '@') !== 1) {
            return false;
        }

        // Split into local and domain parts
        [$local, $domain] = explode('@', $email);

        // Check local part
        if (strlen($local) > 64) {
            return false;
        }

        if ($local === '' || $local === '0') {
            return false;
        }

        // Check domain part
        if (strlen($domain) > 253) {
            return false;
        }

        if ($domain === '' || $domain === '0') {
            return false;
        }

        // Check that domain has TLD
        if (!preg_match('/\.([a-zA-Z]{2,}|xn--[a-zA-Z0-9-]{2,})$/', $domain)) {
            return false;
        }

        // Check for forbidden characters
        if (preg_match('/[<>]/', $email)) {
            return false;
        }

        // Check for consecutive dots
        return !str_contains($email, '..');
    }

    /**
     * Performs advanced checks
     */
    /** @return array<string, mixed> */
    private function performAdvancedValidation(string $email): array
    {
        $advancedResult = [
            'format_validation' => false,
            'length_validation' => false,
            'domain_validation' => false,
            'local_validation' => false,
            'warnings' => [],
            'errors' => []
        ];

        try {
            // Format validation
            $advancedResult['format_validation'] = $this->performAdvancedFormatValidation($email);

            // Length validation
            $advancedResult['length_validation'] = strlen($email) <= 254;

            // Domain validation
            $atPos = strrchr($email, "@");
            $domain = $atPos ? substr($atPos, 1) : '';
            $advancedResult['domain_validation'] = $this->validateDomainFormat($domain);

            // Local part validation
            $atPos = strpos($email, "@");
            $local = $atPos !== false ? substr($email, 0, $atPos) : '';
            $advancedResult['local_validation'] = $this->validateLocalFormat($local);

        } catch (\Exception $exception) {
            $advancedResult['errors'][] = 'Advanced validation error: ' . $exception->getMessage();
        }

        return $advancedResult;
    }

    /**
     * Validates domain format
     */
    private function validateDomainFormat(string $domain): bool
    {
        // Basic checks
        if ($domain === '' || $domain === '0' || strlen($domain) > 253) {
            return false;
        }

        // Check that it has TLD
        if (!preg_match('/\.([a-zA-Z]{2,}|xn--[a-zA-Z0-9-]{2,})$/', $domain)) {
            return false;
        }

        // Check for forbidden characters
        return !preg_match('/[<>]/', $domain);
    }

    /**
     * Validates local part format
     */
    private function validateLocalFormat(string $local): bool
    {
        // Basic checks
        if ($local === '' || $local === '0' || strlen($local) > 64) {
            return false;
        }

        // Check for forbidden characters
        return !preg_match('/[<>]/', $local);
    }

    /**
     * @return array<string, mixed>
     */
    private function createBaseResult(string $email): array
    {
        return [
            'email' => $email,
            'is_valid' => false,
            'domain_valid' => false,
            'is_disposable' => false,
            'role_account' => false,
            'free_provider' => false,
            // deliverable, risky, undeliverable or unknown, with the reason for it
            'status' => 'unknown',
            'reason' => 'not_checked',
            'did_you_mean' => null,
            'retry_after' => null,
            'pattern_valid' => true,
            'pattern_status' => 'passed',
            'matched_pattern' => null,
            'smtp_valid' => null,  // null until a mail server confirms or rejects the mailbox
            'errors' => [],
            'warnings' => [],
            'dns_checks' => [],
            'advanced_checks' => [],
            'smtp_response' => null,
            'smtp_status_code' => null,
            'timestamp' => date('Y-m-d H:i:s'),
            'validator_type' => 'standalone',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createAsyncErrorResult(string $email, string $message): array
    {
        $result = $this->createBaseResult($email);
        $result['errors'][] = $message;
        $result['dns_checks'] = [
            'domain' => null,
            'has_mx' => false,
            'has_a' => false,
            'has_spf' => false,
            'has_dmarc' => false,
            'mx_records' => [],
            'a_records' => [],
            'response_time' => 0,
            'warnings' => [],
            'errors' => [$message],
        ];
        $result['advanced_checks'] = [
            'format_validation' => false,
            'length_validation' => false,
            'domain_validation' => false,
            'local_validation' => false,
            'warnings' => [],
            'errors' => [$message],
        ];

        return $result;
    }

    /**
     * Validates a list of email addresses
     * @return list
     */
    /**
     * @param array<int, string> $emails
     * @return array<int, array<string, mixed>>
     */
    public function validateBatch(array $emails): array
    {
        if ($emails === []) {
            return [];
        }

        $results = [];

        // Use synchronous validation to avoid async issues
        foreach ($emails as $index => $email) {
            try {
                $results[$index] = $this->validate($email);
            } catch (Throwable $throwable) {
                // Record failures as structured results so batch processing can continue gracefully.
                $results[$index] = $this->createAsyncErrorResult(
                    $email,
                    'Validation error: ' . $throwable->getMessage()
                );
            }
        }

        return array_values($results);
    }

    /**
     * Statistics for results
     */
    /**
     * @param array<int, array<string, mixed>> $results
     * @return array<string, mixed>
     */
    public function getStats(array $results): array
    {
        $stats = [
            'total' => count($results),
            'valid' => 0,
            'domain_valid' => 0,
            'invalid' => 0,
            'dns_errors' => 0,
            'smtp_errors' => 0,
            'format_errors' => 0,
            'advanced_errors' => 0,
        ];

        foreach ($results as $result) {
            if (!empty($result['domain_valid'])) {
                $stats['domain_valid']++;
            }

            if (!empty($result['is_valid'])) {
                $stats['valid']++;
                continue;
            }

            $stats['invalid']++;

            $errors = $result['errors'] ?? [];
            if (in_array('Invalid email format', $errors, true)) {
                $stats['format_errors']++;
                continue;
            }

            $smtpChecks = $result['smtp_checks'] ?? [];
            if ($smtpChecks !== [] && (!empty($smtpChecks['smtp_skipped']) || empty($smtpChecks['smtp_valid']))) {
                $stats['smtp_errors']++;
                continue;
            }

            $advancedErrors = $result['advanced_checks']['errors'] ?? [];
            if ($advancedErrors !== []) {
                $stats['advanced_errors']++;
                continue;
            }

            if (empty($result['domain_valid'])) {
                $stats['dns_errors']++;
            }
        }

        $stats['valid_percentage'] = $stats['total'] > 0
            ? round(($stats['valid'] / $stats['total']) * 100, 2)
            : 0;

        $stats['domain_valid_percentage'] = $stats['total'] > 0
            ? round(($stats['domain_valid'] / $stats['total']) * 100, 2)
            : 0;

        return $stats;
    }

    /**
     * Normalizes domain for validation, handling IDN domains
     */
    private function normalizeDomainForValidation(string $domain): string
    {
        $domain = strtolower(trim($domain));

        // Convert IDN domains to ASCII for DNS validation
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                return $ascii;
            }
        }

        return $domain;
    }

    /**
     * Gets a configuration value
     *
     * @param string $key Configuration key
     * @param mixed $default Default value
     */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    /**
     * Gets all configuration
     *
     * @return array<string, mixed>
     */
    public function getAllConfig(): array
    {
        return $this->config;
    }

    /**
     * Gets PatternValidator instance
     */
    public function getPatternValidator(): PatternValidator
    {
        return $this->patternValidator;
    }

    /**
     * Gets DnsCheckerApiValidator instance
     */
    public function getDnsCheckerApiValidator(): DnsCheckerApiValidator
    {
        return $this->dnsCheckerApiValidator;
    }

    /**
     * Gets ProofyApiValidator instance
     */
    public function getProofyApiValidator(): ProofyApiValidator
    {
        return $this->proofyApiValidator;
    }

    /**
     * Gets HunterApiValidator instance
     */
    public function getHunterApiValidator(): HunterApiValidator
    {
        return $this->hunterApiValidator;
    }

    /**
     * Gets UseBouncerApiValidator instance
     */
    public function getUseBouncerApiValidator(): UseBouncerApiValidator
    {
        return $this->useBouncerApiValidator;
    }

    /**
     * Validates multiple emails with pattern filtering
     *
     * @param array<string> $emails Emails to validate
     * @return array<string, mixed> Validation results
     */
    public function validateBulk(array $emails): array
    {
        $results = [];
        $stats = [
            'total' => count($emails),
            'valid' => 0,
            'invalid' => 0,
            'pattern_rejected' => 0,
        ];

        foreach ($emails as $email) {
            $result = $this->validate($email);
            $results[$email] = $result;

            if ($result['is_valid']) {
                $stats['valid']++;
            } else {
                $stats['invalid']++;
                if (isset($result['pattern_status']) && $result['pattern_status'] === 'rejected') {
                    $stats['pattern_rejected']++;
                }
            }
        }

        return [
            'results' => $results,
            'stats' => $stats,
        ];
    }
}
