<?php

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\DnsCheckerApiValidator;
use PHPUnit\Framework\TestCase;

class DnsCheckerApiValidatorTest extends TestCase
{
    private DnsCheckerApiValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new DnsCheckerApiValidator([
            'timeout' => 5,
            'concurrency' => 10,
        ]);
    }

    public function testValidateRejectsInvalidFormatLocally(): void
    {
        $result = $this->validator->validate('not-an-email');

        $this->assertFalse($result['is_valid']);
        $this->assertFalse($result['smtp_valid']);
        $this->assertSame('invalid_format', $result['smtp_status_code']);
        $this->assertSame('invalid_syntax', $result['sub_status']);
        $this->assertContains('Invalid email format', $result['errors']);
    }

    public function testParseApiResponseDeliverableMailbox(): void
    {
        $payload = [
            'errors' => [],
            'result' => [
                'email' => 'vrbaskasvita23@gmail.com',
                'status' => 'deliverable',
                'smtp_status' => 'deliverable',
                'sub_status' => null,
                'reason' => null,
                'did_you_mean' => null,
                'deliverability_confidence' => 95,
                'catch_all' => false,
                'mx' => ['gmail-smtp-in.l.google.com.'],
                'checks' => [
                    'mx_found' => true,
                    'connected' => true,
                    'rcpt_accepted' => true,
                ],
                'transcript' => [
                    [
                        'cmd' => 'RCPT TO:<vrbaskasvita23@gmail.com>',
                        'code' => 250,
                        'response' => '250 2.1.5 OK - gsmtp',
                    ],
                ],
                'classification' => [
                    'free_provider' => true,
                    'role_account' => ['flag' => false],
                    'disposable_first_pass' => false,
                    'disposable_second_pass' => false,
                ],
                'dns' => [
                    'domain_age_days' => 11431,
                    'auth' => [
                        'spf' => ['present' => true],
                        'dmarc' => ['present' => true],
                    ],
                ],
                'risk' => [
                    'score' => 0,
                    'label' => 'safe',
                    'factors' => ['free_provider:gmail.com'],
                ],
            ],
        ];

        $result = $this->validator->parseApiResponse('vrbaskasvita23@gmail.com', $payload);

        $this->assertTrue($result['is_valid']);
        $this->assertTrue($result['smtp_valid']);
        $this->assertSame('success', $result['smtp_status_code']);
        $this->assertFalse($result['confirmed_dead_mailbox']);
        $this->assertTrue($result['free_provider']);
        $this->assertTrue($result['has_spf']);
        $this->assertTrue($result['has_dmarc']);
        $this->assertSame(250, $result['smtp_code']);
        $this->assertEmpty($result['errors']);
    }

    public function testParseApiResponseConfirmedDeadMailbox550(): void
    {
        $payload = [
            'errors' => [],
            'result' => [
                'email' => 'kolovit@gmail.com',
                'status' => 'undeliverable',
                'smtp_status' => 'undeliverable',
                'sub_status' => 'mailbox_not_found',
                'reason' => 'rcpt_rejected',
                'mx' => ['gmail-smtp-in.l.google.com.'],
                'checks' => [
                    'mx_found' => true,
                    'connected' => true,
                    'rcpt_accepted' => false,
                ],
                'transcript' => [
                    [
                        'cmd' => 'RCPT TO:<kolovit@gmail.com>',
                        'code' => 550,
                        'response' => "550-5.1.1 The email account that you tried to reach does not exist.",
                    ],
                ],
            ],
        ];

        $result = $this->validator->parseApiResponse('kolovit@gmail.com', $payload);

        $this->assertFalse($result['is_valid']);
        $this->assertFalse($result['smtp_valid']);
        $this->assertTrue($result['confirmed_dead_mailbox']);
        $this->assertFalse($result['probe_blocked_by_policy']);
        $this->assertSame('mailbox_not_found', $result['smtp_status_code']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testParseApiResponseDistinguishesRblPolicyBlockFromDeadMailbox(): void
    {
        $payload = [
            'errors' => [],
            'result' => [
                'email' => 'info@zfa.hr',
                'status' => 'undeliverable',
                'smtp_status' => 'undeliverable',
                'sub_status' => 'mailbox_not_found',
                'reason' => 'rcpt_rejected',
                'mx' => ['mail.zfa.hr.'],
                'checks' => [
                    'mx_found' => true,
                    'connected' => true,
                    'rcpt_accepted' => false,
                ],
                'transcript' => [
                    [
                        'cmd' => 'RCPT TO:<info@zfa.hr>',
                        'code' => 550,
                        'response' => '550-"JunkMail rejected - (dnschecker.org) [68.183.156.173]:56308 is in an RBL: Listed by PBL, see https://check.spamhaus.org"',
                    ],
                ],
            ],
        ];

        $result = $this->validator->parseApiResponse('info@zfa.hr', $payload);

        $this->assertTrue($result['is_valid']);
        $this->assertNull($result['smtp_valid']);
        $this->assertFalse($result['confirmed_dead_mailbox']);
        $this->assertTrue($result['probe_blocked_by_policy']);
        $this->assertEmpty($result['errors']);
        $this->assertNotEmpty($result['warnings']);
    }

    public function testEmailValidatorIntegrationWithDnsCheckerRejectsDeadMailbox(): void
    {
        $mockDns = $this->createMock(DnsCheckerInterface::class);
        $mockDns->method('validateDomain')->willReturn([
            'domain' => 'gmail.com',
            'has_mx' => true,
            'has_a' => true,
            'has_spf' => true,
            'has_dmarc' => true,
            'response_time' => 1.0,
        ]);

        $mockDnsCheckerApi = $this->createMock(DnsCheckerApiValidator::class);
        $mockDnsCheckerApi->expects($this->once())
            ->method('validate')
            ->with('kolovit@gmail.com')
            ->willReturn([
                'email' => 'kolovit@gmail.com',
                'is_valid' => false,
                'smtp_valid' => false,
                'smtp_status_code' => 'mailbox_not_found',
                'smtp_response' => '550 5.1.1 NoSuchUser',
                'confirmed_dead_mailbox' => true,
                'errors' => ['Mailbox rejected by SMTP server: 550 5.1.1 NoSuchUser'],
                'warnings' => [],
            ]);

        $emailValidator = new EmailValidator([
            'check_dnschecker' => true,
        ], $mockDns, $mockDnsCheckerApi);

        $result = $emailValidator->validate('kolovit@gmail.com');

        $this->assertFalse($result['is_valid']);
        $this->assertTrue($result['domain_valid']);
        $this->assertFalse($result['smtp_valid']);
        $this->assertSame('mailbox_not_found', $result['smtp_status_code']);
        $this->assertArrayHasKey('dnschecker_checks', $result);
    }
}
