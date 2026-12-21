<?php
declare(strict_types=1);

namespace CentralLogger\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use CentralLogger\LogCategory;
use CentralLogger\LogLevel;
use CentralLogger\LogManager;

/**
 * Tracks admin-initiated AutomateWoo manual workflow runs (Manual Workflow Runner,
 * Queue Run Now, Log Re-run) and AutomateWoo Tools executions.
 */
final class AutomateWooActionTracker
{
    public const SOURCE_SLUG = 'automatewoo';
    private const MAX_LOGGED_ITEM_IDS = 50;

    private static bool $initialized = false;

    /** @var array<string, mixed>|null */
    private static ?array $pendingToolRun = null;

    /** @var array<string, mixed>|null */
    private static ?array $pendingQueueRun = null;

    /** @var array<string, mixed>|null */
    private static ?array $pendingLogRerun = null;

    /**
     * Register hooks for Manual Workflow Runner REST, Queue Run Now, Log Re-run, and Tools.
     */
    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        add_filter('rest_post_dispatch', [self::class, 'onRestPostDispatch'], 10, 3);
        add_action('current_screen', [self::class, 'onCurrentScreen'], 10);
        add_action('admin_footer', [self::class, 'onAdminFooter'], 20);
        add_filter('wp_redirect', [self::class, 'onWpRedirect'], 10, 1);
    }

    /**
     * Reset in-memory request state (primarily for automated tests).
     */
    public static function resetState(): void
    {
        self::$pendingToolRun = null;
        self::$pendingQueueRun = null;
        self::$pendingLogRerun = null;
    }

    /**
     * Observe Manual Workflow Runner REST API batch queue requests.
     */
    public static function onRestPostDispatch(mixed $result, mixed $server = null, mixed $request = null): mixed
    {
        if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) {
            return $result;
        }

        $route = (string) $request->get_route();
        if (strtoupper((string) $request->get_method()) !== 'POST'
            || !preg_match('#^/automatewoo/v1/manual-workflow-runner/add-items-to-queue/(?P<workflow>\d+)$#', $route, $matches)
        ) {
            return $result;
        }

        $workflowId = (int) $matches['workflow'];
        $rawBatch = method_exists($request, 'get_param') ? $request->get_param('batch') : [];
        $itemIds = is_array($rawBatch) ? array_values(array_unique(array_map('intval', $rawBatch))) : [];
        $batchCount = count($itemIds);
        $isError = self::isRestError($result);
        $title = self::resolveWorkflowTitle($workflowId);

        $context = [
            'event' => 'manual_workflow_run',
            'run_source' => 'manual_workflow_runner',
            'workflow_id' => $workflowId,
            'workflow_title' => $title,
            'trigger' => function_exists('get_post_meta') ? (string) get_post_meta($workflowId, 'trigger_name', true) : '',
            'batch_count' => $batchCount,
            'item_ids' => array_slice($itemIds, 0, self::MAX_LOGGED_ITEM_IDS),
            'item_ids_truncated' => $batchCount > self::MAX_LOGGED_ITEM_IDS,
            'status' => $isError ? 'failed' : 'queued',
        ];

        $message = $isError
            /* translators: 1: workflow title, 2: workflow ID */
            ? sprintf(__('AutomateWoo manual workflow run failed: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId)
            /* translators: 1: workflow title, 2: workflow ID, 3: number of queued items */
            : sprintf(__('AutomateWoo manual workflow run queued: "%1$s" (#%2$d, %3$d items)', 'fardara-central-logger'), $title, $workflowId, $batchCount);

        LogManager::log(self::SOURCE_SLUG, $isError ? LogLevel::WARNING : LogLevel::INFO, $message, $context, LogCategory::ADMIN);
        return $result;
    }

    /**
     * Capture AutomateWoo Tools confirmation, Queue Run Now, and Log Re-run before controller execution.
     */
    public static function onCurrentScreen(): void
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce')) {
            return;
        }

        $page = sanitize_key(self::readRequestString('page'));
        $action = sanitize_key(self::readRequestString('action'));

        if ($page === 'automatewoo-tools' && $action === 'confirm') {
            self::prepareToolRun();
        } elseif ($page === 'automatewoo-queue' && $action === 'run_now') {
            self::prepareQueueRun();
        } elseif ($page === 'automatewoo-logs' && $action === 'rerun') {
            self::prepareLogRerun();
        }
    }

    /**
     * Finalize pending Tools and Queue Run Now logs after the admin controller finishes rendering.
     */
    public static function onAdminFooter(): void
    {
        if (self::$pendingToolRun !== null) {
            self::finalizeToolRun();
        }
        if (self::$pendingQueueRun !== null) {
            self::finalizeQueueRun();
        }
    }

    /**
     * Finalize pending Log Re-run log immediately before AutomateWoo redirects.
     */
    public static function onWpRedirect(string $location): string
    {
        if (self::$pendingLogRerun !== null) {
            self::finalizeLogRerun();
        }
        return $location;
    }

    private static function prepareToolRun(): void
    {
        $toolId = sanitize_key(self::readRequestString('tool_id'));
        $nonce = self::readRequestString('_wpnonce');
        if ($toolId === '' || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, $toolId)) {
            return;
        }

        $toolMeta = self::resolveToolMetadata($toolId);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; args sanitized inside summarizeToolArgs().
        $rawArgs = isset($_REQUEST['args']) && is_array($_REQUEST['args']) ? $_REQUEST['args'] : [];
        $argsSummary = self::summarizeToolArgs($toolId, $rawArgs);

        self::$pendingToolRun = [
            'tool_id' => $toolId,
            'tool_title' => $toolMeta['title'],
            'is_background_processed' => $toolMeta['is_background_processed'],
            'args_summary' => $argsSummary,
        ];

        if ($toolId === 'delete_data' && !empty($argsSummary['confirmation_matched'])) {
            AutomateWooWorkflowTracker::setSuppressBulkDelete(true);
        }
    }

    private static function finalizeToolRun(): void
    {
        $pending = self::$pendingToolRun;
        self::$pendingToolRun = null;
        AutomateWooWorkflowTracker::setSuppressBulkDelete(false);
        if ($pending === null) {
            return;
        }

        $hasError = self::controllerHasError('tools');
        $toolId = (string) $pending['tool_id'];
        $toolTitle = (string) $pending['tool_title'];
        $level = ($hasError || $toolId === 'delete_data') ? LogLevel::WARNING : LogLevel::INFO;

        $context = [
            'event' => 'tool_executed',
            'tool_id' => $toolId,
            'tool_title' => $toolTitle,
            'is_background_processed' => !empty($pending['is_background_processed']),
            'status' => $hasError ? 'failed' : 'executed',
            'args_summary' => $pending['args_summary'] ?? [],
        ];

        $message = $hasError
            /* translators: 1: tool title, 2: tool ID */
            ? sprintf(__('AutomateWoo tool execution failed: %1$s (%2$s)', 'fardara-central-logger'), $toolTitle, $toolId)
            /* translators: 1: tool title, 2: tool ID */
            : sprintf(__('AutomateWoo tool executed: %1$s (%2$s)', 'fardara-central-logger'), $toolTitle, $toolId);

        LogManager::log(self::SOURCE_SLUG, $level, $message, $context, LogCategory::ADMIN);
    }

    private static function prepareQueueRun(): void
    {
        $nonce = self::readRequestString('_wpnonce');
        $queuedEventId = absint(self::readRequestString('queued_event_id'));
        if ($queuedEventId <= 0 || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, 'automatewoo-queue')) {
            return;
        }

        $workflowId = self::resolveWorkflowIdFromFactory('AutomateWoo\\Queued_Event_Factory', $queuedEventId);
        self::$pendingQueueRun = [
            'queued_event_id' => $queuedEventId,
            'workflow_id' => $workflowId,
            'workflow_title' => $workflowId > 0 ? self::resolveWorkflowTitle($workflowId) : '',
        ];
    }

    private static function finalizeQueueRun(): void
    {
        $pending = self::$pendingQueueRun;
        self::$pendingQueueRun = null;
        if ($pending === null) {
            return;
        }

        $hasError = self::controllerHasError('queue');
        $workflowId = (int) $pending['workflow_id'];
        $queuedEventId = (int) $pending['queued_event_id'];

        $context = [
            'event' => 'manual_workflow_run',
            'run_source' => 'queue_run_now',
            'queued_event_id' => $queuedEventId,
            'workflow_id' => $workflowId,
            'workflow_title' => (string) $pending['workflow_title'],
            'status' => $hasError ? 'failed' : 'completed',
        ];

        $message = $hasError
            /* translators: 1: queued event ID, 2: workflow ID */
            ? sprintf(__('AutomateWoo manual queue run failed (queued event #%1$d, workflow #%2$d)', 'fardara-central-logger'), $queuedEventId, $workflowId)
            /* translators: 1: queued event ID, 2: workflow ID */
            : sprintf(__('AutomateWoo queued event manually run (queued event #%1$d, workflow #%2$d)', 'fardara-central-logger'), $queuedEventId, $workflowId);

        LogManager::log(self::SOURCE_SLUG, $hasError ? LogLevel::WARNING : LogLevel::INFO, $message, $context, LogCategory::ADMIN);
    }

    private static function prepareLogRerun(): void
    {
        $nonce = self::readRequestString('_wpnonce');
        $logId = absint(self::readRequestString('log_id'));
        if ($logId <= 0 || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, 'rerun_log')) {
            return;
        }

        $workflowId = self::resolveWorkflowIdFromFactory('AutomateWoo\\Log_Factory', $logId);
        self::$pendingLogRerun = [
            'log_id' => $logId,
            'workflow_id' => $workflowId,
            'workflow_title' => $workflowId > 0 ? self::resolveWorkflowTitle($workflowId) : '',
        ];
    }

    private static function finalizeLogRerun(): void
    {
        $pending = self::$pendingLogRerun;
        self::$pendingLogRerun = null;
        if ($pending === null) {
            return;
        }

        $hasError = self::storedControllerResponsesHaveError();
        $logId = (int) $pending['log_id'];
        $workflowId = (int) $pending['workflow_id'];

        $context = [
            'event' => 'manual_workflow_run',
            'run_source' => 'log_rerun',
            'source_log_id' => $logId,
            'workflow_id' => $workflowId,
            'workflow_title' => (string) $pending['workflow_title'],
            'status' => $hasError ? 'failed' : 'completed',
        ];

        $message = $hasError
            /* translators: 1: source log ID, 2: workflow ID */
            ? sprintf(__('AutomateWoo manual workflow re-run failed (log #%1$d, workflow #%2$d)', 'fardara-central-logger'), $logId, $workflowId)
            /* translators: 1: source log ID, 2: workflow ID */
            : sprintf(__('AutomateWoo workflow manually re-run from log #%1$d (workflow #%2$d)', 'fardara-central-logger'), $logId, $workflowId);

        LogManager::log(self::SOURCE_SLUG, $hasError ? LogLevel::WARNING : LogLevel::INFO, $message, $context, LogCategory::ADMIN);
    }

    /**
     * @param array<int|string, mixed> $rawArgs
     * @return array<string, mixed>
     */
    private static function summarizeToolArgs(string $toolId, array $rawArgs): array
    {
        $summary = [];
        if (isset($rawArgs['workflow'])) {
            $workflowId = absint($rawArgs['workflow']);
            $summary['workflow_id'] = $workflowId;
            if ($workflowId > 0) {
                $summary['workflow_title'] = self::resolveWorkflowTitle($workflowId);
            }
        }
        foreach (['date_from', 'date_to'] as $dateKey) {
            if (isset($rawArgs[$dateKey]) && is_string($rawArgs[$dateKey])) {
                $summary[$dateKey] = sanitize_text_field((string) wp_unslash($rawArgs[$dateKey]));
            }
        }
        if (isset($rawArgs['emails']) && is_string($rawArgs['emails'])) {
            $lines = preg_split('/[\r\n,]+/', (string) wp_unslash($rawArgs['emails']));
            $summary['email_count'] = is_array($lines) ? count(array_filter(array_map('trim', $lines), static fn (string $v): bool => $v !== '')) : 0;
        }
        if ($toolId === 'delete_data') {
            $confirmation = isset($rawArgs['confirmation']) && is_string($rawArgs['confirmation'])
                ? sanitize_text_field((string) wp_unslash($rawArgs['confirmation']))
                : '';
            $summary['confirmation_matched'] = ($confirmation === 'DELETE');
        }
        return $summary;
    }

    /**
     * @return array{title: string, is_background_processed: bool}
     */
    private static function resolveToolMetadata(string $toolId): array
    {
        $title = $toolId;
        $isBackground = false;
        if (function_exists('AW')) {
            $aw = AW();
            $service = (is_object($aw) && method_exists($aw, 'tools_service')) ? $aw->tools_service() : null;
            $tool = (is_object($service) && method_exists($service, 'get_tool')) ? $service->get_tool($toolId) : null;
            if (is_object($tool)) {
                $title = (isset($tool->title) && is_string($tool->title) && $tool->title !== '') ? $tool->title : $title;
                $isBackground = isset($tool->is_background_processed) && (bool) $tool->is_background_processed;
            }
        }
        return ['title' => $title, 'is_background_processed' => $isBackground];
    }

    private static function resolveWorkflowIdFromFactory(string $factoryClass, int $entityId): int
    {
        if (!class_exists($factoryClass) || !is_callable([$factoryClass, 'get'])) {
            return 0;
        }
        $entity = call_user_func([$factoryClass, 'get'], $entityId);
        return (is_object($entity) && method_exists($entity, 'get_workflow_id')) ? (int) $entity->get_workflow_id() : 0;
    }

    private static function resolveWorkflowTitle(int $workflowId): string
    {
        $title = ($workflowId > 0 && function_exists('get_the_title')) ? (string) get_the_title($workflowId) : '';
        return $title !== '' ? $title : __('(Untitled)', 'fardara-central-logger');
    }

    private static function controllerHasError(string $controllerName): bool
    {
        $class = 'AutomateWoo\\Admin\\Controllers';
        if (!class_exists($class) || !is_callable([$class, 'get'])) {
            return false;
        }
        $controller = call_user_func([$class, 'get'], $controllerName);
        return is_object($controller) && method_exists($controller, 'get_messages')
            && str_contains((string) $controller->get_messages(), 'notice-error');
    }

    private static function storedControllerResponsesHaveError(): bool
    {
        if (!function_exists('get_current_user_id') || !function_exists('get_option')) {
            return false;
        }
        $stored = get_option('_automatewoo_admin_temp_messages_' . get_current_user_id(), []);
        return is_array($stored) && !empty($stored['errors']);
    }

    private static function isRestError(mixed $result): bool
    {
        return (function_exists('is_wp_error') && is_wp_error($result))
            || (is_object($result) && method_exists($result, 'is_error') && (bool) $result->is_error());
    }

    private static function readRequestString(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify nonces; value sanitized immediately.
        return (isset($_REQUEST[$key]) && is_string($_REQUEST[$key]))
            ? sanitize_text_field((string) wp_unslash($_REQUEST[$key]))
            : '';
    }
}
