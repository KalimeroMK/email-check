<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\Detectors\FreeProviderDetector;
use KalimeroMK\EmailCheck\Detectors\RoleAccountDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoleAndFreeProviderDetectorTest extends TestCase
{
    #[DataProvider('roleAddresses')]
    public function testRoleAccount(string $email, bool $expected): void
    {
        $this->assertSame($expected, (new RoleAccountDetector())->isRoleAccount($email));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function roleAddresses(): array
    {
        return [
            'info' => ['info@example.org', true],
            'upper case' => ['Support@Example.org', true],
            'plus tag' => ['sales+spring@example.org', true],
            'person' => ['john.smith@example.org', false],
            'role name inside a longer name' => ['infoline@example.org', false],
            'role name with a number' => ['info50@example.org', false],
            'role name after a dot' => ['john.info@example.org', false],
        ];
    }

    public function testExtraRoleNames(): void
    {
        $detector = new RoleAccountDetector(['Banquets']);

        $this->assertTrue($detector->isRoleAccount('banquets@example.org'));
    }

    #[DataProvider('freeAddresses')]
    public function testFreeProvider(string $email, bool $expected): void
    {
        $this->assertSame($expected, (new FreeProviderDetector())->isFreeProvider($email));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function freeAddresses(): array
    {
        return [
            'gmail' => ['john@gmail.com', true],
            'upper case' => ['john@Yahoo.COM', true],
            'consumer ISP' => ['john@comcast.net', true],
            'subdomain of a provider' => ['john@ix.netcom.com', true],
            'company domain' => ['john@example.org', false],
            'lookalike domain' => ['john@notgmail.com', false],
            'provider name as subdomain' => ['john@gmail.com.example.org', false],
        ];
    }

    public function testExtraFreeDomains(): void
    {
        $detector = new FreeProviderDetector(['Example.net']);

        $this->assertTrue($detector->isFreeProvider('john@example.net'));
    }
}
