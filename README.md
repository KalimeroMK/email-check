<div align="center">
  <img src="./og-image.png" alt="PHP Email Check Logo" width="400">
  <h1>PHP Email Check 📧</h1>
</div>

[![Latest Stable Version](https://img.shields.io/packagist/v/kalimeromk/email-check.svg)](https://packagist.org/packages/kalimeromk/email-check)
[![License](https://img.shields.io/packagist/l/kalimeromk/email-check.svg)](https://packagist.org/packages/kalimeromk/email-check/)

A lightweight PHP library for advanced email address validation. It performs multi-layered checks, including syntax, domain validity (DNS), disposable service detection, and more.

## 📋 Table of Contents

- [Key Features](#-key-features)
- [Installation](#-installation)
- [System Requirements](#-system-requirements)
- [Quick Start](#-quick-start)
- [Basic Usage](#basic-usage)
- [Advanced Features](#advanced-features)
  - [Pattern Filtering](#pattern-filtering)
  - [Disposable Email Detection](#disposable-email-detection)
  - [DNS Cache Configuration](#dns-cache-configuration)
  - [Mass Email Validation](#mass-email-validation)
  - [Domain Suggestions](#domain-suggestions)
  - [SMTP Mailbox Check](#smtp-mailbox-check)
  - [Setting Up a Server for the SMTP Check](#setting-up-a-server-for-the-smtp-check)
  - [Mailbox Verification with UseBouncer](#mailbox-verification-with-usebouncer)
- [Configuration](#configuration)
- [Testing](#testing)
- [API Reference](#api-reference)
- [Contributing](#contributing)
- [License](#license)

## ✨ Key Features

- ✅ **Format Check:** Validates the basic `user@domain.com` syntax using PHP's filter_var and advanced validation
- 🌐 **Domain Check:** Verifies the domain by checking for valid `MX` and `A` DNS records
- 🔍 **Advanced Validation:** Comprehensive email format validation with length checks and forbidden character detection
- ⚡ **DNS Caching:** Built-in caching for DNS queries to improve performance
- 💡 **Typo Correction Suggestions:** Offers "Did you mean?" suggestions for common typos in domain names
- 🚫 **Disposable Email Detection:** Blocks known disposable/temporary email services with auto-updating lists from multiple sources
- 📧 **SMTP Validation:** Optional real-time SMTP validation to verify mailbox existence (disabled by default)
- 📮 **UseBouncer Integration:** Optional mailbox verification through the official UseBouncer API (disabled by default, needs an API key)
- 🔧 **Configurable:** Customizable DNS servers, timeouts, and validation options
- 📦 **Batch Processing:** Validate multiple emails at once
- 🧪 **Comprehensive Testing:** 150+ tests with 500+ assertions covering all functionality
- 🚀 **Mass Validation:** Parallel processing for millions of emails with optimized performance

## ⚠️ Important Notice & Limitations

> **Please Note:** This package performs a detailed technical analysis of an email address. However, it **cannot 100% guarantee** that a specific mailbox actually exists or is active. The only definitive way to verify this is by sending an email with a confirmation link.

## 📦 Installation

Install the package easily via Composer.

```bash
composer require kalimeromk/email-check
```

## ⚙️ System Requirements

### Minimum Requirements

- **PHP:** 8.1 or higher
- **Memory:** 256MB RAM
- **CPU:** 2 cores
- **Extensions:** `ext-json`, `ext-mbstring`

### Recommended for Mass Validation

- **PHP:** 8.4 or higher
- **Memory:** 128GB RAM (for 9M+ emails)
- **CPU:** 40+ cores with hyperthreading (80 threads)
- **Storage:** RAID 10 SSD for optimal I/O performance
- **Extensions:** `ext-pcntl` (for parallel processing)

## 🚀 Quick Start

```php
<?php
require 'vendor/autoload.php';

use KalimeroMK\EmailCheck\EmailValidator;

$validator = new EmailValidator();
$result = $validator->validate('test@gmail.com');

if ($result['is_valid']) {
    echo "Email is valid!";
} else {
    echo "Email is invalid: " . implode(', ', $result['errors']);
}
```

## 📖 Basic Usage

### Understanding the Result

The `validate()` method returns an associative array with the following keys:

| Key                | Type         | Description                                                                               |
| :----------------- | :----------- | :---------------------------------------------------------------------------------------- |
| `email`            | string       | The submitted email address.                                                              |
| `is_valid`         | bool         | `true` if the format and domain checks pass and no enabled mailbox check rejects the address. |
| `status`           | string       | `deliverable` (a mail server confirmed the mailbox), `risky` (may bounce), `undeliverable` or `unknown` (nobody answered). |
| `reason`           | string       | Why the address has that status, see the table below.                                     |
| `role_account`     | bool         | `true` for an address of a function, such as `info@` or `support@`.                       |
| `free_provider`    | bool         | `true` if the domain belongs to a free mailbox provider such as `gmail.com`.               |
| `did_you_mean`     | string\|null | Unverified suggestion for an undeliverable address with a mistyped domain.                 |
| `retry_after`      | int\|null    | Seconds to wait before checking a greylisted address again.                               |
| `domain_valid`     | bool         | `true` if the domain has valid MX or A DNS records.                                       |
| `is_disposable`    | bool         | `true` if the email is from a known disposable service.                                   |
| `pattern_valid`    | bool         | `true` if email passes pattern filtering (fast rejection).                                |
| `pattern_status`   | string       | Pattern validation status: `passed`, `rejected`, or `warning`.                            |
| `matched_pattern`  | string\|null | Regex pattern that matched (if rejected), `null` if passed.                               |
| `smtp_valid`       | bool\|null   | `true` if the mailbox is confirmed, `false` if the mail server rejects it, `null` if there is no answer or the check is disabled. |
| `smtp_response`    | string\|null | SMTP server response (if SMTP validation enabled), `null` if disabled.                    |
| `smtp_status_code` | string\|null | Detailed SMTP status code (if SMTP validation enabled), `null` if disabled.               |
| `timestamp`        | string       | When the validation was performed.                                                        |

`is_valid` stays `true` for an address nobody could confirm, so use `status` to tell a confirmed mailbox from an unanswered one:

| `status`        | `reason`             | Meaning                                                                    |
| :-------------- | :------------------- | :------------------------------------------------------------------------- |
| `deliverable`   | `accepted_email`     | A mail server confirmed the mailbox                                        |
| `risky`         | `low_deliverability` | The domain accepts any address, or the mailbox is full                     |
| `risky`         | `low_quality`        | Disposable address                                                         |
| `undeliverable` | `invalid_email`      | The format is invalid                                                      |
| `undeliverable` | `invalid_domain`     | The domain has no MX or A record, or publishes a null MX                   |
| `undeliverable` | `rejected_email`     | The mail server rejected the mailbox                                       |
| `unknown`       | `not_checked`        | No mailbox check is enabled                                                |
| `unknown`       | `dns_error`          | The DNS lookup failed, so the domain could not be checked (`is_valid` is `false`) |
| `unknown`       | `unavailable_smtp`   | No mail server of the domain could be reached                              |
| `unknown`       | `unknown`            | The mail server gave no answer about the mailbox, see `smtp_status_code`   |

With `check_usebouncer` enabled, `status` and `reason` are the ones UseBouncer returns.

The address is trimmed and an internationalized domain is converted to its ASCII form before the checks.

### Example Output

```php
$result = $validator->validate('test@gmail.com');

// Output:
[
    'email' => 'test@gmail.com',
    'is_valid' => true,
    'domain_valid' => true,
    'is_disposable' => false,
    'pattern_valid' => true,
    'pattern_status' => 'passed',
    'matched_pattern' => null,
    'smtp_valid' => null,
    'smtp_response' => null,
    'smtp_status_code' => null,
    'timestamp' => '2025-10-08 15:43:06'
]
```

## 🔧 Advanced Features

### Pattern Filtering

Pattern filtering provides ultra-fast rejection of obviously invalid emails before expensive DNS/SMTP checks:

```php
$validator = new EmailValidator([
    'enable_pattern_filtering' => true,
    'pattern_strict_mode' => false,
]);

$result = $validator->validate('invalid-email');

if ($result['pattern_status'] === 'rejected') {
    echo "Email rejected by pattern: " . $result['matched_pattern'];
    echo "Reason: " . $result['errors'][0];
}
```

**Pattern Status Values:**

- `passed` - Email passed all pattern checks
- `rejected` - Email matched an invalid pattern (fast rejection)
- `warning` - Email matched a strict pattern (if strict mode enabled)

**Common Invalid Patterns Detected:**

- Missing @ symbol
- Multiple @ symbols
- Multiple consecutive dots
- Starts/ends with dots or @
- Contains spaces or invalid characters
- Empty local/domain parts
- Emails that are too long

### Disposable Email Detection

The library includes an automatic update system for disposable email domains:

#### Manual Update

```bash
php src/Scripts/update-disposable-domains.php
```

#### Automatic Update (Cron Job)

```bash
# Add to crontab (run daily at 2 AM)
0 2 * * * /path/to/your/project/src/Scripts/auto-update-disposable-domains.sh
```

#### Monitoring Disposable Domains

```php
use KalimeroMK\EmailCheck\Detectors\DisposableEmailDetector;

$detector = new DisposableEmailDetector();
$metadata = $detector->getDomainsMetadata();

echo "Source: " . $metadata['source'] . "\n";
echo "Total domains: " . $metadata['total_domains'] . "\n";
echo "Last updated: " . ($metadata['last_updated'] ?? 'N/A') . "\n";
```

### DNS Cache Configuration

The `CachedDnsValidator` provides advanced caching capabilities:

#### Cache Drivers

**File Cache (Default):**

```php
$validator = new EmailValidator([
    'dns_cache_driver' => 'file',
    'dns_cache_ttl' => 3600, // 1 hour
]);
```

**Redis Cache:**

```php
$validator = new EmailValidator([
    'dns_cache_driver' => 'redis',
    'dns_cache_ttl' => 7200, // 2 hours
    'redis_host' => '127.0.0.1',
    'redis_port' => 6379,
]);
```

#### Cache Telemetry Monitoring

```php
use KalimeroMK\EmailCheck\Validators\CachedDnsValidator;

$cachedValidator = new CachedDnsValidator();

// Perform some validations
$cachedValidator->validateDomain('example.com');
$cachedValidator->validateDomain('google.com');
$cachedValidator->validateDomain('example.com'); // This should be a cache hit

// Get telemetry data
$telemetry = $cachedValidator->getTelemetry();

echo "Cache Hit Rate: " . $telemetry['hit_rate'] . "%\n";
echo "Total Requests: " . $telemetry['total_requests'] . "\n";
echo "Cache Hits: " . $telemetry['hits'] . "\n";
echo "Cache Misses: " . $telemetry['misses'] . "\n";
```

### Mass Email Validation

For processing millions of emails efficiently, use the mass validation system:

#### Basic Mass Validation

```bash
# Process a large email list (optimized for 40-core server)
php src/Scripts/mass-email-validator.php emails.json --batch-size=5000 --max-processes=40
```

#### Performance Configuration

```bash
# Optimized for high-performance servers (40+ cores, 128GB+ RAM)
php src/Scripts/mass-email-validator.php emails.json \
  --batch-size=5000 \
  --max-processes=40 \
  --memory-limit=1GB

# Ultra-fast mode for maximum performance (80 threads, 2GB per process)
php src/Scripts/mass-email-validator.php emails.json \
  --aggressive-mode \
  --batch-size=10000 \
  --max-processes=80 \
  --memory-limit=2GB
```

#### Monitoring Progress

```bash
# Monitor validation progress in real-time
php src/Scripts/monitor-validation.php src/data/mass_validation_*/progress.json
```

#### Performance Statistics

Based on testing with real email data on high-performance servers:

**Standard Mode (40 cores, 1GB per process):**

- **Processing Speed:** 8,000-12,000 emails/second
- **Memory Usage:** ~1GB per process
- **CPU Utilization:** 100% (all 40 cores)
- **Estimated Time:** ~15-20 minutes for 9 million emails

**Aggressive Mode (80 threads, 2GB per process):**

- **Processing Speed:** 15,000-25,000 emails/second
- **Memory Usage:** ~2GB per process
- **CPU Utilization:** 100% (all 80 threads)
- **Estimated Time:** ~8-12 minutes for 9 million emails

#### Output Files

The mass validator generates:

- `valid_emails.json` - All valid email addresses
- `invalid_emails.json` - All invalid email addresses
- `statistics.json` - Detailed performance metrics
- `progress.json` - Real-time progress tracking

#### Example Output

```json
{
  "summary": {
    "total_emails": 9000000,
    "processed_emails": 9000000,
    "valid_emails": 8991000,
    "invalid_emails": 9000,
    "validation_rate": 99.9
  },
  "performance": {
    "total_time_seconds": 720,
    "emails_per_second": 12500,
    "emails_per_hour": 45000000,
    "cpu_cores_used": 40,
    "memory_usage_gb": 40
  }
}
```

### Domain Suggestions

If the basic validation indicates that the domain is invalid, you can use a helper function to offer the user a correction suggestion:

```php
$userEmail = 'test@gmal.com'; // Email with a typo
$validator = new EmailValidator();
$result = $validator->validate($userEmail);

if (!$result['domain_valid']) {
    // If the domain is invalid, try to find a suggestion
    $suggestion = suggestDomainCorrection($userEmail);

    if ($suggestion) {
        echo "Did you mean: " . $suggestion . "?";
        // Output: Did you mean: test@gmail.com?
    }
}
```

### SMTP Mailbox Check

With `check_smtp` enabled, the package asks the domain's mail server whether it accepts the address. No message is sent and no paid service is used.

Mail servers answer only an IP address they trust. If the results are `ip_blocked`, see [Setting Up a Server for the SMTP Check](#setting-up-a-server-for-the-smtp-check).

```php
$validator = new EmailValidator([
    'check_smtp' => true,
    'smtp_helo_host' => 'verify.yourdomain.com',
    'smtp_from_email' => 'verify@yourdomain.com',
]);
```

| `smtp_status_code`                                      | `smtp_valid` | Meaning                                                           |
| :------------------------------------------------------ | :----------- | :---------------------------------------------------------------- |
| `success`                                               | `true`       | The server accepts this address and rejects a made-up one         |
| `mailbox_not_found`, `mailbox_disabled`                 | `false`      | The server rejects this mailbox, so `is_valid` is `false`         |
| `mailbox_full`                                          | `null`       | The mailbox exists but is full                                    |
| `greylisted`                                            | `null`       | The server asks to try again later; `retry_after` says when       |
| `catch_all`                                             | `null`       | The domain accepts any address, so the mailbox is not confirmed   |
| `ip_blocked`                                            | `null`       | The server refuses your IP address (blocklist, missing PTR, HELO) |
| `server_error`, `connection_failure`, `unknown`         | `null`       | Temporary or unclear reply; try again later                       |

After a mail provider refuses your IP address, the same validator instance does not contact it again. Set `smtp_check_catch_all` to `false` to skip the catch-all check; `success` then also covers catch-all domains.

Some servers hold back the reply for an unknown recipient for several seconds. If the catch-all check gets no answer within `smtp_timeout`, the address is reported as `unknown`, so keep the timeout at 10 seconds or more.

A greylisted address is not asked again by default. Set `smtp_greylist_retries` to repeat the check in the same call after `smtp_greylist_retry_delay` seconds, or check the address again yourself after `retry_after` seconds.

### Setting Up a Server for the SMTP Check

The SMTP check gives an answer only when the mail server accepts a connection from your IP address. Home, office and most cloud addresses are refused: they are on a blocklist such as Spamhaus PBL, or they have no PTR record. In the result this shows as `smtp_status_code` `ip_blocked`.

You need one server with a clean address. The package does not have to run on it. It can stay on your own machine and send only the SMTP session through that server.

#### What the server needs

| Requirement               | Why                                                                 |
| :------------------------ | :------------------------------------------------------------------ |
| Static public IPv4        | The PTR record and the reputation belong to this address            |
| Outbound port 25 open     | Mail servers accept mail for their domains only on port 25          |
| Address on no blocklist   | A listed address is refused before the mailbox is asked about       |
| PTR record you can set    | Mail servers refuse an address without a matching reverse DNS name  |
| SSH access                | The SSH connection is the proxy, nothing else is installed          |

The smallest VPS is enough, because it only forwards connections. Many providers close outbound port 25 on new accounts and open it on request, so check their policy before you order. A VPN does not work: VPN providers block port 25 and their addresses are shared and listed.

You also need a domain whose DNS you can edit. The examples use `yourdomain.com`, the host name `verify.yourdomain.com` and the server address `203.0.113.5`.

#### 1. Check the address before anything else

On the server:

```bash
# Outbound port 25: must print "succeeded" or "open"
nc -vz gmail-smtp-in.l.google.com 25

# Blocklist: must print nothing. Write the address backwards: 203.0.113.5 becomes 5.113.0.203
dig +short 5.113.0.203.zen.spamhaus.org
```

If port 25 is closed, ask the provider to open it. If the blocklist query prints an address such as `127.0.0.4`, the IP is listed: release it and take another one. Run the query on the server or through your provider's resolver, because Spamhaus does not answer public resolvers such as `8.8.8.8`.

#### 2. Set the DNS records

| Where                          | Record                                           |
| :----------------------------- | :----------------------------------------------- |
| Your DNS                       | `verify.yourdomain.com.  A  203.0.113.5`         |
| Server provider's panel (rDNS) | `203.0.113.5  PTR  verify.yourdomain.com`        |
| Your DNS                       | `yourdomain.com.  MX  10 <your mail server>`     |
| Your DNS                       | `yourdomain.com.  TXT  "v=spf1 ip4:203.0.113.5 ~all"` (add `ip4:203.0.113.5` to an SPF record you already have) |

The A and PTR records must name each other. Check both directions:

```bash
dig +short verify.yourdomain.com      # 203.0.113.5
dig +short -x 203.0.113.5             # verify.yourdomain.com.
```

The MX record is for the address in `smtp_from_email`. Mail servers reject a sender on a domain that cannot receive mail. Without `smtp_from_email` the package uses the null sender `<>`, which some servers also refuse.

#### 3. Open the tunnel

On the machine where the package runs:

```bash
ssh -N -D 127.0.0.1:1080 user@verify.yourdomain.com
```

This opens a SOCKS5 proxy on port 1080 of your own machine. It works for as long as the command runs. To have it reconnect by itself, install `autossh` and run:

```bash
autossh -M 0 -f -N -D 127.0.0.1:1080 \
    -o ServerAliveInterval=30 -o ServerAliveCountMax=3 -o ExitOnForwardFailure=yes \
    user@verify.yourdomain.com
```

Check that traffic leaves from the server:

```bash
curl --socks5-hostname 127.0.0.1:1080 https://api.ipify.org   # 203.0.113.5
```

#### 4. Configure the package

```php
$validator = new EmailValidator([
    'check_smtp' => true,
    'smtp_proxy' => 'socks5://127.0.0.1:1080',
    'smtp_helo_host' => 'verify.yourdomain.com', // the PTR name of the server, not of this machine
    'smtp_from_email' => 'verify@yourdomain.com',
]);
```

Or in `.env`:

```env
CHECK_SMTP=true
SMTP_PROXY=socks5://127.0.0.1:1080
SMTP_HELO_HOST=verify.yourdomain.com
SMTP_FROM_EMAIL=verify@yourdomain.com
```

`socks5://user:password@host:port` is accepted for a proxy that asks for a login. If the package runs on the server itself, leave `smtp_proxy` out and set only `smtp_helo_host` and `smtp_from_email`.

#### 5. Test it

```php
$result = $validator->validate('someone@gmail.com');

echo $result['status'], ' ', $result['smtp_status_code'], PHP_EOL;
echo $result['smtp_response'], PHP_EOL;
```

| `smtp_status_code`   | What it tells you about the setup                                                         |
| :------------------- | :---------------------------------------------------------------------------------------- |
| `success`, `catch_all`, `mailbox_not_found` | The setup works                                                    |
| `ip_blocked`         | The reply in `smtp_response` names the reason: a blocklist, the PTR record or the EHLO name |
| `connection_failure` | The tunnel is down, or port 25 is closed on the server                                    |
| `greylisted`         | The setup works, check the address again after `retry_after` seconds                      |

#### Keeping the address clean

- Check a few addresses per provider at a time. `SMTPValidator::validateBatch()` pauses `rate_limit_delay` seconds after every `max_connections` checks and stops after `max_checks`.
- A new address that asks one provider about hundreds of mailboxes in a row gets blocked. Start with small lists and raise the volume over days.
- After `ip_blocked` from a provider, the same validator instance does not contact that provider again. Find the reason in `smtp_response` before you run the list again.
- Read the acceptable use policy of the server provider. Some forbid bulk address verification.
- Domains that accept any address (`catch_all`) stay unconfirmed with any setup.

#### Measuring the result

To measure the checks against a list verified by UseBouncer, save its response objects as a JSON list in `output/bouncer-responses.json` and run:

```bash
php src/Scripts/compare-with-reference.php --helo=mail.yourdomain.com
```

Add `--proxy=socks5://127.0.0.1:1080 --from=verify@yourdomain.com` to run it through the tunnel. The output counts the addresses per `smtp_status_code`, so it shows how many are still `ip_blocked`.

### Mailbox Verification with UseBouncer

[UseBouncer](https://www.usebouncer.com) checks whether a mailbox exists from its own servers. Use it when the built-in SMTP check fails because your IP address has no PTR record, is on a blocklist, or cannot use port 25.

You need an API key. Requests use paid credits, and every checked address is sent to UseBouncer, so make sure your privacy policy allows that.

```php
use KalimeroMK\EmailCheck\EmailValidator;

$validator = new EmailValidator([
    'check_usebouncer' => true,
    'usebouncer_api_key' => getenv('USEBOUNCER_API_KEY'),
]);

$result = $validator->validate('user@example.com');

$result['is_valid'];          // false only if UseBouncer reports the address as undeliverable
$result['smtp_valid'];        // true, false, or null when the mailbox could not be confirmed
$result['usebouncer_checks']; // full UseBouncer result: status, reason, score, catch_all, ...
```

`EmailValidator` calls UseBouncer only after the format, pattern and DNS checks pass, so those rejections cost no credits. If `check_smtp` is also enabled, a UseBouncer verdict replaces the local SMTP result.

| UseBouncer status       | `is_valid` | `smtp_valid` | `smtp_status_code`                                         |
| :---------------------- | :--------- | :----------- | :--------------------------------------------------------- |
| `deliverable`           | `true`     | `true`       | `success` or `catch_all`                                   |
| `risky`                 | `true`     | `null`       | `catch_all`, `mailbox_full`, `disposable` or `risky`       |
| `undeliverable`         | `false`    | `false`      | `mailbox_not_found`, `mailbox_disabled`, `no_mx_records` or `invalid_format` |
| `unknown`               | `true`     | `null`       | `probe_inconclusive`                                       |
| API error or no API key | `true`     | `null`       | `api_error`, `connection_failure`, `provider_blocked` or `not_configured` |

The table shows the `EmailValidator` result when `check_smtp` is off. For `risky`, `unknown` and errors, the reason is in `warnings`.

To check a list in parallel, call the provider directly. Here `is_valid` is `null` when there is no verdict:

```php
use KalimeroMK\EmailCheck\Validators\UseBouncerApiValidator;

$bouncer = new UseBouncerApiValidator([
    'api_key' => getenv('USEBOUNCER_API_KEY'),
    'timeout' => 10,       // Seconds UseBouncer may spend on one address
    'concurrency' => 5,    // Parallel requests
    'pause_seconds' => 60, // Pause after HTTP 401, 402, 403 or 429
]);

$results = $bouncer->validateBatch(['first@example.com', 'second@example.com']);
```

After HTTP 401, 402 (no credits), 403 or 429, no more requests are sent until the pause ends. The remaining addresses get `provider_blocked` and can be checked again later.

## ⚙️ Configuration

### Environment Variables (.env)

Copy the `env.example` file to `.env` and configure your settings:

```bash
cp env.example .env
```

#### DNS Cache Configuration

```env
EMAIL_DNS_CACHE_TTL=3600     # Cache TTL in seconds (default: 3600 = 1 hour)
EMAIL_DNS_CACHE_DRIVER=file  # Cache driver: 'file', 'redis', 'array', 'null' (fallback: 'array')
```

#### Redis Configuration (used when EMAIL_DNS_CACHE_DRIVER=redis)

```env
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

#### SMTP Validation Settings

```env
CHECK_SMTP=false                    # Enable SMTP validation (disabled by default)
SMTP_TIMEOUT=10                     # SMTP connection timeout in seconds
SMTP_HELO_HOST=mail.yourdomain.com  # Hostname sent in EHLO; defaults to this machine's FQDN
SMTP_FROM_EMAIL=verify@yourdomain.com # MAIL FROM address; leave unset to use the null sender <>
SMTP_PROXY=socks5://127.0.0.1:1080  # Send the SMTP check through a SOCKS5 proxy
SMTP_GREYLIST_RETRIES=0             # Times a greylisted address is asked again in the same call
SMTP_GREYLIST_RETRY_DELAY=60        # Seconds to wait before asking a greylisted address again
```

#### Pattern Filtering Configuration

```env
ENABLE_PATTERN_FILTERING=true        # Enable fast pattern-based rejection
PATTERN_STRICT_MODE=false            # Enable strict pattern validation
```

#### UseBouncer Settings

```env
CHECK_USEBOUNCER=false
USEBOUNCER_API_KEY=
USEBOUNCER_TIMEOUT=10
```

In `.env`, a `#` after a space starts a comment. Put a value that contains ` #` in quotes. The loader reads the `.env` file in the package's own directory. In an application that installs the package with Composer, pass the settings to the constructor instead.

### Programmatic Configuration

The `EmailValidator` accepts configuration options:

```php
$validator = new EmailValidator([
    'check_mx' => true,                // Check MX records
    'check_a' => true,                 // Check A records as fallback
    'check_spf' => false,              // Check SPF records
    'check_dmarc' => false,            // Check DMARC records
    'use_advanced_validation' => true, // Enable advanced validation
    'enable_pattern_filtering' => true, // Enable pattern filtering
    'pattern_strict_mode' => false,    // Enable strict pattern validation
    'check_smtp' => false,             // Enable SMTP validation
    'smtp_timeout' => 10,              // SMTP timeout
    'smtp_helo_host' => 'mail.yourdomain.com',    // Hostname sent in EHLO (default: this machine's FQDN)
    'smtp_from_email' => 'verify@yourdomain.com', // MAIL FROM address (default: null sender <>)
    'smtp_proxy' => null,              // SOCKS5 proxy for the SMTP check, e.g. 'socks5://127.0.0.1:1080'
    'smtp_check_catch_all' => true,    // Detect domains that accept any address
    'smtp_greylist_retries' => 0,      // Times a greylisted address is asked again in the same call
    'smtp_greylist_retry_delay' => 60, // Seconds to wait before asking a greylisted address again
    'check_usebouncer' => false,       // Enable UseBouncer mailbox verification
    'usebouncer_api_key' => null,      // UseBouncer API key
    'usebouncer_timeout' => 10,        // Seconds UseBouncer may spend on one address
]);
```

## 🧪 Testing

The package includes comprehensive test coverage with PHPUnit:

```bash
# Run all tests
./vendor/bin/phpunit

# Run specific test suites
./vendor/bin/phpunit tests/EmailValidatorTest.php
./vendor/bin/phpunit tests/DNSValidatorTest.php
./vendor/bin/phpunit tests/CachedDnsValidatorTest.php
./vendor/bin/phpunit tests/DomainSuggestionTest.php
./vendor/bin/phpunit tests/DisposableEmailDetectorTest.php
```

**Test Coverage:**

- **150+ tests** with **500+ assertions**
- Email validation (basic and edge cases)
- DNS validation and caching
- Domain suggestion functionality
- Disposable email detection
- Pattern filtering (fast rejection of invalid emails)
- SMTP validation (enabled/disabled states)
- Data source configuration (.env file reading)
- Helper functions
- Error handling and edge cases

## 📚 API Reference

### EmailValidator Class

#### Constructor

```php
public function __construct(array $config = [])
```

#### Methods

```php
public function validate(string $email): array
public function validateBulk(array $emails): array
public function getConfig(): array
public function setConfig(array $config): void
```

### UseBouncerApiValidator Class

#### Methods

```php
public function validate(string $email): array
public function validateBatch(array $emails): array
public function isPaused(): bool
```

### DisposableEmailDetector Class

#### Methods

```php
public function isDisposable(string $email): bool
public function isDisposableDomain(string $domain): bool
public function getDisposableDomains(): array
public function getDomainsMetadata(): array
public function hasExternalData(): bool
public function getDataFilePath(): string
```

### CachedDnsValidator Class

#### Methods

```php
public function validateDomain(string $domain): array
public function checkMXRecords(string $domain): array
public function checkARecords(string $domain): array
public function getCacheStats(): array
public function getTelemetry(): array
public function resetTelemetry(): void
public function clearCache(): bool
```

## 🤝 Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

## 📄 License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

---

**Made with ❤️ by [KalimeroMK](https://github.com/KalimeroMK)**
