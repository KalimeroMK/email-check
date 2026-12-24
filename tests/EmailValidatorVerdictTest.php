<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\SMTPValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The status and reason EmailValidator reports for each outcome of the checks.
 */
final class EmailValidatorVerdictTest extends TestCase
{
    /** @var list<string> */
    private array $probed = [];

    #[DataProvider('smtpOutcomes')]
    public function testStatusFollowsTheSmtpProbe(?bool $smtpValid, string $code, string $status, string $reason, bool $isValid): void
    {
        $result = $this->validator(['check_smtp' => true], smtp: [$smtpValid, $code])->validate('user@example.org');

        $this->assertSame($status, $result['status']);
        $this->assertSame($reason, $result['reason']);
        $this->assertSame($isValid, $result['is_valid']);
        $this->assertSame($code, $result['smtp_status_code']);
    }

    /**
     * @return array<string, array{?bool, string, string, string, bool}>
     */
    public static function smtpOutcomes(): array
    {
        return [
            'confirmed mailbox' => [true, 'success', 'deliverable', 'accepted_email', true],
            'domain accepts any address' => [null, 'catch_all', 'risky', 'low_deliverability', true],
            'full mailbox' => [null, 'mailbox_full', 'risky', 'low_deliverability', true],
            'no such mailbox' => [false, 'mailbox_not_found', 'undeliverable', 'rejected_email', false],
            'disabled mailbox' => [false, 'mailbox_disabled', 'undeliverable', 'rejected_email', false],
            'this machine is blocked' => [null, 'ip_blocked', 'unknown', 'unknown', true],
            'greylisted' => [null, 'greylisted', 'unknown', 'unknown', true],
            'temporary error' => [null, 'server_error', 'unknown', 'unknown', true],
            'server unreachable' => [null, 'connection_failure', 'unknown', 'unavailable_smtp', true],
        ];
    }

    public function testAddressIsNotCheckedWithoutAMailboxCheck(): void
    {
        $result = $this->validator()->validate('user@example.org');

        $this->assertTrue($result['is_valid']);
        $this->assertSame('unknown', $result['status']);
        $this->assertSame('not_checked', $result['reason']);
    }

    public function testGreylistedAddressCarriesRetryAfter(): void
    {
        $result = $this->validator(['check_smtp' => true], smtp: [null, 'greylisted'])->validate('user@example.org');

        $this->assertSame(60, $result['retry_after']);
    }

    public function testDomainWithOnlyAnARecordCanReceiveMail(): void
    {
        $result = $this->validator(dns: ['has_mx' => false, 'has_a' => true])->validate('user@example.org');

        $this->assertTrue($result['domain_valid']);
        $this->assertTrue($result['is_valid']);
        $this->assertContains('Domain has no MX record, mail goes to its A record', $result['warnings']);
    }

    public function testNullMxDomainIsUndeliverableEvenWithAnARecord(): void
    {
        $result = $this->validator(dns: ['has_mx' => false, 'has_a' => true, 'has_null_mx' => true])->validate('user@example.org');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('undeliverable', $result['status']);
        $this->assertSame('invalid_domain', $result['reason']);
    }

    public function testDomainWithoutRecordsIsUndeliverable(): void
    {
        $result = $this->validator(['check_smtp' => true], dns: ['has_mx' => false, 'has_a' => false])->validate('user@example.org');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('undeliverable', $result['status']);
        $this->assertSame('invalid_domain', $result['reason']);
        $this->assertContains('Domain has no valid MX or A records', $result['errors']);
        $this->assertSame([], $this->probed, 'A domain that takes no mail is not probed');
    }

    public function testFailedDnsLookupIsNotReportedAsAMissingDomain(): void
    {
        $result = $this->validator(dns: ['has_mx' => false, 'has_a' => false, 'lookup_failed' => true])->validate('user@example.org');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('unknown', $result['status']);
        $this->assertSame('dns_error', $result['reason']);
        $this->assertSame(['DNS lookup failed, the domain could not be checked'], $result['errors']);
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        $result = $this->validator()->validate("  User@Example.org \n");

        $this->assertTrue($result['is_valid']);
        $this->assertSame([], $result['errors']);
    }

    public function testInternationalizedDomainIsCheckedInAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            $this->markTestSkipped('The intl extension is not installed');
        }

        $dns = $this->createMock(DnsCheckerInterface::class);
        $dns->expects($this->once())->method('validateDomain')->with('xn--mnchen-3ya.de')
            ->willReturn(['has_mx' => true, 'has_a' => false]);

        $result = (new EmailValidator([], $dns))->validate('user@münchen.de');

        $this->assertTrue($result['is_valid']);
        $this->assertSame('user@münchen.de', $result['email']);
    }

    public function testPunycodeTopLevelDomainIsAccepted(): void
    {
        $result = $this->validator()->validate('user@xn--e1afmkfd.xn--p1ai');

        $this->assertTrue($result['is_valid']);
    }

    public function testRoleAccountAndFreeProviderAreReported(): void
    {
        $role = $this->validator()->validate('info@example.org');
        $free = $this->validator()->validate('john.smith@gmail.com');

        $this->assertTrue($role['role_account']);
        $this->assertFalse($role['free_provider']);
        $this->assertFalse($free['role_account']);
        $this->assertTrue($free['free_provider']);
    }

    public function testUndeliverableTypoDomainGetsASuggestion(): void
    {
        $result = $this->validator(dns: ['has_mx' => false, 'has_a' => false])->validate('john@gmial.com');

        $this->assertSame('undeliverable', $result['status']);
        $this->assertSame('john@gmail.com', $result['did_you_mean']);
    }

    public function testDeliverableAddressGetsNoSuggestion(): void
    {
        $result = $this->validator()->validate('john@gmial.com');

        $this->assertNull($result['did_you_mean']);
    }

    public function testInvalidFormatIsUndeliverable(): void
    {
        $result = $this->validator()->validate('not-an-address');

        $this->assertFalse($result['is_valid']);
        $this->assertSame('undeliverable', $result['status']);
        $this->assertSame('invalid_email', $result['reason']);
    }

    public function testDisposableAddressIsRisky(): void
    {
        $strict = $this->validator(['check_disposable' => true])->validate('user@mailinator.com');
        $lenient = $this->validator(['check_disposable' => true, 'disposable_strict' => false])->validate('user@mailinator.com');

        $this->assertFalse($strict['is_valid']);
        $this->assertTrue($lenient['is_valid']);
        foreach ([$strict, $lenient] as $result) {
            $this->assertSame('risky', $result['status']);
            $this->assertSame('low_quality', $result['reason']);
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $dns
     * @param array{?bool, string}|null $smtp
     */
    private function validator(array $config = [], array $dns = ['has_mx' => true, 'has_a' => false], ?array $smtp = null): EmailValidator
    {
        $dnsValidator = $this->createMock(DnsCheckerInterface::class);
        $dnsValidator->method('validateDomain')->willReturn($dns);

        $probed = &$this->probed;
        $smtpValidator = new class ($smtp ?? [null, 'unknown'], $probed) extends SMTPValidator {
            /**
             * @param array{?bool, string} $answer
             * @param list<string> $probed
             */
            public function __construct(private readonly array $answer, private array &$probed)
            {
                parent::__construct();
            }

            public function validate(string $email): array
            {
                $this->probed[] = $email;

                return [
                    'email' => $email,
                    'is_valid' => $this->answer[0],
                    'smtp_valid' => $this->answer[0],
                    'smtp_status_code' => $this->answer[1],
                    'errors' => [],
                    'warnings' => [],
                    'smtp_response' => null,
                    'retry_after' => $this->answer[1] === 'greylisted' ? 60 : null,
                ];
            }
        };

        return new EmailValidator($config, $dnsValidator, smtpValidator: $smtpValidator);
    }
}
