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
 * Tracks AutomateWoo workflow (aw_workflow) lifecycle events:
 * create, edit, status toggle, duplicate, trash, restore, and permanent delete.
 */
final class AutomateWooWorkflowTracker
{
    public const POST_TYPE = 'aw_workflow';
    public const SOURCE_SLUG = 'automatewoo';

    /** @var array<string, int> */
    private const EVENT_PRIORITY = [
        'updated' => 10,
        'created' => 20,
        'duplicated' => 30,
        'restored' => 40,
        'trashed' => 40,
        'deleted' => 50,
    ];

    private static bool $initialized = false;
    private static bool $suppressBulkDelete = false;
    private static ?int $duplicateSourceId = null;

    /** @var array<int, array<string, mixed>> */
    private static array $preSnapshots = [];

    /** @var array<int, array<string, mixed>> */
    private static array $pendingEvents = [];

    /**
     * Register WordPress and AutomateWoo workflow lifecycle hooks.
     */
    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        add_action('pre_post_update', [self::class, 'capturePreUpdateSnapshot'], 10, 2);
        add_action('admin_action_aw_duplicate_workflow', [self::class, 'markDuplicateAction'], 5);
        add_action('automatewoo/workflow/created', [self::class, 'onWorkflowCreated'], 10, 1);
        add_action('automatewoo/workflow/updated', [self::class, 'onWorkflowUpdated'], 10, 1);
        add_action('save_post_' . self::POST_TYPE, [self::class, 'onSavePost'], 25, 3);
        add_action('wp_trash_post', [self::class, 'onTrashPost'], 10, 1);
        add_action('untrashed_post', [self::class, 'onUntrashPost'], 10, 1);
        add_action('before_delete_post', [self::class, 'onBeforeDeletePost'], 5, 1);
        add_action('deleted_post', [self::class, 'onDeletedPost'], 10, 1);
        add_action('shutdown', [self::class, 'flushPendingEvents'], 5);
    }

    /**
     * Suppress per-workflow delete logs while a destructive bulk wipe tool runs.
     */
    public static function setSuppressBulkDelete(bool $suppress): void
    {
        self::$suppressBulkDelete = $suppress;
    }

    /**
     * Reset in-memory request state (primarily for automated tests).
     */
    public static function resetState(): void
    {
        self::$suppressBulkDelete = false;
        self::$duplicateSourceId = null;
        self::$preSnapshots = [];
        self::$pendingEvents = [];
    }

    /**
     * Capture workflow state before WordPress updates the post and meta.
     *
     * @param int $postId Post ID.
     * @param array<string, mixed> $data Post data array.
     */
    public static function capturePreUpdateSnapshot(int $postId, array $data = []): void
    {
        if ($postId <= 0 || isset(self::$preSnapshots[$postId]) || !self::isWorkflowPost($postId)) {
            return;
        }
        $snapshot = self::buildSnapshot($postId);
        if ($snapshot !== null && ($snapshot['status'] ?? '') !== 'auto-draft') {
            self::$preSnapshots[$postId] = $snapshot;
        }
    }

    /**
     * Record source workflow ID when an admin invokes AutomateWoo's Duplicate action.
     */
    public static function markDuplicateAction(): void
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below.
        $sourceId = isset($_GET['post']) ? absint($_GET['post']) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce sanitized before verification.
        $nonce = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce']) ? sanitize_text_field((string) wp_unslash($_GET['_wpnonce'])) : '';
        if ($sourceId > 0 && function_exists('wp_verify_nonce') && wp_verify_nonce($nonce, 'duplicate_workflow_' . $sourceId)) {
            self::$duplicateSourceId = $sourceId;
        }
    }

    /** Handle AutomateWoo workflow creation hook. */
    public static function onWorkflowCreated(int $workflowId): void
    {
        if ($workflowId > 0) {
            self::queueEvent($workflowId, 'created');
        }
    }

    /** Handle AutomateWoo workflow update hook. */
    public static function onWorkflowUpdated(int $workflowId): void
    {
        if ($workflowId > 0) {
            self::queueEvent($workflowId, 'updated');
        }
    }

    /** Handle save_post_aw_workflow to catch creations/duplicates bypassing AutomateWoo hooks. */
    public static function onSavePost(int $postId, mixed $post = null, bool $update = false): void
    {
        if ($postId <= 0 || self::shouldIgnoreSave($postId, $post)) {
            return;
        }
        if (!$update && self::$duplicateSourceId !== null) {
            $sourceId = self::$duplicateSourceId;
            self::$duplicateSourceId = null;
            self::queueEvent($postId, 'duplicated', ['source_workflow_id' => $sourceId]);
            return;
        }
        self::queueEvent($postId, $update ? 'updated' : 'created');
    }

    /** Handle workflow move-to-trash. */
    public static function onTrashPost(int $postId): void
    {
        if ($postId > 0 && self::isWorkflowPost($postId)) {
            self::queueEvent($postId, 'trashed', ['snapshot' => self::$preSnapshots[$postId] ?? self::buildSnapshot($postId)]);
        }
    }

    /** Handle workflow restore from trash. */
    public static function onUntrashPost(int $postId): void
    {
        if ($postId > 0 && self::isWorkflowPost($postId)) {
            self::queueEvent($postId, 'restored');
        }
    }

    /** Capture workflow metadata right before permanent deletion removes post and meta rows. */
    public static function onBeforeDeletePost(int $postId): void
    {
        if (self::$suppressBulkDelete || $postId <= 0 || !self::isWorkflowPost($postId)) {
            return;
        }
        $snapshot = self::buildSnapshot($postId);
        if ($snapshot !== null && ($snapshot['status'] ?? '') !== 'auto-draft') {
            self::$preSnapshots[$postId] = $snapshot;
        }
    }

    /** Confirm permanent workflow deletion once WordPress finishes deleting the post. */
    public static function onDeletedPost(int $postId): void
    {
        if (!self::$suppressBulkDelete && $postId > 0 && isset(self::$preSnapshots[$postId])) {
            self::queueEvent($postId, 'deleted', ['snapshot' => self::$preSnapshots[$postId]]);
        }
    }

    /** Flush all deduplicated workflow events queued during this request. */
    public static function flushPendingEvents(): void
    {
        if (empty(self::$pendingEvents)) {
            return;
        }
        $events = self::$pendingEvents;
        self::$pendingEvents = [];
        foreach ($events as $workflowId => $entry) {
            self::emitWorkflowEvent($workflowId, $entry);
        }
        self::$preSnapshots = [];
    }

    /** @param array<string, mixed> $extra */
    private static function queueEvent(int $workflowId, string $event, array $extra = []): void
    {
        $existingEvent = is_string(self::$pendingEvents[$workflowId]['event'] ?? null) ? self::$pendingEvents[$workflowId]['event'] : '';
        if ((self::EVENT_PRIORITY[$event] ?? 0) >= (self::EVENT_PRIORITY[$existingEvent] ?? -1)) {
            self::$pendingEvents[$workflowId] = array_merge(self::$pendingEvents[$workflowId] ?? [], $extra, ['event' => $event]);
        }
    }

    /** @param array<string, mixed> $entry */
    private static function emitWorkflowEvent(int $workflowId, array $entry): void
    {
        $event = is_string($entry['event'] ?? null) ? $entry['event'] : 'updated';
        $before = self::$preSnapshots[$workflowId] ?? null;
        $fallback = is_array($entry['snapshot'] ?? null) ? $entry['snapshot'] : $before;
        $after = ($event === 'deleted') ? $fallback : (self::buildSnapshot($workflowId) ?? $fallback);
        if (!is_array($after)) {
            return;
        }

        $title = is_string($after['title'] ?? null) && $after['title'] !== '' ? $after['title'] : __('(Untitled)', 'fardara-central-logger');
        $context = self::baseContext($workflowId, $after);

        if ($event === 'updated') {
            self::emitUpdateEvent($workflowId, $title, $before, $after, $context);
            return;
        }

        $level = in_array($event, ['trashed', 'deleted'], true) ? LogLevel::WARNING : LogLevel::INFO;
        $context['event'] = 'workflow_' . $event;
        if ($event === 'duplicated' && isset($entry['source_workflow_id'])) {
            $context['source_workflow_id'] = (int) $entry['source_workflow_id'];
        }
        LogManager::log(self::SOURCE_SLUG, $level, self::formatLifecycleMessage($event, $title, $workflowId, $context), $context, LogCategory::ADMIN);
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $context
     */
    private static function emitUpdateEvent(int $workflowId, string $title, ?array $before, array $after, array $context): void
    {
        $diff = is_array($before) ? self::computeDiff($before, $after) : [];
        if (is_array($before) && empty($diff)) {
            return;
        }

        if (array_keys($diff) === ['status']) {
            $newStatus = (string) ($after['status'] ?? '');
            $context['event'] = 'workflow_status_changed';
            $context['old_status'] = $diff['status']['old'] ?? '';
            $context['new_status'] = $newStatus;
            $verb = $newStatus === 'active'
                ? __('activated', 'fardara-central-logger')
                : ($newStatus === 'disabled' ? __('deactivated', 'fardara-central-logger') : __('status changed', 'fardara-central-logger'));
            /* translators: 1: status verb, 2: workflow title, 3: workflow ID */
            $message = sprintf(__('AutomateWoo workflow %1$s: "%2$s" (#%3$d)', 'fardara-central-logger'), $verb, $title, $workflowId);
            LogManager::log(self::SOURCE_SLUG, LogLevel::INFO, $message, $context, LogCategory::ADMIN);
            return;
        }

        $context['event'] = 'workflow_updated';
        if (!empty($diff)) {
            $context['changed_fields'] = array_keys($diff);
            $context['changes'] = $diff;
        }
        /* translators: 1: workflow title, 2: workflow ID */
        $message = sprintf(__('AutomateWoo workflow updated: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId);
        LogManager::log(self::SOURCE_SLUG, LogLevel::INFO, $message, $context, LogCategory::ADMIN);
    }

    /** @param array<string, mixed> $context */
    private static function formatLifecycleMessage(string $event, string $title, int $workflowId, array $context): string
    {
        return match ($event) {
            /* translators: 1: workflow title, 2: workflow ID */
            'created' => sprintf(__('AutomateWoo workflow created: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId),
            /* translators: 1: workflow title, 2: new workflow ID, 3: source workflow ID */
            'duplicated' => sprintf(__('AutomateWoo workflow duplicated: "%1$s" (#%2$d from #%3$d)', 'fardara-central-logger'), $title, $workflowId, (int) ($context['source_workflow_id'] ?? 0)),
            /* translators: 1: workflow title, 2: workflow ID */
            'trashed' => sprintf(__('AutomateWoo workflow moved to trash: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId),
            /* translators: 1: workflow title, 2: workflow ID */
            'restored' => sprintf(__('AutomateWoo workflow restored from trash: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId),
            /* translators: 1: workflow title, 2: workflow ID */
            'deleted' => sprintf(__('AutomateWoo workflow permanently deleted: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId),
            /* translators: 1: workflow title, 2: workflow ID */
            default => sprintf(__('AutomateWoo workflow updated: "%1$s" (#%2$d)', 'fardara-central-logger'), $title, $workflowId),
        };
    }

    /** @return array<string, mixed>|null */
    private static function buildSnapshot(int $postId): ?array
    {
        $post = function_exists('get_post') ? get_post($postId) : null;
        if (!is_object($post) || !isset($post->post_type) || $post->post_type !== self::POST_TYPE) {
            return null;
        }

        $rawStatus = is_string($post->post_status ?? null) ? $post->post_status : '';
        $rules = self::readMetaArray($postId, 'rule_options');
        $actions = self::readMetaArray($postId, 'actions');
        $options = self::readMetaArray($postId, 'workflow_options');

        return [
            'title' => is_string($post->post_title ?? null) ? $post->post_title : '',
            'status' => $rawStatus === 'publish' ? 'active' : ($rawStatus === 'aw-disabled' ? 'disabled' : $rawStatus),
            'type' => self::readMetaString($postId, 'type', 'automatic'),
            'trigger' => self::readMetaString($postId, 'trigger_name', ''),
            'trigger_options_hash' => md5((string) wp_json_encode(self::readMetaArray($postId, 'trigger_options'))),
            'rules_count' => self::countRules($rules),
            'rules_hash' => md5((string) wp_json_encode($rules)),
            'action_names' => self::extractActionNames($actions),
            'actions_hash' => md5((string) wp_json_encode($actions)),
            'when_to_run' => is_string($options['when_to_run'] ?? null) ? $options['when_to_run'] : 'immediately',
            'options_hash' => md5((string) wp_json_encode($options)),
            'is_transactional' => !empty(function_exists('get_post_meta') ? get_post_meta($postId, 'is_transactional', true) : false),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function baseContext(int $workflowId, array $snapshot): array
    {
        $actionNames = is_array($snapshot['action_names'] ?? null) ? $snapshot['action_names'] : [];
        return [
            'workflow_id' => $workflowId,
            'workflow_title' => (string) ($snapshot['title'] ?? ''),
            'workflow_status' => (string) ($snapshot['status'] ?? ''),
            'workflow_type' => (string) ($snapshot['type'] ?? 'automatic'),
            'trigger' => (string) ($snapshot['trigger'] ?? ''),
            'rules_count' => (int) ($snapshot['rules_count'] ?? 0),
            'actions_count' => count($actionNames),
            'action_names' => $actionNames,
            'when_to_run' => (string) ($snapshot['when_to_run'] ?? 'immediately'),
            'is_transactional' => !empty($snapshot['is_transactional']),
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array<string, mixed>>
     */
    private static function computeDiff(array $before, array $after): array
    {
        $diff = [];
        foreach (['title', 'status', 'type', 'trigger', 'when_to_run', 'is_transactional'] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $diff[$field] = ['old' => $before[$field] ?? null, 'new' => $after[$field] ?? null];
            }
        }
        if (($before['trigger_options_hash'] ?? '') !== ($after['trigger_options_hash'] ?? '')) {
            $diff['trigger_options'] = ['changed' => true];
        }
        if (($before['rules_hash'] ?? '') !== ($after['rules_hash'] ?? '')) {
            $diff['rules'] = ['old_count' => (int) ($before['rules_count'] ?? 0), 'new_count' => (int) ($after['rules_count'] ?? 0)];
        }
        if (($before['actions_hash'] ?? '') !== ($after['actions_hash'] ?? '')) {
            $diff['actions'] = ['old' => $before['action_names'] ?? [], 'new' => $after['action_names'] ?? []];
        }
        if (($before['options_hash'] ?? '') !== ($after['options_hash'] ?? '')) {
            $diff['workflow_options'] = ['changed' => true];
        }
        return $diff;
    }

    private static function shouldIgnoreSave(int $postId, mixed $post): bool
    {
        if ((function_exists('wp_is_post_revision') && wp_is_post_revision($postId))
            || (function_exists('wp_is_post_autosave') && wp_is_post_autosave($postId))
        ) {
            return true;
        }
        $status = (is_object($post) && is_string($post->post_status ?? null))
            ? $post->post_status
            : (function_exists('get_post_status') ? (string) get_post_status($postId) : '');
        return $status === 'auto-draft' || $status === 'inherit';
    }

    private static function isWorkflowPost(int $postId): bool
    {
        return function_exists('get_post_type') && get_post_type($postId) === self::POST_TYPE;
    }

    private static function readMetaString(int $postId, string $key, string $default): string
    {
        $val = function_exists('get_post_meta') ? get_post_meta($postId, $key, true) : '';
        return is_string($val) && $val !== '' ? $val : $default;
    }

    /** @return array<int|string, mixed> */
    private static function readMetaArray(int $postId, string $key): array
    {
        $val = function_exists('get_post_meta') ? get_post_meta($postId, $key, true) : [];
        return is_array($val) ? $val : [];
    }

    /** @param array<int|string, mixed> $ruleGroups */
    private static function countRules(array $ruleGroups): int
    {
        $count = 0;
        foreach ($ruleGroups as $group) {
            if (is_array($group)) {
                $count += count($group);
            }
        }
        return $count;
    }

    /**
     * @param array<int|string, mixed> $actions
     * @return string[]
     */
    private static function extractActionNames(array $actions): array
    {
        $names = [];
        foreach ($actions as $action) {
            if (is_array($action) && is_string($action['action_name'] ?? null) && $action['action_name'] !== '') {
                $names[] = $action['action_name'];
            }
        }
        return $names;
    }
}
