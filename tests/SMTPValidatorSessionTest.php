<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\Validators\SMTPValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs SMTPValidator against a local SMTP server whose replies are set per test.
 */
class SMTPValidatorSessionTest extends TestCase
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
     * @param array<string, string> $replies
     */
    #[DataProvider('sessions')]
    public function testVerdict(array $replies, ?bool $expected, string $code): void
    {
        $result = $this->validator($replies)->validate('user@example.com');

        $this->assertSame($code, $result['smtp_status_code']);
        $this->assertSame($expected, $result['smtp_valid']);
        $this->assertSame($expected, $result['is_valid']);
    }

    /**
     * @return array<string, array{array<string, string>, ?bool, string}>
     */
    public static function sessions(): array
    {
        return [
            'confirmed' => [[], true, 'success'],
            'multi-line greeting' => [['connect' => "220-hello\r\n220 ready"], true, 'success'],
            'catch-all' => [['other' => '250 OK'], null, 'catch_all'],
            'no such user' => [['user' => "550-5.1.1 The email account that you tried to reach\r\n550 5.1.1 does not exist."], false, 'mailbox_not_found'],
            'exchange online' => [['user' => '550 5.4.1 Recipient address rejected: Access denied.'], false, 'mailbox_not_found'],
            'full' => [['user' => '552 5.2.2 The recipient inbox is out of storage space'], false, 'mailbox_full'],
            'greylisted' => [['user' => '450 4.7.1 Greylisted, try again later'], null, 'server_error'],
            'relaying denied' => [['user' => '550 5.7.1 Relaying denied'], null, 'server_error'],
            'blocklisted at RCPT' => [['user' => '550 5.7.1 Service unavailable, Client host blocked using Spamhaus'], null, 'ip_blocked'],
            'blocklisted at connect' => [['connect' => '554 5.7.1 listed by zen.spamhaus.org'], null, 'ip_blocked'],
            'no reverse DNS' => [['MAIL' => '550 5.7.25 Forward-confirmed reverse DNS failed'], null, 'ip_blocked'],
            'closed without reply' => [['HELO' => ''], null, 'connection_failure'],
        ];
    }

    public function testRefusingProviderIsAskedOnlyOnce(): void
    {
        $validator = $this->validator(['connect' => '554 5.7.1 listed by zen.spamhaus.org']);

        $validator->validate('user@example.com');
        $second = $validator->validate('someone@example.com');

        $this->assertNull($second['smtp_valid']);
        $this->assertSame('ip_blocked', $second['smtp_status_code']);
        $this->assertSame(1, substr_count($this->log(), "connect\n"));
    }

    public function testCatchAllIsProbedOncePerDomain(): void
    {
        $validator = $this->validator([]);

        $this->assertTrue($validator->validate('user@example.com')['smtp_valid']);
        $this->assertTrue($validator->validate('user@example.com')['smtp_valid']);
        $this->assertSame(1, substr_count($this->log(), 'no-such-user-'));
    }

    public function testAddressLiteralIsAllowedInHelo(): void
    {
        $this->validator([], ['helo_host' => '[8.8.4.4]'])->validate('user@example.com');

        $this->assertStringContainsString("HELO [8.8.4.4]\n", $this->log());
    }

    private function log(): string
    {
        return (string) file_get_contents($this->dir . '/session.log');
    }

    /**
     * @param array<string, string> $replies
     * @param array<string, mixed> $config
     */
    private function validator(array $replies, array $config = []): SMTPValidator
    {
        $this->dir = sys_get_temp_dir() . '/email_check_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/replies.json', json_encode($replies));
        file_put_contents($this->dir . '/server.php', <<<'PHP'
<?php
$replies = json_decode(file_get_contents(__DIR__ . '/replies.json'), true)
    + ['connect' => '220 ready', 'HELO' => '250 hi', 'MAIL' => '250 OK', 'user' => '250 OK', 'other' => '550 5.1.1 User unknown', 'QUIT' => '221 bye'];
$log = fn (string $line) => file_put_contents(__DIR__ . '/session.log', $line . "\n", FILE_APPEND);
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents(__DIR__ . '/port.tmp', substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename(__DIR__ . '/port.tmp', __DIR__ . '/port');
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $log('connect');
    $key = 'connect';
    while (true) {
        if ($replies[$key] === '') {
            break;
        }
        fwrite($client, $replies[$key] . "\r\n");
        $line = fgets($client);
        if ($line === false) {
            break;
        }
        $log(trim($line));
        $key = strtok(trim($line), ' :');
        if ($key === 'RCPT') {
            $key = str_contains($line, '<user@') ? 'user' : 'other';
        }
    }
    fclose($client);
}
PHP);

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = proc_open([PHP_BINARY, $this->dir . '/server.php'], [1 => $output, 2 => $output], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;

        for ($i = 0; $i < 100 && !is_file($this->dir . '/port'); $i++) {
            usleep(50000);
        }
        $port = (int) file_get_contents($this->dir . '/port');

        return new class (['port' => $port, 'timeout' => 3] + $config) extends SMTPValidator {
            protected function getMxRecords(string $domain): array
            {
                return ['127.0.0.1'];
            }
        };
    }
}
