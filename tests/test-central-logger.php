<?php
/**
 * Automated CLI Test Suite for Central Logger.
 *
 * phpcs:ignoreFile
 */

declare(strict_types=1);

// Define WordPress constants for CLI test environment
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/../');
}
if (!defined('CENTRAL_LOGGER_PATH')) {
    define('CENTRAL_LOGGER_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
if (!defined('CENTRAL_LOGGER_VERSION')) {
    define('CENTRAL_LOGGER_VERSION', '1.2.1');
}
if (!defined('CENTRAL_LOGGER_URL')) {
    define('CENTRAL_LOGGER_URL', 'https://example.com/wp-content/plugins/fardara-central-logger/');
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

// Mock WordPress functions if running outside a full WP runtime
if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string {
        return $text;
    }
}
if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string {
        return $text;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key(string $key): string {
        $key = strtolower($key);
        return (string) preg_replace('/[^a-z0-9_\-]/', '', $key);
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string {
        return trim((string) preg_replace('@<[^>]*?>@', '', $str));
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash(mixed $value): mixed {
        return is_string($value) ? stripslashes($value) : $value;
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $options = 0): string|false {
        return json_encode($data, $options);
    }
}

// In-memory options and transients storage for tests
$GLOBALS['mock_options'] = [];
$GLOBALS['mock_transients'] = [];

if (!function_exists('get_option')) {
    function get_option(string $option, mixed $default = false): mixed {
        return $GLOBALS['mock_options'][$option] ?? $default;
    }
}
if (!function_exists('update_option')) {
    function update_option(string $option, mixed $value): bool {
        $GLOBALS['mock_options'][$option] = $value;
        return true;
    }
}
if (!function_exists('delete_option')) {
    function delete_option(string $option): bool {
        unset($GLOBALS['mock_options'][$option]);
        return true;
    }
}
if (!function_exists('get_transient')) {
    function get_transient(string $transient): mixed {
        return $GLOBALS['mock_transients'][$transient] ?? false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient(string $transient, mixed $value, int $expiration = 0): bool {
        $GLOBALS['mock_transients'][$transient] = $value;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient(string $transient): bool {
        unset($GLOBALS['mock_transients'][$transient]);
        return true;
    }
}

// Require plugin files
require_once CENTRAL_LOGGER_PATH . 'includes/class-autoloader.php';
\CentralLogger\Autoloader::register();
require_once CENTRAL_LOGGER_PATH . 'includes/api.php';

use CentralLogger\LogCategory;
use CentralLogger\LogLevel;
use CentralLogger\LogManager;
use CentralLogger\Logger;
use CentralLogger\Privacy;
use CentralLogger\RateLimiter;

$passed = 0;
$failed = 0;

function assertTest(string $description, bool $condition): void {
    global $passed, $failed;
    if ($condition) {
        echo " [PASS] " . $description . PHP_EOL;
        $passed++;
    } else {
        echo " [FAIL] " . $description . PHP_EOL;
        $failed++;
    }
}

echo PHP_EOL . "=== Running Central Logger Test Suite ===" . PHP_EOL . PHP_EOL;

// 1. Test LogLevel threshold logic
assertTest('LogLevel weights: critical > error > warning > info > debug', 
    LogLevel::getWeight(LogLevel::CRITICAL) > LogLevel::getWeight(LogLevel::ERROR) &&
    LogLevel::getWeight(LogLevel::ERROR) > LogLevel::getWeight(LogLevel::WARNING) &&
    LogLevel::getWeight(LogLevel::WARNING) > LogLevel::getWeight(LogLevel::INFO) &&
    LogLevel::getWeight(LogLevel::INFO) > LogLevel::getWeight(LogLevel::DEBUG)
);

assertTest('LogLevel meetsThreshold: error meets warning threshold', LogLevel::meetsThreshold(LogLevel::ERROR, LogLevel::WARNING));
assertTest('LogLevel meetsThreshold: debug does not meet warning threshold', !LogLevel::meetsThreshold(LogLevel::DEBUG, LogLevel::WARNING));
assertTest('LogLevel meetsThreshold: nothing meets disabled threshold', !LogLevel::meetsThreshold(LogLevel::CRITICAL, LogLevel::DISABLED));

// 2. Test LogCategory normalization
assertTest('LogCategory normalize: valid category', LogCategory::normalize('auth') === 'auth');
assertTest('LogCategory normalize: invalid fallback to system', LogCategory::normalize('unknown_cat') === 'system');

// 3. Test Privacy / PII Sanitizer
$testContext = [
    'user_email' => 'developer.test@example.com',
    'client_ip' => '192.168.1.150',
    'password' => 'SuperSecret123!',
    'api_token' => 'xyz-token-abc',
    'nested' => [
        'credit_card' => '4111 2222 3333 4444',
        'auth_bearer' => 'Bearer eyJhbGciOi...',
        'safe_data' => 'regular string',
    ],
];

$scrubbed = Privacy::scrub($testContext);
assertTest('Privacy: sensitive password redacted', $scrubbed['password'] === '[REDACTED]');
assertTest('Privacy: sensitive api_token redacted', $scrubbed['api_token'] === '[REDACTED]');
assertTest('Privacy: email address masked', $scrubbed['user_email'] === 'd***t@example.com');
assertTest('Privacy: IPv4 address masked', $scrubbed['client_ip'] === '192.168.1.0');
assertTest('Privacy: credit card in nested array redacted', $scrubbed['nested']['credit_card'] === '[CARD_REDACTED]');
assertTest('Privacy: nested sensitive auth key redacted', $scrubbed['nested']['auth_bearer'] === '[REDACTED]');
assertTest('Privacy: safe data preserved', $scrubbed['nested']['safe_data'] === 'regular string');

// 4. Test RateLimiter
$GLOBALS['mock_transients'] = [];
$rateRes1 = RateLimiter::check('plugin-a', 2);
$rateRes2 = RateLimiter::check('plugin-a', 2);
$rateRes3 = RateLimiter::check('plugin-a', 2);
assertTest('RateLimiter: 1st log allowed', $rateRes1['allowed'] === true);
assertTest('RateLimiter: 2nd log allowed', $rateRes2['allowed'] === true);
assertTest('RateLimiter: 3rd log suppressed when limit is 2', $rateRes3['allowed'] === false);

// 5. Test LogManager shouldLog with Global Settings and Plugin Overrides
$GLOBALS['mock_options'] = [];
LogManager::resetSettingsCache();

// Default settings: debug threshold, all categories enabled
assertTest('LogManager: default settings allows debug & system', LogManager::shouldLog('plugin-x', 'debug', 'system'));

// Change global settings: warning threshold, auth category disabled
update_option(LogManager::OPTION_KEY, [
    'threshold' => LogLevel::WARNING,
    'categories' => [
        LogCategory::SYSTEM => true,
        LogCategory::ADMIN => true,
        LogCategory::USER_ACTION => true,
        LogCategory::GUEST_ACTION => true,
        LogCategory::AUTH => false,
        LogCategory::SECURITY => true,
        LogCategory::INTEGRATION => true,
        LogCategory::PERFORMANCE => true,
    ],
    'overrides' => [
        'special-plugin' => [
            'threshold' => LogLevel::DEBUG,
            'categories' => [
                LogCategory::AUTH => true,
                LogCategory::SYSTEM => true,
            ],
        ],
    ],
]);
LogManager::resetSettingsCache();

assertTest('LogManager: info log rejected under warning threshold', !LogManager::shouldLog('plugin-x', 'info', 'system'));
assertTest('LogManager: error log accepted under warning threshold', LogManager::shouldLog('plugin-x', 'error', 'system'));
assertTest('LogManager: warning log in disabled auth category rejected', !LogManager::shouldLog('plugin-x', 'warning', 'auth'));

// Test per-plugin override on 'special-plugin'
assertTest('LogManager: special-plugin override allows debug level', LogManager::shouldLog('special-plugin', 'debug', 'system'));
assertTest('LogManager: special-plugin override allows auth category', LogManager::shouldLog('special-plugin', 'debug', 'auth'));

// 6. Test PSR-3 Logger class instance and Detection Helpers
assertTest('Detection helper: function_exists central_logger_log', function_exists('central_logger_log'));
assertTest('Detection helper: function_exists central_logger_should_log', function_exists('central_logger_should_log'));
assertTest('Detection helper: class_exists CentralLogger\Logger', class_exists(Logger::class));

$logger = new Logger('special-plugin', 'auth');
assertTest('Logger class: shouldLog honors plugin override', $logger->shouldLog('debug'));
assertTest('Global helper: central_logger_should_log honors plugin override', central_logger_should_log('special-plugin', 'debug', 'auth'));

// 7. Test Client IP Auto-Detection
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
assertTest('Client IP: detected from REMOTE_ADDR', LogManager::getClientIp() === '203.0.113.50');

$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.22';
assertTest('Client IP: Cloudflare header takes precedence', LogManager::getClientIp() === '198.51.100.22');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);

$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.1, 10.0.0.1';
assertTest('Client IP: X-Forwarded-For parsed first valid IP', LogManager::getClientIp() === '192.0.2.1');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
unset($_SERVER['REMOTE_ADDR']);

// 8. Test GithubUpdater
assertTest('GithubUpdater: class exists', class_exists(\CentralLogger\GithubUpdater::class));
assertTest('GithubUpdater: default branch is main', \CentralLogger\GithubUpdater::DEFAULT_BRANCH === 'main');
assertTest('GithubUpdater: default repo is public fardara-central-logger', str_contains(\CentralLogger\GithubUpdater::DEFAULT_REPO, 'fardara-central-logger'));

// 9. Test In-Memory Log Buffering
LogManager::clearBuffer();
RateLimiter::reset();
$GLOBALS['mock_options'] = [];
LogManager::resetSettingsCache();

assertTest('LogManager buffer: initial count is 0', LogManager::getBufferedCount() === 0);
LogManager::log('test-plugin', 'info', 'Buffered log message 1');
LogManager::log('test-plugin', 'warning', 'Buffered log message 2');
assertTest('LogManager buffer: holds 2 buffered logs in memory', LogManager::getBufferedCount() === 2);
LogManager::flushBuffer();
assertTest('LogManager buffer: emptied after flushBuffer', LogManager::getBufferedCount() === 0);

// 10. Test RateLimiter Deferred Transient Synchronization
RateLimiter::reset();
$GLOBALS['mock_transients'] = [];
RateLimiter::check('sync-test-plugin', 10);
RateLimiter::check('sync-test-plugin', 10);
// Transients should not be written synchronously to storage before sync
$pluginHash = substr(md5('sync-test-plugin'), 0, 12);
$minuteBucket = (int) intdiv(time(), 60);
$rateKey = 'cl_rate_' . $pluginHash . '_' . $minuteBucket;
assertTest('RateLimiter: transient storage not populated synchronously during request', !isset($GLOBALS['mock_transients'][$rateKey]));
RateLimiter::syncTransients();
assertTest('RateLimiter: transient synchronized on shutdown with count 2', ($GLOBALS['mock_transients'][$rateKey] ?? 0) === 2);

// 11+. Run AutomateWoo & AutomateWoo SMS integration test suite
require_once __DIR__ . '/test-automatewoo-integrations.php';

// 20. Per-Plugin Log Retention Overrides & CronHandler Pruning
$GLOBALS['mock_options'] = [];
$GLOBALS['mock_transients'] = ['cl_distinct_source_plugins' => ['automatewoo', 'other-plugin']];
LogManager::resetSettingsCache();

update_option(LogManager::OPTION_KEY, [
    'threshold' => LogLevel::DEBUG,
    'categories' => LogCategory::getDefaultCategoryFlags(),
    'retention_days' => 3,
    'overrides' => [
        'automatewoo' => [
            'threshold' => LogLevel::INFO,
            'categories' => LogCategory::getDefaultCategoryFlags(),
            'retention_days' => 30,
        ],
        'audit-forever' => [
            'threshold' => LogLevel::INFO,
            'categories' => LogCategory::getDefaultCategoryFlags(),
            'retention_days' => 0,
        ],
        'inherit-plugin' => [
            'threshold' => LogLevel::WARNING,
            'categories' => LogCategory::getDefaultCategoryFlags(),
            'retention_days' => null,
        ],
    ],
]);
LogManager::resetSettingsCache();

assertTest('Retention: plugin with custom override returns 30 days', LogManager::getPluginRetentionDays('automatewoo') === 30);
assertTest('Retention: plugin with 0 override returns 0 (indefinite)', LogManager::getPluginRetentionDays('audit-forever') === 0);
assertTest('Retention: plugin with null override inherits global 3 days', LogManager::getPluginRetentionDays('inherit-plugin') === 3);
assertTest('Retention: unlisted plugin inherits global 3 days', LogManager::getPluginRetentionDays('other-plugin') === 3);
assertTest('Retention: getRetentionOverrides returns only explicit overrides', LogManager::getRetentionOverrides() === ['automatewoo' => 30, 'audit-forever' => 0]);

// Test CronHandler::handleDailyPruning SQL queries via spy wpdb
$recordedDeletes = [];
$GLOBALS['wpdb'] = new class ($recordedDeletes) {
    public string $prefix = 'wp_';
    /** @var array<int, array{sql: string, args: array<int, mixed>}> */
    private array $log;

    /** @param array<int, array{sql: string, args: array<int, mixed>}> $log */
    public function __construct(array &$log)
    {
        $this->log = &$log;
    }

    public function prepare(string $query, mixed ...$args): string
    {
        $this->log[] = ['sql' => $query, 'args' => $args];
        return $query;
    }

    public function query(string $sql): int
    {
        return 1;
    }
};

\CentralLogger\CronHandler::handleDailyPruning();

assertTest('Cron Pruning (global=3, aw=30, forever=0): executes exactly 2 DELETE queries (automatewoo + global excluding overrides)', count($recordedDeletes) === 2);
assertTest('Cron Pruning: 1st query prunes automatewoo with source_plugin = %s', str_contains($recordedDeletes[0]['sql'] ?? '', 'source_plugin = %s') && ($recordedDeletes[0]['args'][0] ?? '') === 'automatewoo');
assertTest('Cron Pruning: 2nd query prunes global with NOT IN excluding automatewoo and audit-forever', str_contains($recordedDeletes[1]['sql'] ?? '', 'source_plugin NOT IN (%s, %s)') && in_array('automatewoo', $recordedDeletes[1]['args'] ?? [], true) && in_array('audit-forever', $recordedDeletes[1]['args'] ?? [], true) && !in_array('inherit-plugin', $recordedDeletes[1]['args'] ?? [], true));
assertTest('Cron Pruning: invalidates cl_distinct_source_plugins transient after deleting rows', !isset($GLOBALS['mock_transients']['cl_distinct_source_plugins']));

// Edge case: global = 0 (indefinite), per-plugin override = 7 days
$recordedDeletes = [];
update_option(LogManager::OPTION_KEY, [
    'threshold' => LogLevel::DEBUG,
    'categories' => LogCategory::getDefaultCategoryFlags(),
    'retention_days' => 0,
    'overrides' => [
        'noisy-plugin' => [
            'threshold' => LogLevel::DEBUG,
            'categories' => LogCategory::getDefaultCategoryFlags(),
            'retention_days' => 7,
        ],
    ],
]);
LogManager::resetSettingsCache();
\CentralLogger\CronHandler::handleDailyPruning();

assertTest('Cron Pruning (global=0, noisy-plugin=7): skips global prune and prunes only noisy-plugin', count($recordedDeletes) === 1 && str_contains($recordedDeletes[0]['sql'] ?? '', 'source_plugin = %s') && ($recordedDeletes[0]['args'][0] ?? '') === 'noisy-plugin');

// 21. Settings::sanitizeSettings preserves incoming overrides on save/delete and keeps existing on global form save
$GLOBALS['mock_options'] = [];
LogManager::resetSettingsCache();

$incomingWithOverride = LogManager::getSettings();
$incomingWithOverride['overrides'] = [
    'automatewoo' => [
        'threshold' => LogLevel::INFO,
        'categories' => LogCategory::getDefaultCategoryFlags(),
        'retention_days' => 30,
    ],
];
$sanitizedSave = \CentralLogger\Admin\Settings::sanitizeSettings($incomingWithOverride);
update_option(LogManager::OPTION_KEY, $sanitizedSave);
LogManager::resetSettingsCache();

assertTest('Settings sanitizeSettings: persists new plugin override including retention_days=30', isset($sanitizedSave['overrides']['automatewoo']) && ($sanitizedSave['overrides']['automatewoo']['retention_days'] ?? null) === 30);

// Global Scope & Settings form omits 'overrides' key -> existing overrides must be preserved
$globalFormInput = [
    'threshold' => LogLevel::WARNING,
    'categories' => LogCategory::getDefaultCategoryFlags(),
    'retention_days' => 3,
    'anonymize_pii' => '1',
    'rate_limit_per_minute' => 120,
];
$sanitizedGlobal = \CentralLogger\Admin\Settings::sanitizeSettings($globalFormInput);
update_option(LogManager::OPTION_KEY, $sanitizedGlobal);
LogManager::resetSettingsCache();

assertTest('Settings sanitizeSettings: global form save preserves existing overrides', isset($sanitizedGlobal['overrides']['automatewoo']) && ($sanitizedGlobal['overrides']['automatewoo']['retention_days'] ?? null) === 30);

// Deleting an override passes overrides=[] -> must persist empty overrides
$incomingDelete = LogManager::getSettings();
$incomingDelete['overrides'] = [];
$sanitizedDelete = \CentralLogger\Admin\Settings::sanitizeSettings($incomingDelete);
assertTest('Settings sanitizeSettings: deleting override persists empty overrides array', $sanitizedDelete['overrides'] === []);

echo PHP_EOL . "=== Test Results: {$passed} Passed, {$failed} Failed ===" . PHP_EOL . PHP_EOL;

if ($failed > 0) {
    exit(1);
}
exit(0);
