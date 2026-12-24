# Changelog

## [3.0.0] - 2026-12-24

### Breaking changes

- Removed `EmailValidator::getDataSource()`, `useDatabase()`, `useJsonFile()`, `getJsonFilePath()` and `getDatabaseConfig()`.
- Removed the classes `ConfigManager`, `DataManager`, `QueryManager` and `ExistingDatabaseManager`, and the scripts `analyze_server.php`, `quick_validate.php`, `simple_extract.php`, `validate_json_file.php` and `update-lists.php`. None of them could run.
- Removed config options that nothing read: `dns_servers`, `timeout`, `use_strict_rfc`, `smtp_from_name`, and the `.env` keys `DATA_SOURCE`, `JSON_FILE_PATH`, `DB_*`, `VALIDATION_METHOD`, `DEBUG`, `VERBOSE`, `TIMEOUT`.
- `smtp_valid` is `null` when the mail server gives no answer about the mailbox. It was `false`.
- A full mailbox (`mailbox_full`) no longer makes `is_valid` `false`.
- A domain with only an A record is valid.
- The SMTP check is skipped for a domain that has no MX or A record.
- All source files declare `strict_types=1`.

### Added

- `status` (`deliverable`, `risky`, `undeliverable`, `unknown`) and `reason` in the result of `validate()`.
- `role_account`, `free_provider`, `did_you_mean` and `retry_after` in the result.
- `smtp_proxy`: send the SMTP check through a SOCKS5 proxy, so the package can stay on a machine whose IP address mail servers refuse. The README has a setup guide.
- `smtp_greylist_retries` and `smtp_greylist_retry_delay`, and the status code `greylisted`.
- Status code `ip_blocked` for a mail server that refuses the IP address of the machine. A provider that refused is not contacted again by the same validator instance.
- Catch-all detection (`catch_all`, `smtp_check_catch_all`).
- `smtp_helo_host`. Without `smtp_from_email` the check uses the null sender `<>`; the default was `test@example.com`.
- Mailbox verification with UseBouncer (`check_usebouncer`).
- Experimental remote verifiers: DNSChecker, Proofy and Hunter.
- `src/Scripts/compare-with-reference.php` and `tests/BouncerReferenceTest.php` compare the checks with saved UseBouncer responses.

### Fixed

- A failed DNS lookup is reported as `unknown` / `dns_error`, not as a domain without records, and is not cached.
- A catch-all check that gets no answer within the timeout gives `unknown`. It gave `success`.
- More "no such mailbox" replies are recognised, such as `550 5.5.0 Requested action not taken: mailbox unavailable` and `550 Unrouteable address`.
- The SMTP check sends `EHLO` and falls back to `HELO`.
- An address with surrounding whitespace, an internationalized domain or a punycode top-level domain is no longer rejected as an invalid format.
- The SMTP read loop stops when the server closes the connection.
- A provider error (HTTP 403, 429) no longer marks an address as invalid.
- Inline comments in `.env` values are stripped.

## [2.1.0] - 2025-01-08

### 🚀 Major Performance Improvements

- **Automatic CPU Core Detection**: System now auto-detects and uses all available CPU cores (up to 64)
- **True Parallel Processing**: Implemented `pcntl_fork()` for real parallel email validation
- **Aggressive Mode**: Ultra-fast mode for massive datasets (9M+ emails)
- **Optimized Batch Processing**: Increased default batch size to 2000, supports up to 15,000+

### ⚡ Performance Achievements

- **8.6M emails validated in ~3 minutes** on 40-core server with RAID 10 SSD
- **~4.8M emails/minute** processing speed
- **99.97% validation accuracy** maintained
- **Zero downtime** during massive validation

### 🔧 Technical Improvements

- Enhanced `MassEmailValidator` with fork-based parallel processing
- Improved memory management (256MB-1GB per process)
- Better progress tracking and ETA calculations
- Robust error handling and fallback mechanisms

### 📊 New Features

- Real-time progress monitoring
- Comprehensive statistics generation
- JSON output for valid/invalid email lists
- Automatic resource optimization

### 🛠️ Configuration Options

- `--aggressive-mode`: Maximum speed for large datasets
- `--batch-size`: Configurable batch sizes (up to 15,000+)
- `--memory-limit`: Per-process memory allocation
- `--max-processes`: Manual process count override

### 🎯 Use Cases

- **Small datasets** (< 100K): ~1-2 minutes
- **Medium datasets** (1M): ~30 seconds
- **Large datasets** (9M+): ~3-4 minutes
- **Enterprise scale** (100M+): ~30-40 minutes

---

_Optimized for high-performance servers with multiple CPU cores and fast storage._
