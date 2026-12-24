<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Tests;

use KalimeroMK\EmailCheck\Detectors\DisposableEmailDetector;
use KalimeroMK\EmailCheck\Detectors\FreeProviderDetector;
use KalimeroMK\EmailCheck\Detectors\RoleAccountDetector;
use KalimeroMK\EmailCheck\EmailValidator;
use KalimeroMK\EmailCheck\Interfaces\DnsCheckerInterface;
use KalimeroMK\EmailCheck\Validators\UseBouncerApiValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Compares the checks that need no network with saved UseBouncer responses.
 *
 * The responses hold real addresses, so the file is not in the repository. Put the
 * list of UseBouncer response objects in output/bouncer-responses.json, or point
 * BOUNCER_REFERENCE_FILE at it. Without the file the tests are skipped.
 *
 * src/Scripts/compare-with-reference.php compares the live DNS and SMTP checks.
 */
#[Group('reference')]
final class BouncerReferenceTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $reference = [];

    protected function setUp(): void
    {
        $file = getenv('BOUNCER_REFERENCE_FILE') ?: __DIR__ . '/../output/bouncer-responses.json';
        if (!is_file($file)) {
            $this->markTestSkipped('No UseBouncer reference file at ' . $file);
        }

        $rows = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->reference = array_values($rows);
    }

    public function testRoleAccountsMatchTheReference(): void
    {
        $detector = new RoleAccountDetector();

        $this->assertSame([], $this->disagreements(
            static fn (array $row): bool => $detector->isRoleAccount($row['email']),
            static fn (array $row): string => $row['account']['role'],
        ));
    }

    public function testFreeProvidersMatchTheReference(): void
    {
        $detector = new FreeProviderDetector();

        $this->assertSame([], $this->disagreements(
            static fn (array $row): bool => $detector->isFreeProvider($row['email']),
            static fn (array $row): string => $row['domain']['free'],
        ));
    }

    public function testDisposableDomainsMatchTheReference(): void
    {
        $detector = new DisposableEmailDetector();

        $this->assertSame([], $this->disagreements(
            static fn (array $row): bool => $detector->isDisposable($row['email']),
            static fn (array $row): string => $row['domain']['disposable'],
        ));
    }

    public function testFormatChecksRejectOnlyWhatTheReferenceRejects(): void
    {
        $dns = $this->createMock(DnsCheckerInterface::class);
        $dns->method('validateDomain')->willReturn(['has_mx' => true, 'has_a' => false]);
        $validator = new EmailValidator([], $dns);

        $wrong = [];
        foreach ($this->reference as $row) {
            $rejected = $validator->validate($row['email'])['reason'] === 'invalid_email';
            if ($rejected !== ($row['reason'] === 'invalid_email')) {
                $wrong[] = $row['email'];
            }
        }

        $this->assertSame([], $wrong);
    }

    public function testVerdictOfUseBouncerReachesTheResultUnchanged(): void
    {
        $dns = $this->createMock(DnsCheckerInterface::class);
        $dns->method('validateDomain')->willReturn(['has_mx' => true, 'has_a' => false]);

        $bouncer = new class () extends UseBouncerApiValidator {
            /** @var array<string, array<string, mixed>> */
            public array $responses = [];

            public function validate(string $email): array
            {
                return $this->parseApiResponse($email, $this->responses[$email]);
            }
        };
        foreach ($this->reference as $row) {
            $bouncer->responses[$row['email']] = $row;
        }

        $validator = new EmailValidator(['check_usebouncer' => true], $dns, useBouncerApiValidator: $bouncer);

        $wrong = [];
        foreach ($this->reference as $row) {
            $result = $validator->validate($row['email']);

            $sameVerdict = $result['status'] === $row['status']
                && ($row['status'] === 'unknown' || $result['reason'] === $row['reason'])
                && $result['is_valid'] === ($row['status'] !== 'undeliverable');
            if (!$sameVerdict) {
                $wrong[] = sprintf('%s: %s/%s, reference %s/%s', $row['email'], $result['status'], $result['reason'], $row['status'], $row['reason']);
            }
        }

        $this->assertSame([], $wrong);
    }

    /**
     * Addresses where a detector and the reference flag ("yes", "no" or "unknown") differ.
     *
     * @param callable(array<string, mixed>): bool $detected
     * @param callable(array<string, mixed>): string $flag
     * @return list<string>
     */
    private function disagreements(callable $detected, callable $flag): array
    {
        $wrong = [];
        foreach ($this->reference as $row) {
            $expected = $flag($row);
            if ($expected !== 'unknown' && $detected($row) !== ($expected === 'yes')) {
                $wrong[] = $row['email'] . ' (reference: ' . $expected . ')';
            }
        }

        return $wrong;
    }
}
