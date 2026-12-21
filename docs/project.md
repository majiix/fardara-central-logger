# Fardara Central Logger - Project Documentation

## 1. Overview
Fardara Central Logger is a standalone WordPress plugin that serves as a centralized, high-performance logging backend for a suite of WordPress plugins (10+ plugins). It provides persistent MySQL storage in a custom indexed table, severity thresholding, category-level toggling, per-plugin override rules, automated PII scrubbing, transient-based rate limiting, scheduled log rotation, and an admin dashboard with CSV/JSON export capabilities.

## 2. Tech Stack & Dependencies
- **Language**: PHP 8.1+ (strict types enabled)
- **Framework**: WordPress 6.0+
- **Database**: MySQL / MariaDB (custom table `_central_logger_logs` managed via `dbDelta()`)
- **Frontend / Admin**: WordPress Core UI, Admin CSS, Vanilla JavaScript (jQuery-dependent for WP admin compatibility)
- **Development Toolchain**: PHPStan Level 8 (`phpstan/phpstan`, `szepeviktor/phpstan-wordpress`)
- **External Dependencies**: Zero runtime third-party packages (zero runtime overhead)

## 3. Architecture & Key Components
- **`fardara-central-logger.php`**: Plugin header, bootstrap, constants, activation/deactivation hooks.
- **`readme.txt`**: Official WordPress.org formatted repository documentation and headers.
- **`developers.txt`**: Technical developer and AI agent integration manual with copy-paste patterns and reference tables.
- **`composer.json` & `phpstan.neon`**: Static analysis and quality tooling configuration.
- **`includes/class-autoloader.php`**: Autoloader for the `CentralLogger\` namespace.
- **`includes/class-log-level.php`**: Severity hierarchy and threshold comparison (`debug`, `info`, `warning`, `error`, `critical`, `disabled`).
- **`includes/class-log-category.php`**: Registry and metadata for 8 standard categories (`system`, `admin`, `user_action`, `guest_action`, `auth`, `security`, `integration`, `performance`).
- **`includes/class-installer.php`**: Database table installer with indexes on `timestamp`, `source_plugin`, `level`, `category`, and `user_id`.
- **`includes/class-privacy.php`**: Context scrubber for IPv4/IPv6 masking, email anonymization, and sensitive credential key redaction.
- **`includes/class-rate-limiter.php`**: In-memory sliding window rate limiter with deferred transient synchronization on request shutdown.
- **`includes/class-log-manager.php`**: Core engine with in-memory log buffering, auto-flush thresholds, and single multi-row bulk insert on request shutdown.
- **`includes/class-cron-handler.php`**: Scheduled daily log rotation, batch pruning, and cache invalidation.
- **`includes/class-exporter.php`**: Streaming CSV and JSON exporter supporting all list table filters.
- **`includes/class-github-updater.php`**: Native GitHub updater engine for manual updates from the public repository main branch.
- **`includes/class-logger.php`**: PSR-3 style object-oriented logger scoped to individual plugin slugs.
- **`includes/api.php`**: Procedural global API helpers (`central_logger_log()`, `central_logger_should_log()`).
- **`includes/Admin/class-admin-controller.php`**: Admin menu router under Tools (`tools.php?page=central-logger`), modal viewer, and action dispatcher.
- **`includes/Admin/class-log-list-table.php`**: Custom `WP_List_Table` implementation with transient-cached distinct plugin filters and batch user cache priming.
- **`includes/Admin/class-settings.php`**: Settings API handler and per-plugin overrides manager.
- **`includes/Integrations/class-automate-woo.php`**: Built-in AutomateWoo compatibility bootstrap and settings change tracker (`automatewoo` slug).
- **`includes/Integrations/class-automate-woo-action-tracker.php`**: Tracks AutomateWoo Manual Workflow Runner REST batches, Queue Run Now, Log Re-run, and Tools executions.
- **`includes/Integrations/class-automate-woo-workflow-tracker.php`**: Request-deduplicated `aw_workflow` lifecycle tracker with pre/post diffing for create, edit, status toggle, duplicate, trash, restore, and permanent delete.
- **`includes/Integrations/class-automate-woo-sms.php`**: Built-in AutomateWoo SMS compatibility module (`automatewoo-sms` slug) logging user-configurable settings changes while ignoring internal cron/idempotency options.
- **`uninstall.php`**: Cleanup handler on plugin deletion.

## 4. Current Features
1. **Public API**:
   - `central_logger_log($source_plugin, $level, $message, $context = [], $category = 'system'): bool`
   - `central_logger_should_log($source_plugin, $level, $category = 'system'): bool`
   - `new \CentralLogger\Logger(string $sourcePlugin, string $defaultCategory = 'system')`
2. **High-Throughput Performance Engine**:
   - Non-blocking in-memory log buffering during request execution.
   - Single multi-row bulk `INSERT` query executed on `shutdown` hook.
   - Request-level in-memory rate limit tracking with deferred `wp_options` transient synchronization.
   - Cached distinct plugin dropdowns in admin dashboard to prevent table/index scan overhead on large datasets.
3. **Server-Side Scope Enforcement**:
   - Severity thresholds (`debug`, `info`, `warning`, `error`, `critical`, `disabled`).
   - Category toggling across 8 standard categories.
   - Per-plugin override rules.
4. **Data Security & Privacy**:
   - Automatic masking of IPs, emails, credit cards, and sensitive context keys.
5. **Flood Protection**:
   - Rate limiting per source plugin with summary warning entries for suppressed logs.
6. **Log Rotation**:
   - Automated daily WP-Cron pruning with configurable global retention period and per-plugin retention overrides (inherit global, indefinite `0`, or custom day count per plugin slug).
7. **Admin Dashboard**:
   - Filter by source plugin, severity level, category, date range, and free-text search.
   - Modal drawer to inspect and copy structured JSON context.
   - Direct CSV and JSON exports.
8. **Native GitHub Updater**:
   - Manual one-click update directly from the public GitHub repository (`main` branch) from the settings page or plugins list.
9. **AutomateWoo & AutomateWoo SMS Built-in Compatibility**:
   - Auto-activates when AutomateWoo or AutomateWoo SMS is active (tunable via Per-Plugin Overrides using slugs `automatewoo` and `automatewoo-sms`).
   - Audits AutomateWoo settings changes, workflow CRUD/status/duplication/trash/delete lifecycle, admin manual workflow runs (Manual Workflow Runner, Queue Run Now, Log Re-run), and AutomateWoo Tools execution while excluding automated AutomateWoo workflow logs.
   - Audits AutomateWoo SMS settings changes (Lunar Calendar day offset, TSMS credentials with forced password redaction, GitHub updater branch) while ignoring daily cron state options.

## 5. Verification Commands
Run automated tests locally via CLI:
```bash
rtk php tests/test-central-logger.php
```
