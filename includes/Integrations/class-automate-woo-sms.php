<?php
declare(strict_types=1);

namespace CentralLogger\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use CentralLogger\LogCategory;
use CentralLogger\LogLevel;
use CentralLogger\LogManager;
use CentralLogger\Privacy;

/**
 * Built-in compatibility integration for AutomateWoo SMS (TSMS).
 *
 * Logs changes to user-configurable AutomateWoo SMS settings while strictly
 * ignoring daily cron/runtime idempotency options.
 */
final class AutomateWooSms
{
    public const SOURCE_SLUG = 'automatewoo-sms';

    /**
     * Explicit allowlist of user-configurable AutomateWoo SMS setting options.
     *
     * @var string[]
     */
    private const SETTINGS_OPTIONS = [
        'automatewoo_sms_qamari_day_offset',
        'automatewoo_sms_tsms_username',
        'automatewoo_sms_tsms_password',
        'automatewoo_sms_tsms_from',
        'automatewoo_sms_github_branch',
    ];

    /**
     * Sensitive credential options always redacted before logging.
     *
     * @var string[]
     */
    private const SENSITIVE_OPTIONS = [
        'automatewoo_sms_tsms_password',
    ];

    private static bool $initialized = false;
    private static ?string $qamariOffsetAction = null;

    /**
     * @var array<string, array{old: mixed, new: mixed}>
     */
    private static array $pendingChanges = [];

    /**
     * Initialize AutomateWoo SMS settings compatibility hooks if the plugin is active.
     */
    public static function init(): void
    {
        if (self::$initialized || !self::isPluginActive()) {
            return;
        }
        self::$initialized = true;

        add_action('admin_post_automatewoo_sms_update_qamari_offset', [self::class, 'captureQamariOffsetAction'], 5);
        add_action('updated_option', [self::class, 'onOptionUpdated'], 10, 3);
        add_action('added_option', [self::class, 'onOptionAdded'], 10, 2);
        add_action('deleted_option', [self::class, 'onOptionDeleted'], 10, 1);
        add_action('shutdown', [self::class, 'flushPendingChanges'], 5);
    }

    /**
     * Check whether AutomateWoo SMS is currently loaded.
     */
    public static function isPluginActive(): bool
    {
        return defined('AUTOMATEWOO_SMS_VERSION') || function_exists('automatewoo_sms_init');
    }

    /**
     * Reset in-memory request state (primarily for automated tests).
     */
    public static function resetState(): void
    {
        self::$qamariOffsetAction = null;
        self::$pendingChanges = [];
    }

    /**
     * Capture the requested Lunar Calendar offset action when submitted from WP Admin.
     */
    public static function captureQamariOffsetAction(): void
    {
        if (!function_exists('current_user_can') || (!current_user_can('manage_woocommerce') && !current_user_can('manage_options'))) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified immediately below.
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field((string) wp_unslash($_POST['_wpnonce'])) : '';
        if ($nonce === '' || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, 'automatewoo_sms_qamari_offset_nonce')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; sanitized via sanitize_key().
        $rawAction = isset($_POST['offset_action']) && is_string($_POST['offset_action']) ? sanitize_key((string) wp_unslash($_POST['offset_action'])) : '';
        if ($rawAction !== '') {
            self::$qamariOffsetAction = $rawAction;
        }
    }

    /**
     * Track updated AutomateWoo SMS settings options.
     */
    public static function onOptionUpdated(string $option, mixed $oldValue, mixed $newValue): void
    {
        if (!self::isTrackedOption($option) || $oldValue === $newValue) {
            return;
        }

        self::$pendingChanges[$option] = [
            'old' => self::formatOptionValue($option, $oldValue),
            'new' => self::formatOptionValue($option, $newValue),
        ];
    }

    /**
     * Track newly added AutomateWoo SMS settings options.
     */
    public static function onOptionAdded(string $option, mixed $value): void
    {
        if (!self::isTrackedOption($option)) {
            return;
        }

        self::$pendingChanges[$option] = [
            'old' => null,
            'new' => self::formatOptionValue($option, $value),
        ];
    }

    /**
     * Track deleted AutomateWoo SMS settings options.
     */
    public static function onOptionDeleted(string $option): void
    {
        if (!self::isTrackedOption($option)) {
            return;
        }

        self::$pendingChanges[$option] = [
            'old' => '[DELETED]',
            'new' => null,
        ];
    }

    /**
     * Flush buffered AutomateWoo SMS settings changes at request shutdown.
     */
    public static function flushPendingChanges(): void
    {
        if (empty(self::$pendingChanges)) {
            return;
        }

        $changes = self::$pendingChanges;
        $offsetAction = self::$qamariOffsetAction;
        self::$pendingChanges = [];
        self::$qamariOffsetAction = null;

        $count = count($changes);
        if ($count === 1) {
            $optionKey = (string) array_key_first($changes);
            $message = sprintf(
                /* translators: %s: option name */
                __('AutomateWoo SMS setting updated: %s', 'fardara-central-logger'),
                $optionKey
            );
        } else {
            $message = sprintf(
                /* translators: %d: count of changed options */
                __('AutomateWoo SMS settings updated (%d options changed)', 'fardara-central-logger'),
                $count
            );
        }

        $context = [
            'event' => 'settings_updated',
            'changed_count' => $count,
            'changes' => $changes,
        ];
        if ($offsetAction !== null && isset($changes['automatewoo_sms_qamari_day_offset'])) {
            $context['offset_action'] = $offsetAction;
        }

        LogManager::log(self::SOURCE_SLUG, LogLevel::INFO, $message, $context, LogCategory::ADMIN);
    }

    private static function isTrackedOption(string $option): bool
    {
        return in_array($option, self::SETTINGS_OPTIONS, true);
    }

    private static function formatOptionValue(string $option, mixed $value): mixed
    {
        if (in_array($option, self::SENSITIVE_OPTIONS, true) || Privacy::isSensitiveKey($option)) {
            return ($value === '' || $value === null) ? '' : '[REDACTED]';
        }

        return $value;
    }
}
