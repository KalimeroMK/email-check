<?php

declare(strict_types=1);

/**
 * Compares the live DNS and SMTP checks of this package with saved UseBouncer responses.
 *
 * Usage:
 *   php src/Scripts/compare-with-reference.php [reference.json] [--workers=8] [--timeout=10]
 *       [--helo=mail.example.com] [--from=probe@example.com] [--proxy=socks5://127.0.0.1:1080]
 *       [--no-smtp] [--save=rows.json]
 *
 * The reference is a JSON list of UseBouncer response objects (default
 * output/bouncer-responses.json). It holds real addresses, keep it out of the repository.
 */

use KalimeroMK\EmailCheck\EmailValidator;

require __DIR__ . '/../../vendor/autoload.php';

$options = ['workers' => '8', 'timeout' => '10', 'helo' => null, 'from' => null, 'proxy' => null, 'no-smtp' => false, 'save' => null, 'shard' => null];
$file = __DIR__ . '/../../output/bouncer-responses.json';
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) === 1 && array_key_exists($matches[1], $options)) {
        $options[$matches[1]] = $matches[2] ?? true;
    } else {
        $file = $argument;
    }
}

$reference = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (!is_array($reference) || $reference === []) {
    fwrite(STDERR, "No UseBouncer responses in {$file}\n");
    exit(1);
}
$reference = array_values($reference);

// A worker checks every N-th address and prints one JSON row for each
if (is_string($options['shard'])) {
    [$shard, $shards] = array_map('intval', explode('/', $options['shard']));
    $validator = new EmailValidator([
        'check_smtp' => $options['no-smtp'] !== true,
        'smtp_timeout' => (int) $options['timeout'],
        'smtp_helo_host' => $options['helo'],
        'smtp_from_email' => $options['from'],
        'smtp_proxy' => $options['proxy'],
    ]);

    foreach ($reference as $index => $row) {
        if ($index % $shards !== $shard) {
            continue;
        }
        $result = $validator->validate($row['email']);
        echo json_encode([
            'email' => $row['email'],
            'status' => $result['status'],
            'reason' => $result['reason'],
            'smtp_status_code' => $result['smtp_status_code'],
            'smtp_response' => $result['smtp_response'],
            'domain_valid' => $result['domain_valid'],
            'lookup_failed' => !empty($result['dns_checks']['lookup_failed']),
            'reference_status' => $row['status'],
            'reference_reason' => $row['reason'],
            'reference_accept_all' => $row['domain']['acceptAll'] ?? 'unknown',
            'reference_provider' => $row['provider'] ?? null,
        ]), "\n";
    }
    exit(0);
}

$workers = max(1, min((int) $options['workers'], count($reference)));
$processes = [];
for ($shard = 0; $shard < $workers; $shard++) {
    $command = [PHP_BINARY, __FILE__, $file, "--shard={$shard}/{$workers}", '--timeout=' . $options['timeout']];
    foreach (['helo', 'from', 'proxy'] as $name) {
        if (is_string($options[$name])) {
            $command[] = "--{$name}=" . $options[$name];
        }
    }
    if ($options['no-smtp'] === true) {
        $command[] = '--no-smtp';
    }
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if ($process === false) {
        fwrite(STDERR, "Could not start worker {$shard}\n");
        exit(1);
    }
    $processes[] = [$process, $pipes[1]];
}

$rows = [];
foreach ($processes as [$process, $pipe]) {
    foreach (explode("\n", trim((string) stream_get_contents($pipe))) as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    proc_close($process);
}

if (is_string($options['save'])) {
    file_put_contents($options['save'], json_encode($rows, JSON_PRETTY_PRINT));
}

$statuses = ['deliverable', 'risky', 'undeliverable', 'unknown'];
$matrix = [];
$codes = [];
$contradictions = [];
$dnsDisagreements = [];
$confirmed = 0;
$agreed = 0;
$catchAll = ['same' => 0, 'different' => 0];

foreach ($rows as $row) {
    $matrix[$row['status']][$row['reference_status']] = ($matrix[$row['status']][$row['reference_status']] ?? 0) + 1;
    $code = $row['smtp_status_code'] ?? 'not_checked';
    $codes[$code] = ($codes[$code] ?? 0) + 1;

    // UseBouncer found a mail server for every address it gave a mailbox verdict on
    if (!$row['domain_valid'] && $row['reference_reason'] !== 'invalid_domain' && $row['reference_reason'] !== 'dns_error') {
        $dnsDisagreements[] = $row['email'] . ($row['lookup_failed'] ? ' (DNS lookup failed)' : ' (no MX or A record)');
    }

    if ($row['status'] !== 'unknown' && $row['reference_status'] !== 'unknown') {
        $confirmed++;
        if ($row['status'] === $row['reference_status']) {
            $agreed++;
        }
    }

    $opposite = ($row['status'] === 'undeliverable' && $row['reference_status'] === 'deliverable')
        || ($row['status'] === 'deliverable' && $row['reference_status'] === 'undeliverable');
    if ($opposite) {
        $contradictions[] = sprintf('%s: %s here, %s in the reference (%s)', $row['email'], $row['status'], $row['reference_status'], $row['smtp_response'] ?? $row['reason']);
    }

    if (in_array($code, ['success', 'catch_all'], true) && $row['reference_accept_all'] !== 'unknown') {
        $catchAll[($code === 'catch_all') === ($row['reference_accept_all'] === 'yes') ? 'same' : 'different']++;
    }
}

$total = count($rows);
printf("Addresses: %d\n\n", $total);
printf("%-16s%s\n", 'here \\ reference', implode('', array_map(static fn (string $status): string => sprintf('%15s', $status), $statuses)));
foreach ($statuses as $status) {
    printf("%-16s", $status);
    foreach ($statuses as $referenceStatus) {
        printf('%15d', $matrix[$status][$referenceStatus] ?? 0);
    }
    echo "\n";
}

$known = $total - array_sum($matrix['unknown'] ?? []);
printf("\nAddresses with a verdict here: %d of %d (%.1f%%)\n", $known, $total, $total > 0 ? $known / $total * 100 : 0);
printf("Same status where both gave a verdict: %d of %d (%.1f%%)\n", $agreed, $confirmed, $confirmed > 0 ? $agreed / $confirmed * 100 : 0);
printf("Same answer on catch-all, where both checked it: %d of %d\n", $catchAll['same'], $catchAll['same'] + $catchAll['different']);

arsort($codes);
echo "\nSMTP status codes here:\n";
foreach ($codes as $code => $count) {
    printf("  %-20s%d\n", $code, $count);
}

printf("\nDomains rejected here that the reference reached: %d\n", count($dnsDisagreements));
foreach ($dnsDisagreements as $line) {
    echo "  {$line}\n";
}

printf("\nOpposite verdicts (deliverable against undeliverable): %d\n", count($contradictions));
foreach ($contradictions as $line) {
    echo "  {$line}\n";
}

exit($contradictions === [] && $dnsDisagreements === [] ? 0 : 2);
