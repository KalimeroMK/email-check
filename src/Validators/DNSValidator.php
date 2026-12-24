<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Validators;

use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;

class DNSValidator implements DnsCheckerInterface
{
    /** @var array<string, bool> */
    private array $cache = [];

    /** @var array<string, list<string>> */
    private array $mxCache = [];

    /** @var array<string, list<string>> */
    private array $aCache = [];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = [])
    {
    }

    /**
     * Validates domain with DNS checks
     */
    /** @return array<string, mixed> */
    public function validateDomain(string $domain): array
    {
        $result = [
            'domain' => $domain,
            'has_mx' => false,
            'has_null_mx' => false,
            'has_a' => false,
            'has_spf' => false,
            'has_dmarc' => false,
            'lookup_failed' => false,
            'mx_records' => [],
            'a_records' => [],
            'response_time' => 0,
            'warnings' => [],
            'errors' => []
        ];

        $startTime = microtime(true);

        try {
            // Check for MX records
            if ($this->config['check_mx']) {
                $result['has_null_mx'] = $this->hasNullMx($domain);

                if ($result['has_null_mx']) {
                    $result['errors'][] = 'Domain publishes a null MX and accepts no mail (RFC 7505)';
                } else {
                    $result['has_mx'] = $this->checkMXRecords($domain);
                    $result['mx_records'] = array_values(array_filter($this->mxHosts($domain) ?? []));
                }
            }

            // Check for A records (backup). RFC 7505 forbids this fallback for a null MX.
            if ($this->config['check_a'] && !$result['has_mx'] && !$result['has_null_mx']) {
                $result['has_a'] = $this->checkARecords($domain);
                $result['a_records'] = $this->aRecords($domain) ?? [];
            }

            if (!$result['has_mx'] && !$result['has_a'] && !$result['has_null_mx'] && $this->lookupFailed($domain)) {
                $result['lookup_failed'] = true;
                $result['errors'][] = 'DNS lookup failed, the domain could not be checked';
            }

            if (($this->config['check_spf'] ?? false)) {
                $spfResult = $this->checkSPFRecord($domain);
                $result['has_spf'] = $spfResult;

                if (!$spfResult) {
                    $result['warnings'][] = 'No SPF record found for domain';
                }
            }

            if (($this->config['check_dmarc'] ?? false)) {
                $dmarcResult = $this->checkDMARCRecord($domain);
                $result['has_dmarc'] = $dmarcResult;

                if (!$dmarcResult) {
                    $result['warnings'][] = 'No DMARC record found for domain';
                }
            }

        } catch (\Exception $exception) {
            $result['errors'][] = 'DNS Error: ' . $exception->getMessage();
        }

        $result['response_time'] = round((microtime(true) - $startTime) * 1000, 2);

        return $result;
    }

    /**
     * A null MX (RFC 7505) is a single MX record with an empty host, which declares
     * that the domain accepts no mail at all.
     */
    public function hasNullMx(string $domain): bool
    {
        $hosts = $this->mxHosts($domain);

        return $hosts !== null && $hosts !== [] && array_filter($hosts, static fn (string $host): bool => $host !== '') === [];
    }

    /**
     * Checks MX records for domain
     */
    public function checkMXRecords(string $domain): bool
    {
        $hosts = $this->mxHosts($domain);

        return $hosts !== null && array_filter($hosts, static fn (string $host): bool => $host !== '') !== [];
    }

    /**
     * Checks A records for domain
     */
    public function checkARecords(string $domain): bool
    {
        $addresses = $this->aRecords($domain);

        return $addresses !== null && $addresses !== [];
    }

    /**
     * True when the resolver gave no answer for the domain (timeout, SERVFAIL).
     * That says nothing about whether the domain can receive mail.
     */
    public function lookupFailed(string $domain): bool
    {
        $hosts = $this->mxHosts($domain);
        if ($hosts === null) {
            return true;
        }

        return $hosts === [] && $this->aRecords($domain) === null;
    }

    /**
     * MX hosts in priority order, with '' for a null MX. Null when the lookup failed.
     *
     * @return list<string>|null
     */
    private function mxHosts(string $domain): ?array
    {
        if (array_key_exists($domain, $this->mxCache)) {
            return $this->mxCache[$domain];
        }

        $records = $this->queryRecords($domain, DNS_MX);
        if ($records === null) {
            // A failed lookup is not cached, the next call may get an answer
            return null;
        }

        usort($records, static fn (array $a, array $b): int => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));

        $hosts = [];
        foreach ($records as $record) {
            if (($record['type'] ?? 'MX') === 'MX') {
                $hosts[] = strtolower(trim((string) ($record['target'] ?? ''), " \t."));
            }
        }

        return $this->mxCache[$domain] = $hosts;
    }

    /**
     * IPv4 addresses of the domain. Null when the lookup failed.
     *
     * @return list<string>|null
     */
    private function aRecords(string $domain): ?array
    {
        if (array_key_exists($domain, $this->aCache)) {
            return $this->aCache[$domain];
        }

        $records = $this->queryRecords($domain, DNS_A);
        if ($records === null) {
            return null;
        }

        $addresses = [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $addresses[] = (string) $record['ip'];
            }
        }

        return $this->aCache[$domain] = $addresses;
    }

    /**
     * Asks the resolver. An empty list means the name has no such records,
     * null means the resolver did not answer.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function queryRecords(string $host, int $type): ?array
    {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return [];
        }

        try {
            $records = @dns_get_record($host, $type);
        } catch (\Throwable) {
            return null;
        }

        return $records === false ? null : array_values($records);
    }

    /**
     * Checks SPF records (optional)
     */
    public function checkSPFRecord(string $domain): bool
    {
        $cacheKey = 'spf_' . $domain;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $hasSpf = false;

        try {
            $txtRecords = dns_get_record($domain, DNS_TXT);
            if ($txtRecords === false) {
                $txtRecords = [];
            }

            foreach ($txtRecords as $record) {
                if (str_starts_with((string) $record['txt'], 'v=spf1')) {
                    $hasSpf = true;
                    break;
                }
            }
        } catch (\Exception) {
            // Ignore errors for now
        }

        $this->cache[$cacheKey] = $hasSpf;
        return $hasSpf;
    }

    /**
     * Checks DMARC records (optional)
     */
    public function checkDMARCRecord(string $domain): bool
    {
        $cacheKey = 'dmarc_' . $domain;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $hasDmarc = false;

        try {
            $dmarcDomain = '_dmarc.' . $domain;
            $txtRecords = dns_get_record($dmarcDomain, DNS_TXT);
            if ($txtRecords === false) {
                $txtRecords = [];
            }

            foreach ($txtRecords as $record) {
                if (str_starts_with((string) $record['txt'], 'v=DMARC1')) {
                    $hasDmarc = true;
                    break;
                }
            }
        } catch (\Exception) {
            // Ignore errors for now
        }

        $this->cache[$cacheKey] = $hasDmarc;
        return $hasDmarc;
    }

    /**
     * Clears the cache
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->mxCache = [];
        $this->aCache = [];
    }

    /**
     * Returns cache for statistics
     */
    /** @return array<string, mixed> */
    public function getCacheStats(): array
    {
        return [
            'cached_domains' => count($this->cache) + count($this->mxCache) + count($this->aCache),
            'cache_keys' => array_merge(
                array_keys($this->cache),
                array_map(static fn (string $domain): string => 'mx_' . $domain, array_keys($this->mxCache)),
                array_map(static fn (string $domain): string => 'a_' . $domain, array_keys($this->aCache)),
            )
        ];
    }
}
