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

    /** @var resource|null */
    private $proxy = null;

    private string $dir = '';

    protected function tearDown(): void
    {
        foreach ([$this->server, $this->proxy] as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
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
            'catch-all check without reply' => [['other' => ''], null, 'unknown'],
            'catch-all check deferred' => [['other' => '451 4.7.1 Please try again later'], null, 'unknown'],
            'catch-all check blocklisted' => [['other' => '550 5.7.1 Client host blocked using Spamhaus'], null, 'unknown'],
            'unknown recipient refused as relaying' => [['other' => '550 5.7.1 Relaying denied'], true, 'success'],
            'no such user' => [['user' => "550-5.1.1 The email account that you tried to reach\r\n550 5.1.1 does not exist."], false, 'mailbox_not_found'],
            'exchange online' => [['user' => '550 5.4.1 Recipient address rejected: Access denied.'], false, 'mailbox_not_found'],
            'full' => [['user' => '552 5.2.2 The recipient inbox is out of storage space'], null, 'mailbox_full'],
            'greylisted' => [['user' => '450 4.7.1 Greylisted, try again later'], null, 'greylisted'],
            'deferred' => [['user' => '451 4.7.1 <user@example.com>: Recipient address rejected: Temporary deferral, try again soon'], null, 'greylisted'],
            'mimecast network block' => [['user' => '554 Host network not allowed - https://community.mimecast.com/docs/DOC-1369#554'], null, 'ip_blocked'],
            'access denied for this host' => [['user' => '503 5.7.0 Error: access denied for unknown[203.0.113.5]'], null, 'ip_blocked'],
            'temporary failure' => [['user' => '451 4.3.0 Internal error'], null, 'server_error'],
            'outlook.com no such user' => [['user' => '550 5.5.0 Requested action not taken: mailbox unavailable'], false, 'mailbox_not_found'],
            'exim no such user' => [['user' => '550 Unrouteable address'], false, 'mailbox_not_found'],
            'sendmail no such user' => [['user' => '553 5.3.0 <user@example.com>... Addressee unknown'], false, 'mailbox_not_found'],
            'invalid address' => [['user' => '550 Address invalid'], false, 'mailbox_not_found'],
            'postfix address verification' => [['user' => '550 5.1.0 Recipient address rejected: undeliverable address'], false, 'mailbox_not_found'],
            'mailbox unavailable for policy' => [['user' => '550 Requested action not taken: mailbox unavailable, message blocked by spam policy'], null, 'server_error'],
            'cannot verify' => [['user' => '252 Cannot VRFY user, but will accept message'], null, 'unknown'],
            'will forward' => [['user' => '251 User not local; will forward'], true, 'success'],
            'server without EHLO' => [['EHLO' => '502 Command not implemented'], true, 'success'],
            'blocklisted at EHLO' => [['EHLO' => '550 5.7.1 Bad HELO, blocked using Spamhaus'], null, 'ip_blocked'],
            'relaying denied' => [['user' => '550 5.7.1 Relaying denied'], null, 'server_error'],
            'blocklisted at RCPT' => [['user' => '550 5.7.1 Service unavailable, Client host blocked using Spamhaus'], null, 'ip_blocked'],
            'blocklisted at connect' => [['connect' => '554 5.7.1 listed by zen.spamhaus.org'], null, 'ip_blocked'],
            'no reverse DNS' => [['MAIL' => '550 5.7.25 Forward-confirmed reverse DNS failed'], null, 'ip_blocked'],
            'closed without reply' => [['EHLO' => ''], null, 'connection_failure'],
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

    public function testUnansweredCatchAllCheckIsRepeatedForTheNextAddress(): void
    {
        $validator = $this->validator(['other' => '451 4.7.1 Please try again later']);

        $validator->validate('user@example.com');
        $validator->validate('user@example.com');

        $this->assertSame(2, substr_count($this->log(), 'no-such-user-'));
    }

    public function testAddressLiteralIsAllowedInHelo(): void
    {
        $this->validator([], ['helo_host' => '[8.8.4.4]'])->validate('user@example.com');

        $this->assertStringContainsString("EHLO [8.8.4.4]\n", $this->log());
    }

    public function testHeloIsSentWhenEhloIsNotImplemented(): void
    {
        $this->validator(['EHLO' => '502 Command not implemented'])->validate('user@example.com');

        $this->assertStringContainsString("EHLO ", $this->log());
        $this->assertStringContainsString("HELO ", str_replace('EHLO ', '', $this->log()));
    }

    public function testGreylistedAddressReportsWhenToRetry(): void
    {
        $result = $this->validator(['user' => '450 4.2.0 Greylisted, see http://postgrey.schweikert.ch/help'])->validate('user@example.com');

        $this->assertSame('greylisted', $result['smtp_status_code']);
        $this->assertSame(60, $result['retry_after']);
        $this->assertSame(1, substr_count($this->log(), "connect\n"));
    }

    public function testGreylistedAddressIsAskedAgainWhenRetriesAreConfigured(): void
    {
        $validator = $this->validator(
            ['user' => '450 4.7.1 Greylisted, try again later', 'user#2' => '250 OK'],
            ['greylist_retries' => 1, 'greylist_retry_delay' => 0]
        );

        $result = $validator->validate('user@example.com');

        $this->assertTrue($result['smtp_valid']);
        $this->assertSame('success', $result['smtp_status_code']);
        $this->assertNull($result['retry_after']);
        $this->assertSame(2, substr_count($this->log(), "connect\n"));
    }

    public function testSessionGoesThroughTheSocksProxy(): void
    {
        $validator = $this->validator([]);
        $proxyPort = $this->startSocksProxy();

        $proxied = new class (['port' => $validator->getConfig('port'), 'timeout' => 3, 'proxy' => 'socks5://127.0.0.1:' . $proxyPort]) extends SMTPValidator {
            protected function getMxRecords(string $domain): array
            {
                return ['localhost'];
            }
        };

        $result = $proxied->validate('user@example.com');

        $this->assertSame('success', $result['smtp_status_code']);
        $this->assertTrue($result['smtp_valid']);
        $this->assertSame("localhost\n", (string) file_get_contents($this->dir . '/proxy.log'));
    }

    public function testUnreachableProxyGivesNoVerdict(): void
    {
        $validator = $this->validator([], ['proxy' => 'socks5://127.0.0.1:1']);

        $result = $validator->validate('user@example.com');

        $this->assertNull($result['smtp_valid']);
        $this->assertSame('connection_failure', $result['smtp_status_code']);
        $this->assertSame('', $this->log());
    }

    /**
     * Starts a SOCKS5 proxy that logs the host it is asked for and relays the session.
     */
    private function startSocksProxy(): int
    {
        file_put_contents($this->dir . '/proxy.php', <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents(__DIR__ . '/proxy-port.tmp', substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename(__DIR__ . '/proxy-port.tmp', __DIR__ . '/proxy-port');
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $greeting = fread($client, 2);
    fread($client, ord($greeting[1]));
    fwrite($client, "\x05\x00");
    $request = fread($client, 5);
    $host = fread($client, ord($request[4]));
    $port = unpack('n', fread($client, 2))[1];
    file_put_contents(__DIR__ . '/proxy.log', $host . "\n", FILE_APPEND);
    $target = @stream_socket_client("tcp://{$host}:{$port}");
    if ($target === false) {
        fwrite($client, "\x05\x05\x00\x01\x00\x00\x00\x00\x00\x00");
        fclose($client);
        continue;
    }
    fwrite($client, "\x05\x00\x00\x01\x7f\x00\x00\x01\x00\x00");
    while (true) {
        $read = [$client, $target];
        $write = $except = null;
        if (stream_select($read, $write, $except, 10) < 1) {
            break;
        }
        foreach ($read as $from) {
            $data = fread($from, 8192);
            if ($data === '' || $data === false) {
                break 2;
            }
            fwrite($from === $client ? $target : $client, $data);
        }
    }
    fclose($client);
    fclose($target);
}
PHP);

        $output = ['file', $this->dir . '/proxy-server.log', 'a'];
        $proxy = proc_open([PHP_BINARY, $this->dir . '/proxy.php'], [1 => $output, 2 => $output], $pipes);
        $this->assertIsResource($proxy);
        $this->proxy = $proxy;

        for ($i = 0; $i < 100 && !is_file($this->dir . '/proxy-port'); $i++) {
            usleep(50000);
        }

        return (int) file_get_contents($this->dir . '/proxy-port');
    }

    private function log(): string
    {
        return is_file($this->dir . '/session.log') ? (string) file_get_contents($this->dir . '/session.log') : '';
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
    + ['connect' => '220 ready', 'EHLO' => "250-hi\r\n250 SIZE 1000000", 'HELO' => '250 hi', 'MAIL' => '250 OK', 'user' => '250 OK', 'other' => '550 5.1.1 User unknown', 'QUIT' => '221 bye'];
$log = fn (string $line) => file_put_contents(__DIR__ . '/session.log', $line . "\n", FILE_APPEND);
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents(__DIR__ . '/port.tmp', substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename(__DIR__ . '/port.tmp', __DIR__ . '/port');
$connections = 0;
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $connections++;
    $log('connect');
    $key = 'connect';
    while (true) {
        // "user#2" is the reply to "user" from the second connection on
        $reply = $replies[$key] ?? '500 unknown command';
        for ($n = $connections; $n > 1; $n--) {
            if (isset($replies[$key . '#' . $n])) {
                $reply = $replies[$key . '#' . $n];
                break;
            }
        }
        if ($reply === '') {
            break;
        }
        fwrite($client, $reply . "\r\n");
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
