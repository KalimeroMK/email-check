<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\UseBouncerApiValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UseBouncerApiValidatorTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $dir = '';

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->dir !== '') {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('verdicts')]
    public function testStatusMapping(array $overrides, ?bool $isValid, ?bool $smtpValid, string $code): void
    {
        $result = (new UseBouncerApiValidator())->parseApiResponse(
            'user@example.com',
            array_replace_recursive(self::payload(), $overrides)
        );

        $this->assertSame($isValid, $result['is_valid']);
        $this->assertSame($smtpValid, $result['smtp_valid']);
        $this->assertSame($code, $result['smtp_status_code']);
    }

    /**
     * @return array<string, array{array<string, mixed>, ?bool, ?bool, string}>
     */
    public static function verdicts(): array
    {
        return [
            'deliverable' => [[], true, true, 'success'],
            'deliverable catch-all' => [['domain' => ['acceptAll' => 'yes']], true, true, 'catch_all'],
            'rejected' => [['status' => 'undeliverable', 'reason' => 'rejected_email'], false, false, 'mailbox_not_found'],
            'bad domain' => [['status' => 'undeliverable', 'reason' => 'invalid_domain'], false, false, 'no_mx_records'],
            'risky catch-all' => [
                ['status' => 'risky', 'reason' => 'low_deliverability', 'domain' => ['acceptAll' => 'yes']],
                true, null, 'catch_all',
            ],
            'risky full' => [
                ['status' => 'risky', 'reason' => 'low_deliverability', 'account' => ['fullMailbox' => 'yes']],
                true, null, 'mailbox_full',
            ],
            'unknown' => [['status' => 'unknown', 'reason' => 'unavailable_smtp'], null, null, 'probe_inconclusive'],
        ];
    }

    public function testMissingApiKeyGivesNoVerdict(): void
    {
        $result = (new UseBouncerApiValidator())->validate('user@example.com');

        $this->assertNull($result['is_valid']);
        $this->assertSame('not_configured', $result['smtp_status_code']);
    }

    public function testBatchSendsKeyAndKeepsOrder(): void
    {
        $validator = $this->validatorAnswering(200, self::payload());
        $results = $validator->validateBatch(['first+tag@example.com', 'not-an-email', 'third@example.com']);

        $this->assertSame(['first+tag@example.com', 'not-an-email', 'third@example.com'], array_column($results, 'email'));
        $this->assertSame([true, false, true], array_column($results, 'is_valid'));

        $requests = $this->requests();
        sort($requests);
        $this->assertSame(['secret first+tag@example.com 10', 'secret third@example.com 10'], $requests);
    }

    public function testRunningOutOfCreditsStopsTheBatch(): void
    {
        $validator = $this->validatorAnswering(402, ['status' => '402', 'message' => '0 credits left']);
        $results = $validator->validateBatch(array_map(static fn (int $i): string => "u{$i}@example.com", range(1, 6)));

        $this->assertSame(array_fill(0, 6, null), array_column($results, 'is_valid'));
        $this->assertSame(array_fill(0, 6, 'provider_blocked'), array_column($results, 'smtp_status_code'));
        $this->assertStringContainsString('0 credits left', $results[0]['errors'][0]);
        $this->assertCount(2, $this->requests());
        $this->assertTrue($validator->isPaused());
    }

    public function testEmailValidatorUsesTheVerdict(): void
    {
        $rejected = array_replace(self::payload(), ['status' => 'undeliverable', 'reason' => 'rejected_email']);
        $result = $this->emailValidator($this->validatorAnswering(200, $rejected))->validate('office@gmail.com');

        $this->assertFalse($result['is_valid']);
        $this->assertFalse($result['smtp_valid']);
        $this->assertSame('mailbox_not_found', $result['smtp_status_code']);
        $this->assertTrue($result['usebouncer_checks']['confirmed_dead_mailbox']);
    }

    public function testEmailValidatorKeepsAnEmailValidWithoutAVerdict(): void
    {
        $result = $this->emailValidator($this->validatorAnswering(429, []))->validate('office@gmail.com');

        $this->assertTrue($result['is_valid']);
        $this->assertNull($result['smtp_valid']);
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('HTTP 429', implode(' ', $result['warnings']));
    }

    private function emailValidator(UseBouncerApiValidator $useBouncer): EmailValidator
    {
        $dns = $this->createMock(DnsCheckerInterface::class);
        $dns->method('validateDomain')->willReturn([
            'domain' => 'gmail.com', 'has_mx' => true, 'has_a' => true,
            'has_spf' => true, 'has_dmarc' => true, 'response_time' => 1.0,
        ]);

        return new EmailValidator(['check_usebouncer' => true], $dns, useBouncerApiValidator: $useBouncer);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return [
            'email' => 'user@example.com',
            'status' => 'deliverable',
            'reason' => 'accepted_email',
            'domain' => ['name' => 'example.com', 'acceptAll' => 'no', 'disposable' => 'no', 'free' => 'no'],
            'account' => ['role' => 'no', 'disabled' => 'no', 'fullMailbox' => 'no'],
            'dns' => ['type' => 'MX', 'record' => 'mx.example.com.'],
            'provider' => 'other',
            'score' => 100,
        ];
    }

    /**
     * Starts a local HTTP server that gives every request the same answer.
     *
     * @param array<string, mixed> $body
     */
    private function validatorAnswering(int $code, array $body): UseBouncerApiValidator
    {
        $this->dir = sys_get_temp_dir() . '/email_check_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/body.json', json_encode($body));
        file_put_contents($this->dir . '/router.php', '<?php http_response_code(' . $code . ');' . <<<'PHP'

file_put_contents(
    __DIR__ . '/requests.log',
    $_SERVER['HTTP_X_API_KEY'] . ' ' . $_GET['email'] . ' ' . $_GET['timeout'] . "\n",
    FILE_APPEND
);
readfile(__DIR__ . '/body.json');
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $log = ['file', $this->dir . '/server.log', 'a'];
        $server = proc_open([PHP_BINARY, '-S', $address, $this->dir . '/router.php'], [1 => $log, 2 => $log], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;

        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return new UseBouncerApiValidator([
                    'api_key' => 'secret',
                    'verify_url' => 'http://' . $address . '/verify',
                    'concurrency' => 2,
                ]);
            }
            usleep(50000);
        }
        $this->fail('Local HTTP server did not start');
    }

    /**
     * @return array<int, string>
     */
    private function requests(): array
    {
        return file($this->dir . '/requests.log', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
