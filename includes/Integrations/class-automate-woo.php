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
 * Built-in compatibility integration for AutomateWoo.
 *
 * Bootstraps workflow lifecycle tracking and admin manual-run / tools tracking,
 * and logs AutomateWoo settings modifications while excluding internal runtime options.
 */
final class AutomateWoo
{
    public const SOURCE_SLUG = 'automatewoo';

    /**
     * Allowlist of user-configurable AutomateWoo settings options.
     *
     * @var string[]
     */
    private const SETTINGS_OPTIONS = [
        'automatewoo_optin_mode',
        'automatewoo_enable_checkout_optin',
        'automatewoo_enable_account_signup_optin',
        'automatewoo_optin_checkbox_text',
        'automatewoo_session_tracking_enabled',
        'automatewoo_session_tracking_requires_cookie_consent',
        'automatewoo_session_tracking_consent_cookie_name',
        'automatewoo_enable_presubmit_data_capture',
        'automatewoo_guest_email_capture_scope',
        'automatewoo_communication_preferences_page_id',
        'automatewoo_communication_signup_page_id',
        'automatewoo_enable_communication_account_tab',
        'automatewoo_communication_page_legal_text',
        'automatewoo_email_from_name',
        'automatewoo_email_from_address',
        'automatewoo_conversion_window',
        'automatewoo_click_tracking_limit',
        'automatewoo_clean_expired_coupons',
        'automatewoo_log_retention_months',
        'automatewoo_delete_data_on_uninstall',
        'automatewoo_abandoned_cart_enabled',
        'automatewoo_abandoned_cart_timeout',
        'automatewoo_abandoned_cart_includes_pending_orders',
        'automatewoo_clear_inactive_carts_after',
        'automatewoo_mailchimp_integration_enabled',
        'automatewoo_mailchimp_api_key',
        'automatewoo_campaign_monitor_enabled',
        'automatewoo_campaign_monitor_api_key',
        'automatewoo_campaign_monitor_client_id',
        'automatewoo_active_campaign_integration_enabled',
        'automatewoo_active_campaign_api_url',
        'automatewoo_active_campaign_api_key',
        'automatewoo_twilio_integration_enabled',
        'automatewoo_twilio_from',
        'automatewoo_twilio_auth_id',
        'automatewoo_twilio_auth_token',
        'automatewoo_twilio_log_sent_sms',
        'automatewoo_bitly_api',
        'automatewoo_bitly_shorten_sms_links',
        'automatewoo_enable_background_system_check',
        'automatewoo_non_production_workflow_override',
    ];

    /**
     * Sensitive credential options always redacted before logging.
     *
     * @var string[]
     */
    private const SENSITIVE_OPTIONS = [
        'automatewoo_mailchimp_api_key',
        'automatewoo_campaign_monitor_api_key',
        'automatewoo_active_campaign_api_key',
        'automatewoo_twilio_auth_token',
        'automatewoo_bitly_api',
    ];

    /**
     * Internal/runtime AutomateWoo options never treated as settings changes.
     *
     * @var string[]
     */
    private const IGNORED_OPTIONS = [
        'automatewoo_active_triggers',
        'automatewoo_admin_notices',
        'automatewoo_version',
        'automatewoo_file_version',
        'automatewoo_midnight_cron_last_run',
        'automatewoo_products_last_on_sale',
        'automatewoo_gmt_offset',
        'automatewoo_update_items',
    ];

    private static bool $initialized = false;
    private static ?string $activeSettingsTab = null;

    /**
     * @var array<string, array{old: mixed, new: mixed}>
     */
    private static array $pendingSettingChanges = [];

    /**
     * Initialize AutomateWoo compatibility hooks if AutomateWoo is active.
     */
    public static function init(): void
    {
        if (self::$initialized || !self::isPluginActive()) {
            return;
        }
        self::$initialized = true;

        AutomateWooWorkflowTracker::init();
        AutomateWooActionTracker::init();

        add_action('wp_loaded', [self::class, 'detectSettingsSaveRequest'], 5);
        add_action('updated_option', [self::class, 'onOptionUpdated'], 10, 3);
        add_action('added_option', [self::class, 'onOptionAdded'], 10, 2);
        add_action('shutdown', [self::class, 'flushPendingSettings'], 5);
    }

    /**
     * Check whether AutomateWoo is currently loaded.
     */
    public static function isPluginActive(): bool
    {
        return class_exists('AutomateWoo') || function_exists('AW');
    }

    /**
     * Reset in-memory request state (primarily for automated tests).
     */
    public static function resetState(): void
    {
        self::$activeSettingsTab = null;
        self::$pendingSettingChanges = [];
        AutomateWooWorkflowTracker::resetState();
        AutomateWooActionTracker::resetState();
    }

    /**
     * Detect authenticated AutomateWoo settings form submission before AutomateWoo saves options.
     */
    public static function detectSettingsSaveRequest(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below.
        if (empty($_POST) || self::readRequestString('action') !== 'automatewoo-settings') {
            return;
        }
        if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = self::readRequestString('_wpnonce');
        if ($nonce === '' || !function_exists('wp_verify_nonce') || !wp_verify_nonce($nonce, 'automatewoo-settings')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; value sanitized via sanitize_key().
        $rawTab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : '';
        self::$activeSettingsTab = $rawTab !== '' ? $rawTab : 'general';
    }

    /**
     * Track updated AutomateWoo setting options.
     */
    public static function onOptionUpdated(string $option, mixed $oldValue, mixed $newValue): void
    {
        if (!self::shouldTrackOption($option) || $oldValue === $newValue) {
            return;
        }

        self::$pendingSettingChanges[$option] = [
            'old' => self::formatOptionValue($option, $oldValue),
            'new' => self::formatOptionValue($option, $newValue),
        ];
    }

    /**
     * Track newly added AutomateWoo setting options.
     */
    public static function onOptionAdded(string $option, mixed $value): void
    {
        if (!self::shouldTrackOption($option)) {
            return;
        }

        self::$pendingSettingChanges[$option] = [
            'old' => null,
            'new' => self::formatOptionValue($option, $value),
        ];
    }

    /**
     * Flush grouped AutomateWoo settings changes at request shutdown.
     */
    public static function flushPendingSettings(): void
    {
        if (empty(self::$pendingSettingChanges)) {
            return;
        }

        $changes = self::$pendingSettingChanges;
        $tab = self::$activeSettingsTab;
        self::$pendingSettingChanges = [];
        self::$activeSettingsTab = null;

        $count = count($changes);
        if ($count === 1) {
            /* translators: %s: option name */
            $message = sprintf(__('AutomateWoo setting updated: %s', 'fardara-central-logger'), (string) array_key_first($changes));
        } elseif ($tab !== null) {
            /* translators: 1: settings tab name, 2: count of changed options */
            $message = sprintf(__('AutomateWoo settings updated on "%1$s" tab (%2$d options changed)', 'fardara-central-logger'), $tab, $count);
        } else {
            /* translators: %d: count of changed options */
            $message = sprintf(__('AutomateWoo settings updated (%d options changed)', 'fardara-central-logger'), $count);
        }

        $context = ['event' => 'settings_updated', 'changed_count' => $count, 'changes' => $changes];
        if ($tab !== null) {
            $context['settings_tab'] = $tab;
        }

        LogManager::log(self::SOURCE_SLUG, LogLevel::INFO, $message, $context, LogCategory::ADMIN);
    }

    private static function shouldTrackOption(string $option): bool
    {
        if (in_array($option, self::SETTINGS_OPTIONS, true)) {
            return true;
        }
        if (self::$activeSettingsTab === null || !str_starts_with($option, 'automatewoo_')) {
            return false;
        }

        return !in_array($option, self::IGNORED_OPTIONS, true)
            && !str_starts_with($option, '_automatewoo_admin_temp_messages_');
    }

    private static function formatOptionValue(string $option, mixed $value): mixed
    {
        if (in_array($option, self::SENSITIVE_OPTIONS, true) || Privacy::isSensitiveKey($option)) {
            return ($value === '' || $value === null) ? '' : '[REDACTED]';
        }
        return $value;
    }

    private static function readRequestString(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify nonces; value sanitized immediately.
        return (isset($_REQUEST[$key]) && is_string($_REQUEST[$key]))
            ? sanitize_text_field((string) wp_unslash($_REQUEST[$key]))
            : '';
    }
}
