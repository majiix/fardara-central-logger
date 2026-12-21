<?php
/**
 * Automated CLI Test Suite for AutomateWoo & AutomateWoo SMS Compatibility Integrations.
 *
 * phpcs:ignoreFile
 */

declare(strict_types=1);

namespace AutomateWoo {
    if (!class_exists(Queued_Event_Factory::class)) {
        class Queued_Event_Factory
        {
            /** @var array<int, object> */
            public static array $items = [];

            public static function get(int $id): ?object
            {
                return self::$items[$id] ?? null;
            }
        }
    }

    if (!class_exists(Log_Factory::class)) {
        class Log_Factory
        {
            /** @var array<int, object> */
            public static array $items = [];

            public static function get(int $id): ?object
            {
                return self::$items[$id] ?? null;
            }
        }
    }
}

namespace AutomateWoo\Admin {
    if (!class_exists(Controllers::class)) {
        class Controllers
        {
            /** @var array<string, object> */
            public static array $controllers = [];

            public static function get(string $name): ?object
            {
                return self::$controllers[$name] ?? null;
            }
        }
    }
}

namespace {
    use CentralLogger\Integrations\AutomateWoo;
    use CentralLogger\Integrations\AutomateWooActionTracker;
    use CentralLogger\Integrations\AutomateWooSms;
    use CentralLogger\Integrations\AutomateWooWorkflowTracker;
    use CentralLogger\LogCategory;
    use CentralLogger\LogLevel;
    use CentralLogger\LogManager;
    use CentralLogger\RateLimiter;

    // Minimal WP mocks required by integration classes
    $GLOBALS['mock_posts'] = [];
    $GLOBALS['mock_post_meta'] = [];
    $GLOBALS['mock_user_caps'] = ['manage_woocommerce' => true, 'manage_options' => true];
    $GLOBALS['mock_valid_nonces'] = [];
    $GLOBALS['mock_current_user_id'] = 7;
    $GLOBALS['mock_aw_tools'] = [];

    if (!function_exists('absint')) {
        function absint(mixed $maybeint): int {
            return abs((int) $maybeint);
        }
    }
    if (!function_exists('get_post')) {
        function get_post(int $postId): ?object {
            return $GLOBALS['mock_posts'][$postId] ?? null;
        }
    }
    if (!function_exists('get_post_type')) {
        function get_post_type(int $postId): string|false {
            $post = $GLOBALS['mock_posts'][$postId] ?? null;
            return is_object($post) && isset($post->post_type) ? (string) $post->post_type : false;
        }
    }
    if (!function_exists('get_post_status')) {
        function get_post_status(int $postId): string|false {
            $post = $GLOBALS['mock_posts'][$postId] ?? null;
            return is_object($post) && isset($post->post_status) ? (string) $post->post_status : false;
        }
    }
    if (!function_exists('get_the_title')) {
        function get_the_title(int $postId): string {
            $post = $GLOBALS['mock_posts'][$postId] ?? null;
            return is_object($post) && isset($post->post_title) ? (string) $post->post_title : '';
        }
    }
    if (!function_exists('get_post_meta')) {
        function get_post_meta(int $postId, string $key = '', bool $single = false): mixed {
            $val = $GLOBALS['mock_post_meta'][$postId][$key] ?? ($single ? '' : []);
            return $val;
        }
    }
    if (!function_exists('wp_is_post_revision')) {
        function wp_is_post_revision(int $postId): bool {
            return false;
        }
    }
    if (!function_exists('wp_is_post_autosave')) {
        function wp_is_post_autosave(int $postId): bool {
            return false;
        }
    }
    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool {
            return !empty($GLOBALS['mock_user_caps'][$capability]);
        }
    }
    if (!function_exists('wp_verify_nonce')) {
        function wp_verify_nonce(string $nonce, string|int $action = -1): int|false {
            $key = (string) $action;
            return (isset($GLOBALS['mock_valid_nonces'][$key]) && $GLOBALS['mock_valid_nonces'][$key] === $nonce) ? 1 : false;
        }
    }
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int {
            return (int) $GLOBALS['mock_current_user_id'];
        }
    }
    if (!function_exists('is_wp_error')) {
        function is_wp_error(mixed $thing): bool {
            return is_object($thing) && property_exists($thing, 'is_mock_wp_error') && (bool) $thing->is_mock_wp_error;
        }
    }
    if (!function_exists('AW')) {
        function AW(): object {
            return new class () {
                public function tools_service(): object {
                    return new class () {
                        public function get_tool(string $id): ?object {
                            return $GLOBALS['mock_aw_tools'][$id] ?? null;
                        }
                    };
                }
            };
        }
    }

    // Mock wpdb to capture rows inserted by LogManager::flushBuffer()
    $GLOBALS['mock_captured_logs'] = [];
    $GLOBALS['wpdb'] = new class () {
        public string $prefix = 'wp_';

        public function prepare(string $query, mixed ...$args): string
        {
            $rows = [];
            if (preg_match('/VALUES\s+(.+)$/s', $query, $matches)) {
                preg_match_all('/\(([^)]+)\)/', $matches[1], $tupleMatches);
                $argIdx = 0;
                foreach ($tupleMatches[1] as $tuple) {
                    $parts = array_map('trim', explode(',', $tuple));
                    $row = [
                        'timestamp' => $args[$argIdx++],
                        'source_plugin' => $args[$argIdx++],
                        'level' => $args[$argIdx++],
                        'category' => $args[$argIdx++],
                        'message' => $args[$argIdx++],
                        'context' => ($parts[5] === 'NULL') ? null : json_decode((string) $args[$argIdx++], true),
                        'user_id' => ($parts[6] === 'NULL') ? null : (int) $args[$argIdx++],
                        'created_at' => $args[$argIdx++],
                    ];
                    $rows[] = $row;
                }
            }
            $GLOBALS['mock_captured_logs'] = array_merge($GLOBALS['mock_captured_logs'], $rows);
            return $query;
        }

        public function query(string $sql): int
        {
            return 1;
        }
    };

    $resetTestHarness = static function (): void {
        LogManager::clearBuffer();
        RateLimiter::reset();
        AutomateWoo::resetState();
        AutomateWooSms::resetState();
        $GLOBALS['mock_options'] = [];
        $GLOBALS['mock_transients'] = [];
        $GLOBALS['mock_captured_logs'] = [];
        $GLOBALS['mock_posts'] = [];
        $GLOBALS['mock_post_meta'] = [];
        $GLOBALS['mock_valid_nonces'] = [];
        $GLOBALS['mock_user_caps'] = ['manage_woocommerce' => true, 'manage_options' => true];
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        \AutomateWoo\Queued_Event_Factory::$items = [];
        \AutomateWoo\Log_Factory::$items = [];
        \AutomateWoo\Admin\Controllers::$controllers = [];
        LogManager::resetSettingsCache();
    };

    $setWorkflow = static function (int $id, string $title, string $status, array $meta): void {
        $GLOBALS['mock_posts'][$id] = (object) [
            'ID' => $id,
            'post_type' => 'aw_workflow',
            'post_title' => $title,
            'post_status' => $status,
        ];
        $GLOBALS['mock_post_meta'][$id] = $meta;
    };

    echo PHP_EOL . "=== Running AutomateWoo & AutomateWoo SMS Integration Tests ===" . PHP_EOL . PHP_EOL;

    // 11. AutomateWoo Settings Changes (allowlist, grouping, secret redaction, noise filtering)
    $resetTestHarness();
    update_option(LogManager::OPTION_KEY, [
        'threshold' => LogLevel::DEBUG,
        'categories' => LogCategory::getDefaultCategoryFlags(),
        'anonymize_pii' => false, // Verify sensitive option redaction even when global PII masking is off
        'rate_limit_per_minute' => 120,
        'overrides' => [],
    ]);
    LogManager::resetSettingsCache();

    $_POST = ['automatewoo_twilio_auth_token' => 'secret-tok', 'automatewoo_abandoned_cart_timeout' => '30'];
    $_GET = ['tab' => 'twilio'];
    $_REQUEST = ['action' => 'automatewoo-settings', '_wpnonce' => 'nonce-aw-settings'];
    $GLOBALS['mock_valid_nonces']['automatewoo-settings'] = 'nonce-aw-settings';

    AutomateWoo::detectSettingsSaveRequest();
    AutomateWoo::onOptionUpdated('automatewoo_twilio_auth_token', 'old-secret', 'new-secret');
    AutomateWoo::onOptionUpdated('automatewoo_abandoned_cart_timeout', '15', '30');
    AutomateWoo::onOptionUpdated('automatewoo_abandoned_cart_enabled', 'yes', 'yes'); // unchanged -> ignored
    AutomateWoo::onOptionUpdated('automatewoo_active_triggers', ['a'], ['b']); // internal runtime -> ignored
    AutomateWoo::onOptionUpdated('automatewoo_midnight_cron_last_run', '2026-12-20', '2026-12-21'); // cron -> ignored
    AutomateWoo::flushPendingSettings();
    LogManager::flushBuffer();

    assertTest('AW Settings: grouped into 1 log entry for 2 real option changes', count($GLOBALS['mock_captured_logs']) === 1);
    $row = $GLOBALS['mock_captured_logs'][0] ?? [];
    assertTest('AW Settings: logged under automatewoo / admin / info', ($row['source_plugin'] ?? '') === 'automatewoo' && ($row['category'] ?? '') === 'admin' && ($row['level'] ?? '') === 'info');
    assertTest('AW Settings: twilio auth token redacted even with anonymize_pii=false', ($row['context']['changes']['automatewoo_twilio_auth_token']['new'] ?? '') === '[REDACTED]' && ($row['context']['changes']['automatewoo_twilio_auth_token']['old'] ?? '') === '[REDACTED]');
    assertTest('AW Settings: non-sensitive option old/new preserved', ($row['context']['changes']['automatewoo_abandoned_cart_timeout']['old'] ?? '') === '15' && ($row['context']['changes']['automatewoo_abandoned_cart_timeout']['new'] ?? '') === '30');
    assertTest('AW Settings: internal runtime options excluded', !isset($row['context']['changes']['automatewoo_active_triggers']) && !isset($row['context']['changes']['automatewoo_midnight_cron_last_run']));

    // 12. AutomateWoo Workflow Lifecycle: Create deduplication
    $resetTestHarness();
    $setWorkflow(101, 'Abandoned Cart SMS', 'publish', [
        'type' => 'automatic',
        'trigger_name' => 'abandoned_cart',
        'trigger_options' => [],
        'rule_options' => [],
        'actions' => [['action_name' => 'tsms_send_sms']],
        'workflow_options' => ['when_to_run' => 'immediately'],
        'is_transactional' => false,
    ]);
    AutomateWooWorkflowTracker::onWorkflowUpdated(101);
    AutomateWooWorkflowTracker::onWorkflowCreated(101);
    AutomateWooWorkflowTracker::onSavePost(101, $GLOBALS['mock_posts'][101], true);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();

    assertTest('AW Workflow Create: created + updated deduplicated to 1 entry', count($GLOBALS['mock_captured_logs']) === 1);
    assertTest('AW Workflow Create: event is workflow_created with trigger & actions', ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_created' && ($GLOBALS['mock_captured_logs'][0]['context']['action_names'] ?? []) === ['tsms_send_sms']);

    // 13. AutomateWoo Workflow Edit with Diff + No-Op Suppression + Pure Status Toggle
    $resetTestHarness();
    $setWorkflow(102, 'Birthday Greeting', 'aw-disabled', [
        'type' => 'automatic',
        'trigger_name' => 'user_birthday',
        'trigger_options' => ['days_before' => '0'],
        'rule_options' => [],
        'actions' => [['action_name' => 'tsms_send_sms']],
        'workflow_options' => ['when_to_run' => 'immediately'],
        'is_transactional' => false,
    ]);
    // Pure status toggle (disabled -> active)
    AutomateWooWorkflowTracker::capturePreUpdateSnapshot(102);
    $GLOBALS['mock_posts'][102]->post_status = 'publish';
    AutomateWooWorkflowTracker::onWorkflowUpdated(102);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();

    assertTest('AW Workflow Toggle: pure status switch logged as workflow_status_changed', ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_status_changed' && ($GLOBALS['mock_captured_logs'][0]['context']['new_status'] ?? '') === 'active');

    // No-op edit (nothing changed) -> suppressed
    $GLOBALS['mock_captured_logs'] = [];
    AutomateWooWorkflowTracker::capturePreUpdateSnapshot(102);
    AutomateWooWorkflowTracker::onWorkflowUpdated(102);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();
    assertTest('AW Workflow No-Op: unchanged save produces 0 logs', count($GLOBALS['mock_captured_logs']) === 0);

    // Real edit (title + actions changed)
    AutomateWooWorkflowTracker::capturePreUpdateSnapshot(102);
    $GLOBALS['mock_posts'][102]->post_title = 'Birthday Greeting VIP';
    $GLOBALS['mock_post_meta'][102]['actions'] = [['action_name' => 'tsms_send_sms'], ['action_name' => 'send_email']];
    AutomateWooWorkflowTracker::onWorkflowUpdated(102);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();

    assertTest('AW Workflow Edit: changed_fields includes title and actions', ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_updated' && in_array('title', $GLOBALS['mock_captured_logs'][0]['context']['changed_fields'] ?? [], true) && in_array('actions', $GLOBALS['mock_captured_logs'][0]['context']['changed_fields'] ?? [], true));

    // 14. AutomateWoo Workflow Duplicate, Trash, Restore, Permanent Delete
    $resetTestHarness();
    $_GET = ['post' => '102', '_wpnonce' => 'nonce-dup-102'];
    $GLOBALS['mock_valid_nonces']['duplicate_workflow_102'] = 'nonce-dup-102';
    AutomateWooWorkflowTracker::markDuplicateAction();
    $setWorkflow(103, 'Copy of Birthday Greeting', 'draft', ['type' => 'automatic', 'trigger_name' => 'user_birthday']);
    AutomateWooWorkflowTracker::onSavePost(103, $GLOBALS['mock_posts'][103], false);
    AutomateWooWorkflowTracker::onWorkflowUpdated(103);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();

    assertTest('AW Workflow Duplicate: logged as workflow_duplicated with source_workflow_id=102', ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_duplicated' && ($GLOBALS['mock_captured_logs'][0]['context']['source_workflow_id'] ?? 0) === 102);

    // Trash overrides internal updated
    $GLOBALS['mock_captured_logs'] = [];
    AutomateWooWorkflowTracker::onWorkflowUpdated(103);
    AutomateWooWorkflowTracker::onTrashPost(103);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();
    assertTest('AW Workflow Trash: logged as warning workflow_trashed', ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'warning' && ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_trashed');

    // Restore
    $GLOBALS['mock_captured_logs'] = [];
    AutomateWooWorkflowTracker::onUntrashPost(103);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();
    assertTest('AW Workflow Restore: logged as info workflow_restored', ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'info' && ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_restored');

    // Permanent delete
    $GLOBALS['mock_captured_logs'] = [];
    AutomateWooWorkflowTracker::onBeforeDeletePost(103);
    unset($GLOBALS['mock_posts'][103]);
    AutomateWooWorkflowTracker::onDeletedPost(103);
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();
    assertTest('AW Workflow Delete: logged as warning workflow_deleted with preserved title', ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'warning' && ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'workflow_deleted' && ($GLOBALS['mock_captured_logs'][0]['context']['workflow_title'] ?? '') === 'Copy of Birthday Greeting');

    // 15. AutomateWoo Manual Workflow Runs (Manual Runner REST, Queue Run Now, Log Re-run)
    $resetTestHarness();
    $setWorkflow(201, 'Manual Order Follow-up', 'publish', ['type' => 'manual', 'trigger_name' => 'manual_orders']);
    $mockRequest = new class () {
        public function get_route(): string { return '/automatewoo/v1/manual-workflow-runner/add-items-to-queue/201'; }
        public function get_method(): string { return 'POST'; }
        public function get_param(string $key): mixed { return $key === 'batch' ? [10, 20, 20, 30] : null; }
    };
    $mockResponse = new class () {
        public function is_error(): bool { return false; }
    };
    AutomateWooActionTracker::onRestPostDispatch($mockResponse, null, $mockRequest);
    LogManager::flushBuffer();

    assertTest('AW Manual Runner REST: logs unique batch_count=3 under automatewoo/admin', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['context']['run_source'] ?? '') === 'manual_workflow_runner' && ($GLOBALS['mock_captured_logs'][0]['context']['batch_count'] ?? 0) === 3);

    // Queue Run Now
    $resetTestHarness();
    $setWorkflow(202, 'Queued Follow-up', 'publish', ['type' => 'automatic']);
    \AutomateWoo\Queued_Event_Factory::$items[55] = new class () {
        public function get_workflow_id(): int { return 202; }
    };
    \AutomateWoo\Admin\Controllers::$controllers['queue'] = new class () {
        public function get_messages(): string { return '<div class="notice notice-success">OK</div>'; }
    };
    $_REQUEST = ['page' => 'automatewoo-queue', 'action' => 'run_now', 'queued_event_id' => '55', '_wpnonce' => 'nonce-q'];
    $GLOBALS['mock_valid_nonces']['automatewoo-queue'] = 'nonce-q';
    AutomateWooActionTracker::onCurrentScreen();
    AutomateWooActionTracker::onAdminFooter();
    LogManager::flushBuffer();

    assertTest('AW Queue Run Now: logs info manual_workflow_run with workflow_id=202', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['context']['run_source'] ?? '') === 'queue_run_now' && ($GLOBALS['mock_captured_logs'][0]['context']['workflow_id'] ?? 0) === 202);

    // Log Re-run (via wp_redirect)
    $resetTestHarness();
    $setWorkflow(203, 'Order Confirmation', 'publish', ['type' => 'automatic']);
    \AutomateWoo\Log_Factory::$items[88] = new class () {
        public function get_workflow_id(): int { return 203; }
    };
    $_REQUEST = ['page' => 'automatewoo-logs', 'action' => 'rerun', 'log_id' => '88', '_wpnonce' => 'nonce-rerun'];
    $GLOBALS['mock_valid_nonces']['rerun_log'] = 'nonce-rerun';
    AutomateWooActionTracker::onCurrentScreen();
    update_option('_automatewoo_admin_temp_messages_7', ['errors' => [], 'messages' => [['main' => 'Workflow was successfully re-run.']]]);
    $redirected = AutomateWooActionTracker::onWpRedirect('https://example.com/wp-admin/admin.php?page=automatewoo-logs');
    LogManager::flushBuffer();

    assertTest('AW Log Re-run: returns location unchanged and logs log_rerun for workflow 203', $redirected === 'https://example.com/wp-admin/admin.php?page=automatewoo-logs' && count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['context']['run_source'] ?? '') === 'log_rerun' && ($GLOBALS['mock_captured_logs'][0]['context']['source_log_id'] ?? 0) === 88);

    // 16. AutomateWoo Tools Execution (non-PII email count summary + delete_data bulk suppression)
    $resetTestHarness();
    $GLOBALS['mock_aw_tools']['optin_importer'] = (object) ['title' => 'Opt-in Importer', 'is_background_processed' => true];
    \AutomateWoo\Admin\Controllers::$controllers['tools'] = new class () {
        public function get_messages(): string { return '<div class="notice notice-success">Started</div>'; }
    };
    $_REQUEST = [
        'page' => 'automatewoo-tools',
        'action' => 'confirm',
        'tool_id' => 'optin_importer',
        '_wpnonce' => 'nonce-tool-optin',
        'args' => ['emails' => "alice@example.com\nbob@example.com\ncarol@example.com"],
    ];
    $GLOBALS['mock_valid_nonces']['optin_importer'] = 'nonce-tool-optin';
    AutomateWooActionTracker::onCurrentScreen();
    AutomateWooActionTracker::onAdminFooter();
    LogManager::flushBuffer();

    assertTest('AW Tools: logs tool_executed with email_count=3 and no raw email dump', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['context']['event'] ?? '') === 'tool_executed' && ($GLOBALS['mock_captured_logs'][0]['context']['args_summary']['email_count'] ?? 0) === 3 && !isset($GLOBALS['mock_captured_logs'][0]['context']['args_summary']['emails']));

    // delete_data tool suppresses individual workflow delete spam & logs warning
    $resetTestHarness();
    $setWorkflow(301, 'Temp Workflow', 'publish', []);
    $GLOBALS['mock_aw_tools']['delete_data'] = (object) ['title' => 'Delete all data', 'is_background_processed' => false];
    \AutomateWoo\Admin\Controllers::$controllers['tools'] = new class () {
        public function get_messages(): string { return '<div class="notice notice-success">Deleted</div>'; }
    };
    $_REQUEST = [
        'page' => 'automatewoo-tools',
        'action' => 'confirm',
        'tool_id' => 'delete_data',
        '_wpnonce' => 'nonce-del-all',
        'args' => ['confirmation' => 'DELETE'],
    ];
    $GLOBALS['mock_valid_nonces']['delete_data'] = 'nonce-del-all';
    AutomateWooActionTracker::onCurrentScreen();
    AutomateWooWorkflowTracker::onBeforeDeletePost(301);
    AutomateWooWorkflowTracker::onDeletedPost(301);
    AutomateWooActionTracker::onAdminFooter();
    AutomateWooWorkflowTracker::flushPendingEvents();
    LogManager::flushBuffer();

    assertTest('AW Tools delete_data: logs single warning tool entry and suppresses per-workflow delete spam', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'warning' && ($GLOBALS['mock_captured_logs'][0]['context']['tool_id'] ?? '') === 'delete_data');

    // 17. AutomateWoo SMS Settings Changes (allowlist, Lunar Calendar offset action, password redaction, cron exclusion)
    $resetTestHarness();
    update_option(LogManager::OPTION_KEY, [
        'threshold' => LogLevel::DEBUG,
        'categories' => LogCategory::getDefaultCategoryFlags(),
        'anonymize_pii' => false,
        'rate_limit_per_minute' => 120,
        'overrides' => [],
    ]);
    LogManager::resetSettingsCache();

    $_POST = ['_wpnonce' => 'nonce-qamari', 'offset_action' => 'shift_forward'];
    $GLOBALS['mock_valid_nonces']['automatewoo_sms_qamari_offset_nonce'] = 'nonce-qamari';

    AutomateWooSms::captureQamariOffsetAction();
    AutomateWooSms::onOptionUpdated('automatewoo_sms_qamari_day_offset', 0, 1);
    AutomateWooSms::onOptionUpdated('automatewoo_sms_tsms_password', 'oldpass', 'newpass');
    AutomateWooSms::onOptionUpdated('automatewoo_sms_qamari_last_run_date', '1447-11-28', '1447-12-28'); // cron -> ignored
    AutomateWooSms::onOptionUpdated('automatewoo_sms_birthday_last_run', [], ['1' => '2026-12-21']); // cron -> ignored
    AutomateWooSms::flushPendingChanges();
    LogManager::flushBuffer();

    assertTest('AW SMS Settings: logged under automatewoo-sms / admin with 2 setting changes', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['source_plugin'] ?? '') === 'automatewoo-sms' && ($GLOBALS['mock_captured_logs'][0]['context']['changed_count'] ?? 0) === 2);
    assertTest('AW SMS Settings: qamari offset action & old->new captured', ($GLOBALS['mock_captured_logs'][0]['context']['offset_action'] ?? '') === 'shift_forward' && ($GLOBALS['mock_captured_logs'][0]['context']['changes']['automatewoo_sms_qamari_day_offset']['new'] ?? null) === 1);
    assertTest('AW SMS Settings: TSMS password always redacted', ($GLOBALS['mock_captured_logs'][0]['context']['changes']['automatewoo_sms_tsms_password']['new'] ?? '') === '[REDACTED]');
    assertTest('AW SMS Settings: daily cron idempotency options excluded', !isset($GLOBALS['mock_captured_logs'][0]['context']['changes']['automatewoo_sms_qamari_last_run_date']) && !isset($GLOBALS['mock_captured_logs'][0]['context']['changes']['automatewoo_sms_birthday_last_run']));

    // 18. Per-Plugin Override disables automatewoo-sms independently without affecting automatewoo
    $resetTestHarness();
    update_option(LogManager::OPTION_KEY, [
        'threshold' => LogLevel::DEBUG,
        'categories' => LogCategory::getDefaultCategoryFlags(),
        'overrides' => [
            'automatewoo-sms' => [
                'threshold' => LogLevel::DISABLED,
                'categories' => LogCategory::getDefaultCategoryFlags(),
            ],
        ],
    ]);
    LogManager::resetSettingsCache();

    AutomateWooSms::onOptionUpdated('automatewoo_sms_github_branch', 'main', 'staging');
    AutomateWooSms::flushPendingChanges();
    AutomateWoo::onOptionUpdated('automatewoo_optin_mode', 'optin', 'optout');
    AutomateWoo::flushPendingSettings();
    LogManager::flushBuffer();

    assertTest('Per-Plugin Override: disabled automatewoo-sms suppressed while automatewoo still logs', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['source_plugin'] ?? '') === 'automatewoo');

    // 19. Edge & Failure Cases: invalid nonce ignored, failed tool logs warning, failed REST logs warning, non-matching REST ignored
    $resetTestHarness();
    $_REQUEST = ['page' => 'automatewoo-tools', 'action' => 'confirm', 'tool_id' => 'optin_importer', '_wpnonce' => 'bad-nonce'];
    $GLOBALS['mock_valid_nonces']['optin_importer'] = 'good-nonce';
    AutomateWooActionTracker::onCurrentScreen();
    AutomateWooActionTracker::onAdminFooter();
    LogManager::flushBuffer();
    assertTest('Security: invalid nonce on tool confirm produces 0 logs', count($GLOBALS['mock_captured_logs']) === 0);

    // Failed tool execution logs warning with status=failed
    $resetTestHarness();
    $GLOBALS['mock_aw_tools']['reset_workflow_records'] = (object) ['title' => 'Reset Workflow Records', 'is_background_processed' => false];
    \AutomateWoo\Admin\Controllers::$controllers['tools'] = new class () {
        public function get_messages(): string { return '<div class="notice notice-error">Process failed.</div>'; }
    };
    $_REQUEST = ['page' => 'automatewoo-tools', 'action' => 'confirm', 'tool_id' => 'reset_workflow_records', '_wpnonce' => 'nonce-reset', 'args' => ['workflow' => '101']];
    $GLOBALS['mock_valid_nonces']['reset_workflow_records'] = 'nonce-reset';
    AutomateWooActionTracker::onCurrentScreen();
    AutomateWooActionTracker::onAdminFooter();
    LogManager::flushBuffer();
    assertTest('AW Tools Failure: controller error logs warning with status=failed', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'warning' && ($GLOBALS['mock_captured_logs'][0]['context']['status'] ?? '') === 'failed');

    // Non-matching REST route ignored & error REST response logs warning
    $resetTestHarness();
    $otherRequest = new class () {
        public function get_route(): string { return '/automatewoo/v1/workflows'; }
        public function get_method(): string { return 'GET'; }
        public function get_param(string $key): mixed { return null; }
    };
    AutomateWooActionTracker::onRestPostDispatch((object) [], null, $otherRequest);

    $failedManualReq = new class () {
        public function get_route(): string { return '/automatewoo/v1/manual-workflow-runner/add-items-to-queue/201'; }
        public function get_method(): string { return 'POST'; }
        public function get_param(string $key): mixed { return $key === 'batch' ? [99] : null; }
    };
    $failedResp = new class () {
        public function is_error(): bool { return true; }
    };
    AutomateWooActionTracker::onRestPostDispatch($failedResp, null, $failedManualReq);
    LogManager::flushBuffer();
    assertTest('AW Manual Runner Failure: non-matching route ignored and error batch logs warning', count($GLOBALS['mock_captured_logs']) === 1 && ($GLOBALS['mock_captured_logs'][0]['level'] ?? '') === 'warning' && ($GLOBALS['mock_captured_logs'][0]['context']['status'] ?? '') === 'failed');
}
