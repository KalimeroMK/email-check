<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\DnsCheckerApiValidator;
use KalimeroMK\EmailCheck\Validators\HunterApiValidator;
use KalimeroMK\EmailCheck\Validators\ProofyApiValidator;
use PHPUnit\Framework\TestCase;

/**
 * Runs DnsCheckerApiValidator against a local HTTP server that refuses requests.
 */
class ProviderNoVerdictTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $dir = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/email_check_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(__DIR__ . '/requests.log', $path . "\n", FILE_APPEND);
[$failPath, $code] = explode(' ', file_get_contents(__DIR__ . '/fail'));
if ($path === $failPath) {
    http_response_code((int) $code);
    header('Retry-After: 7200');
    return;
}
header('Content-Type: application/json');
echo match ($path) {
    '/csrf' => '{"csrf":"c"}',
    '/jwt' => '{"result":{"token":"t","ttl":180}}',
    default => '{"result":{"status":"deliverable","smtp_status":"deliverable","checks":{"mx_found":true,"rcpt_accepted":true}}}',
};
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $log = ['file', $this->dir . '/server.log', 'a'];
        $server = proc_open([PHP_BINARY, '-S', $address, $this->dir . '/router.php'], [1 => $log, 2 => $log], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;
        $this->baseUrl = 'http://' . $address;

        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(50000);
        }
        $this->fail('Local HTTP server did not start');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testRefusedSessionStopsTheBatchAndGivesNoVerdict(): void
    {
        $validator = $this->validatorFailingOn('/jwt', 403);
        $results = $validator->validateBatch($this->emails(10));

        $this->assertCount(10, $results);
        foreach ($results as $result) {
            $this->assertNull($result['is_valid']);
            $this->assertNull($result['smtp_valid']);
            $this->assertSame('provider_blocked', $result['smtp_status_code']);
        }
        $this->assertSame(['/csrf', '/jwt'], $this->requests());
    }

    public function testRefusedVerifyIsNotRetried(): void
    {
        $validator = $this->validatorFailingOn('/verify', 429);
        $results = $validator->validateBatch($this->emails(10));

        $this->assertCount(10, $results);
        // Only the three requests already in flight reach the server
        $this->assertCount(3, array_keys($this->requests(), '/verify', true));

        $validator->validate('one-more@example.com');
        $this->assertCount(5, $this->requests());
    }

    public function testCooldownHonoursRetryAfter(): void
    {
        $validator = $this->validatorFailingOn('/verify', 429);
        $result = $validator->validate('user@example.com');

        $this->assertTrue($validator->isBlocked());
        $blockedUntil = (new \ReflectionProperty($validator, 'blockedUntil'))->getValue($validator);
        $this->assertEqualsWithDelta(time() + 7200, $blockedUntil, 5);
        $this->assertStringContainsString('HTTP 429', $result['errors'][0]);
    }

    public function testExpiredSessionIsRefreshedOncePerChunk(): void
    {
        $results = $this->validatorFailingOn('/verify', 401)->validateBatch($this->emails(3));

        $this->assertCount(3, $results);
        $this->assertCount(2, array_keys($this->requests(), '/jwt', true));
        $this->assertCount(6, array_keys($this->requests(), '/verify', true));
    }

    public function testSuccessfulBatchStillReturnsVerdicts(): void
    {
        $results = $this->validatorFailingOn('/none', 500)->validateBatch($this->emails(4));

        $this->assertSame([true, true, true, true], array_column($results, 'is_valid'));
    }

    public function testRefusedProviderDoesNotMakeAnEmailInvalid(): void
    {
        $dns = $this->createMock(DnsCheckerInterface::class);
        $dns->method('validateDomain')->willReturn([
            'domain' => 'example.org', 'has_mx' => true, 'has_a' => true,
            'has_spf' => true, 'has_dmarc' => true, 'response_time' => 1.0,
        ]);
        $validator = new EmailValidator(['check_dnschecker' => true], $dns, $this->validatorFailingOn('/verify', 403));

        $result = $validator->validate('office@gmail.com');

        $this->assertTrue($result['is_valid']);
        $this->assertNull($result['smtp_valid']);
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('HTTP 403', implode(' ', $result['warnings']));
    }

    public function testProofyAndHunterApiErrorsGiveNoVerdict(): void
    {
        $proofy = new ProofyApiValidator();
        $hunter = new HunterApiValidator();

        $this->assertNull($proofy->parseApiResponse('a@example.com', [], 429)['is_valid']);
        $this->assertNull($proofy->parseApiResponse('a@example.com', [], 200)['is_valid']);
        $this->assertNull($hunter->parseVerifierApiResponse('a@example.com', [], 429)['is_valid']);
        $this->assertFalse($proofy->validate('not-an-email')['is_valid']);
        $this->assertFalse($hunter->validate('not-an-email')['is_valid']);
    }

    private function validatorFailingOn(string $path, int $code): DnsCheckerApiValidator
    {
        file_put_contents($this->dir . '/fail', $path . ' ' . $code);

        return new DnsCheckerApiValidator([
            'csrf_url' => $this->baseUrl . '/csrf',
            'jwt_url' => $this->baseUrl . '/jwt',
            'verify_url' => $this->baseUrl . '/verify',
            'timeout' => 5,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function emails(int $count): array
    {
        return array_map(static fn (int $i): string => "user{$i}@example.com", range(1, $count));
    }

    /**
     * @return array<int, string>
     */
    private function requests(): array
    {
        return file($this->dir . '/requests.log', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
