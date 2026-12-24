<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\Validators\CachedDnsValidator;
use KalimeroMK\EmailCheck\Validators\DNSValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * A resolver that does not answer says nothing about the domain.
 */
final class DnsLookupFailureTest extends TestCase
{
    public function testUnansweredLookupIsReportedAsFailed(): void
    {
        $result = $this->validator([DNS_MX => null, DNS_A => null])->validateDomain('example.org');

        $this->assertTrue($result['lookup_failed']);
        $this->assertFalse($result['has_mx']);
        $this->assertFalse($result['has_a']);
        $this->assertFalse($result['has_null_mx']);
        $this->assertSame(['DNS lookup failed, the domain could not be checked'], $result['errors']);
    }

    public function testDomainWithoutRecordsIsNotAFailedLookup(): void
    {
        $result = $this->validator([DNS_MX => [], DNS_A => []])->validateDomain('example.org');

        $this->assertFalse($result['lookup_failed']);
        $this->assertFalse($result['has_mx']);
        $this->assertFalse($result['has_a']);
    }

    public function testDomainWithOnlyAnARecord(): void
    {
        $result = $this->validator([DNS_MX => [], DNS_A => [['type' => 'A', 'ip' => '192.0.2.10']]])->validateDomain('example.org');

        $this->assertFalse($result['has_mx']);
        $this->assertTrue($result['has_a']);
        $this->assertSame(['192.0.2.10'], $result['a_records']);
        $this->assertFalse($result['lookup_failed']);
    }

    public function testMxRecordsAreListedInPriorityOrder(): void
    {
        $result = $this->validator([DNS_MX => [
            ['type' => 'MX', 'pri' => 20, 'target' => 'backup.example.org'],
            ['type' => 'MX', 'pri' => 10, 'target' => 'MX.Example.org.'],
        ]])->validateDomain('example.org');

        $this->assertTrue($result['has_mx']);
        $this->assertSame(['mx.example.org', 'backup.example.org'], $result['mx_records']);
    }

    public function testNullMxIsNotAnMxRecord(): void
    {
        $result = $this->validator([
            DNS_MX => [['type' => 'MX', 'pri' => 0, 'target' => '']],
            DNS_A => [['type' => 'A', 'ip' => '192.0.2.10']],
        ])->validateDomain('example.org');

        $this->assertTrue($result['has_null_mx']);
        $this->assertFalse($result['has_mx']);
        $this->assertFalse($result['has_a']);
    }

    public function testFailedLookupIsAskedAgain(): void
    {
        $validator = $this->validator([DNS_MX => null, DNS_A => null]);

        $validator->validateDomain('example.org');
        $validator->answers = [DNS_MX => [['type' => 'MX', 'pri' => 10, 'target' => 'mx.example.org']]];

        $this->assertTrue($validator->validateDomain('example.org')['has_mx']);
    }

    public function testCacheDoesNotKeepAFailedLookup(): void
    {
        $dns = $this->validator([DNS_MX => null, DNS_A => null]);
        $cached = new CachedDnsValidator([], $dns, new Psr16Cache(new ArrayAdapter()), 3600, 'array');

        $this->assertTrue($cached->validateDomain('example.org')['lookup_failed']);

        $dns->answers = [DNS_MX => [['type' => 'MX', 'pri' => 10, 'target' => 'mx.example.org']]];
        $second = $cached->validateDomain('example.org');

        $this->assertFalse($second['from_cache']);
        $this->assertTrue($second['has_mx']);
        $this->assertTrue($cached->validateDomain('example.org')['from_cache']);
    }

    /**
     * @param array<int, list<array<string, mixed>>|null> $answers
     */
    private function validator(array $answers): DNSValidator
    {
        return new class ($answers) extends DNSValidator {
            /**
             * @param array<int, list<array<string, mixed>>|null> $answers
             */
            public function __construct(public array $answers)
            {
                parent::__construct(['check_mx' => true, 'check_a' => true]);
            }

            protected function queryRecords(string $host, int $type): ?array
            {
                return $this->answers[$type] ?? null;
            }
        };
    }
}
