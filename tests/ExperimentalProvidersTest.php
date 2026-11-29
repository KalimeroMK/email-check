<?php

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\DnsCheckerApiValidator;
use KalimeroMK\EmailCheck\Validators\HunterApiValidator;
use KalimeroMK\EmailCheck\Validators\ProofyApiValidator;
use PHPUnit\Framework\TestCase;

class ExperimentalProvidersTest extends TestCase
{
    public function testProofyParseApiResponseValid(): void
    {
        $proofy = new ProofyApiValidator();
        $payload = [
            'status' => 'valid',
            'syntax' => ['username' => 'vrbaskasvita23', 'domain' => 'gmail.com', 'valid' => true],
            'free' => true,
            'roleAccount' => false,
            'disposable' => false,
            'possibleSpamTrap' => false,
            'mx' => [
                'records' => ['gmail-smtp-in.l.google.com.'],
                'acceptsMail' => true,
            ],
            'deliverability' => [
                'canConnect' => true,
                'fullInbox' => false,
                'catchAll' => false,
                'deliverable' => true,
                'disabled' => false,
            ],
        ];

        $result = $proofy->parseApiResponse('vrbaskasvita23@gmail.com', $payload, 200);

        $this->assertTrue($result['is_valid']);
        $this->assertTrue($result['smtp_valid']);
        $this->assertSame('success', $result['smtp_status_code']);
        $this->assertFalse($result['confirmed_dead_mailbox']);
        $this->assertTrue($result['free_provider']);
        $this->assertEmpty($result['errors']);
    }

    public function testProofyParseApiResponseDeadMailbox(): void
    {
        $proofy = new ProofyApiValidator();
        $payload = [
            'status' => 'invalid',
            'syntax' => ['username' => 'kolovit', 'domain' => 'gmail.com', 'valid' => true],
            'free' => true,
            'roleAccount' => false,
            'disposable' => false,
            'possibleSpamTrap' => false,
            'mx' => [
                'records' => ['gmail-smtp-in.l.google.com.'],
                'acceptsMail' => true,
            ],
            'deliverability' => [
                'canConnect' => true,
                'fullInbox' => false,
                'catchAll' => false,
                'deliverable' => false,
                'disabled' => false,
            ],
        ];

        $result = $proofy->parseApiResponse('kolovit@gmail.com', $payload, 200);

        $this->assertFalse($result['is_valid']);
        $this->assertFalse($result['smtp_valid']);
        $this->assertTrue($result['confirmed_dead_mailbox']);
        $this->assertSame('mailbox_not_found', $result['smtp_status_code']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testProofyCapPrngAndSolvePow(): void
    {
        $proofy = new ProofyApiValidator();
        $salt = $proofy->capPrng('test-token-1', 32);
        $target = $proofy->capPrng('test-token-1d', 2); // 2 hex chars (8 bits) for fast unit test

        $this->assertSame(32, strlen($salt));
        $this->assertSame(2, strlen($target));

        $nonce = $proofy->solvePoW($salt, $target);
        $this->assertTrue(str_starts_with(hash('sha256', $salt . $nonce), $target));
    }

    public function testHunterParseVerifierApiResponseValidAndInvalid(): void
    {
        $hunter = new HunterApiValidator();

        $validPayload = [
            'data' => [
                'status' => 'valid',
                'score' => 99,
                'email' => 'vrbaskasvita23@gmail.com',
                'webmail' => true,
                'disposable' => false,
                'mx_records' => true,
                'smtp_server' => true,
                'smtp_check' => true,
                'accept_all' => false,
                'block' => false,
            ],
        ];

        $validRes = $hunter->parseVerifierApiResponse('vrbaskasvita23@gmail.com', $validPayload, 200);
        $this->assertTrue($validRes['is_valid']);
        $this->assertTrue($validRes['smtp_valid']);
        $this->assertSame('success', $validRes['smtp_status_code']);
        $this->assertSame(99, $validRes['score']);

        $invalidPayload = [
            'data' => [
                'status' => 'invalid',
                'score' => 0,
                'email' => 'kolovit@gmail.com',
                'webmail' => true,
                'disposable' => false,
                'mx_records' => true,
                'smtp_server' => true,
                'smtp_check' => false,
                'accept_all' => false,
                'block' => false,
            ],
        ];

        $invalidRes = $hunter->parseVerifierApiResponse('kolovit@gmail.com', $invalidPayload, 200);
        $this->assertFalse($invalidRes['is_valid']);
        $this->assertFalse($invalidRes['smtp_valid']);
        $this->assertTrue($invalidRes['confirmed_dead_mailbox']);
        $this->assertSame('mailbox_not_found', $invalidRes['smtp_status_code']);
    }

    public function testExperimentalFlagEnablesConfiguredProviders(): void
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

        $mockDc = $this->createMock(DnsCheckerApiValidator::class);
        $mockDc->expects($this->once())->method('validate')->willReturn([
            'email' => 'vrbaskasvita23@gmail.com',
            'is_valid' => true,
            'smtp_valid' => true,
            'smtp_status_code' => 'success',
            'smtp_response' => '250 OK',
            'confirmed_dead_mailbox' => false,
            'errors' => [],
            'warnings' => [],
        ]);

        $mockProofy = $this->createMock(ProofyApiValidator::class);
        $mockProofy->expects($this->once())->method('validate')->willReturn([
            'email' => 'vrbaskasvita23@gmail.com',
            'is_valid' => true,
            'smtp_valid' => true,
            'smtp_status_code' => 'success',
            'confirmed_dead_mailbox' => false,
            'errors' => [],
            'warnings' => [],
        ]);

        $mockHunter = $this->createMock(HunterApiValidator::class);
        $mockHunter->expects($this->once())->method('validate')->willReturn([
            'email' => 'vrbaskasvita23@gmail.com',
            'is_valid' => true,
            'smtp_valid' => null,
            'smtp_status_code' => 'velen_domain_ok',
            'is_disposable' => false,
            'confirmed_dead_mailbox' => false,
            'errors' => [],
            'warnings' => [],
        ]);

        $validator = new EmailValidator([
            'experimental' => true,
            'experimental_providers' => ['dnschecker', 'proofy', 'hunter'],
        ], $mockDns, $mockDc, $mockProofy, $mockHunter);

        $result = $validator->validate('vrbaskasvita23@gmail.com');

        $this->assertTrue($result['is_valid']);
        $this->assertTrue($result['smtp_valid']);
        $this->assertArrayHasKey('dnschecker_checks', $result);
        $this->assertArrayHasKey('proofy_checks', $result);
        $this->assertArrayHasKey('hunter_checks', $result);
    }
}
