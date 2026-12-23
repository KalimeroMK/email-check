<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\Data\EnvFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnvFileTest extends TestCase
{
    #[DataProvider('lines')]
    public function testParsesValue(string $line, string $expected): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($path, "# comment\n\n" . $line . "\n");

        try {
            $this->assertSame(['KEY' => $expected], EnvFile::load($path));
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lines(): array
    {
        return [
            'plain' => ['KEY=true', 'true'],
            'inline comment' => ['KEY=true   # enable it', 'true'],
            'empty with comment' => ['KEY=      # optional', ''],
            'hash inside value' => ['KEY=pass#word', 'pass#word'],
            'leading hash' => ['KEY=#secret', '#secret'],
            'quoted hash' => ['KEY="pass # word"', 'pass # word'],
            'quoted with comment' => ["KEY='some value' # it's a note", 'some value'],
            'equals inside value' => ['KEY=a=b', 'a=b'],
            'spaces inside value' => ['KEY=Email Validator', 'Email Validator'],
        ];
    }

    public function testMissingFileGivesNoValues(): void
    {
        $this->assertSame([], EnvFile::load(__DIR__ . '/does-not-exist.env'));
    }

    public function testExampleFileHasNoCommentsInValues(): void
    {
        $env = EnvFile::load(__DIR__ . '/../env.example');

        $this->assertSame('false', $env['CHECK_SMTP']);
        $this->assertSame('', $env['HUNTER_API_KEY']);
        $this->assertArrayNotHasKey('SMTP_HELO_HOST', $env);
        foreach ($env as $value) {
            $this->assertStringNotContainsString('#', $value);
        }
    }
}
