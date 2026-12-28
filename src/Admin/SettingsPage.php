<?php

declare(strict_types=1);

namespace WicketAORM\Admin;

use WicketAORM\Services\MatchingService;
use WicketAORM\Services\MergeRules;
use WicketAORM\Services\SyncService;
use WicketAORM\Services\SyncJobRunner;

/**
 * WordPress Settings API integration for AORM.
 *
 * Registers the `wicket_aorm_settings` option and its sanitization callback.
 * All AORM settings are stored as a single serialized array in wp_options.
 *
 * Keys stored in the option:
 *   - member_upload_individual      (bool) show the Add Individual upload path, default true
 *   - member_upload_bulk_csv        (bool) show the Bulk Upload path, default true
 *   - roster_type, base_member_role, relationship_type,
 *     protected_relationship_types, email_address_type, phone_number_type,
 *     phone_match_type, security_roles, sync_batch_size, cleanup_ttl_days,
 *     merge_rules — stored legacy keys. The Roster Manager plan moved their
 *     editing surface to account-centre roster configurations (M1 T4 key
 *     map); AORM keeps reading them as the legacy fallback and sanitize()
 *     preserves their stored values when the settings form posts.
 *
 * @see AORM-11.2
 */
class SettingsPage
{
    /** Option group used in settings_fields() and register_setting(). */
    public const OPTION_GROUP = 'wicket_aorm_settings_group';

    /** wp_options key — matches the key used throughout SyncService / SyncJobRunner. */
    public const OPTION_NAME = 'wicket_aorm_settings';

    /** Settings page slug — matches the submenu registered in MenuPage. */
    public const PAGE_SLUG = 'wicket-aorm-settings';

    // -------------------------------------------------------------------------
    // Valid values
    // -------------------------------------------------------------------------

    /** Allowed roster_type values. */
    public const VALID_ROSTER_TYPES = [
        SyncService::ROSTER_TYPE_RELATIONSHIP,
        SyncService::ROSTER_TYPE_DIRECT_ASSIGNMENT,
    ];

    /** Default sync batch size — mirrors SyncJobRunner::DEFAULT_BATCH_SIZE. */
    public const DEFAULT_BATCH_SIZE = SyncJobRunner::DEFAULT_BATCH_SIZE;

    /** Default number of days before completed staged records are purged. */
    public const DEFAULT_CLEANUP_TTL_DAYS = 30;

    // -------------------------------------------------------------------------
    // Section / field IDs
    // -------------------------------------------------------------------------

    /** Section — Member uploads (shared options). */
    public const SECTION_MEMBER_UPLOADS = 'aorm_section_member_uploads';

    /** Field ID for the individual-add upload toggle. */
    public const FIELD_MEMBER_UPLOAD_INDIVIDUAL = 'aorm_field_member_upload_individual';

    /** Field ID for the bulk CSV upload toggle. */
    public const FIELD_MEMBER_UPLOAD_BULK_CSV = 'aorm_field_member_upload_bulk_csv';

    /** Settings key: show the Add Individual path on the roster upload tab. */
    public const KEY_MEMBER_UPLOAD_INDIVIDUAL = 'member_upload_individual';

    /** Settings key: show the Bulk Upload path on the roster upload tab. */
    public const KEY_MEMBER_UPLOAD_BULK_CSV = 'member_upload_bulk_csv';

    /**
     * Whether the Add Individual upload path is enabled (default true).
     */
    public static function memberUploadIndividualEnabled(): bool
    {
        $options = (array) get_option(self::OPTION_NAME, []);

        return array_key_exists(self::KEY_MEMBER_UPLOAD_INDIVIDUAL, $options)
            ? (bool) $options[self::KEY_MEMBER_UPLOAD_INDIVIDUAL]
            : true;
    }

    /**
     * Whether the Bulk Upload path is enabled (default true).
     */
    public static function memberUploadBulkCsvEnabled(): bool
    {
        $options = (array) get_option(self::OPTION_NAME, []);

        return array_key_exists(self::KEY_MEMBER_UPLOAD_BULK_CSV, $options)
            ? (bool) $options[self::KEY_MEMBER_UPLOAD_BULK_CSV]
            : true;
    }

    // -------------------------------------------------------------------------
    // Registration
    // -------------------------------------------------------------------------

    /**
     * Hook this method to admin_init to register all AORM settings.
     *
     * Registers the single `wicket_aorm_settings` option with a sanitization
     * callback that validates and coerces every known sub-key. Unknown keys are
     * stripped so that the stored array remains well-defined.
     */
    public function registerSettings(): void
    {
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_NAME,
            [
                'type'              => 'array',
                'description'       => 'AORM plugin settings',
                'sanitize_callback' => [$this, 'sanitize'],
                'default'           => [],
            ],
        );
    }

    /**
     * Register all settings sections and fields for the AORM settings page.
     *
     * Designed to be called on admin_init alongside registerSettings() so that
     * WordPress knows about all sections/fields before do_settings_sections()
     * is called from the settings page render callback.
     *
     * @see AORM-11.3
     */
    public function registerSections(): void
    {
        // Shared options only. The roster behaviour settings moved to
        // account-centre roster configurations (plan M1 T4 key map); AORM
        // still reads the stored legacy values as the fallback for unbound
        // orgs, and sanitize() preserves them when this form posts.
        add_settings_section(
            self::SECTION_MEMBER_UPLOADS,
            __('Member Uploads', 'wicket-aorm'),
            [$this, 'renderMemberUploadsSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_MEMBER_UPLOAD_INDIVIDUAL,
            __('Add Individual', 'wicket-aorm'),
            [$this, 'renderMemberUploadIndividualField'],
            self::PAGE_SLUG,
            self::SECTION_MEMBER_UPLOADS,
            ['label_for' => self::FIELD_MEMBER_UPLOAD_INDIVIDUAL],
        );

        add_settings_field(
            self::FIELD_MEMBER_UPLOAD_BULK_CSV,
            __('Bulk CSV Upload', 'wicket-aorm'),
            [$this, 'renderMemberUploadBulkCsvField'],
            self::PAGE_SLUG,
            self::SECTION_MEMBER_UPLOADS,
            ['label_for' => self::FIELD_MEMBER_UPLOAD_BULK_CSV],
        );
    }

    // -------------------------------------------------------------------------
    // Section / field render callbacks
    // -------------------------------------------------------------------------

    public function renderMemberUploadsSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose which upload paths the roster upload tab offers. Roster behaviour settings now live on each account-centre roster configuration.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    public function renderMemberUploadIndividualField(): void
    {
        $this->renderToggleField(
            self::FIELD_MEMBER_UPLOAD_INDIVIDUAL,
            self::KEY_MEMBER_UPLOAD_INDIVIDUAL,
            self::memberUploadIndividualEnabled(),
            __('Let admins add a single member from the roster upload tab.', 'wicket-aorm'),
        );
    }

    public function renderMemberUploadBulkCsvField(): void
    {
        $this->renderToggleField(
            self::FIELD_MEMBER_UPLOAD_BULK_CSV,
            self::KEY_MEMBER_UPLOAD_BULK_CSV,
            self::memberUploadBulkCsvEnabled(),
            __('Let admins upload a CSV file from the roster upload tab.', 'wicket-aorm'),
        );
    }

    private function renderToggleField(string $fieldId, string $key, bool $checked, string $help): void
    {
        printf(
            '<input type="hidden" name="%1$s[%2$s]" value="0" /><label><input type="checkbox" id="%3$s" name="%1$s[%2$s]" value="1" %4$s /> %5$s</label><p class="description">%6$s</p>',
            esc_attr(self::OPTION_NAME),
            esc_attr($key),
            esc_attr($fieldId),
            checked($checked, true, false),
            esc_html__('Enabled', 'wicket-aorm'),
            esc_html($help),
        );
    }

    // -------------------------------------------------------------------------
    // Sanitization
    // -------------------------------------------------------------------------

    /**
     * Sanitize the raw settings array submitted via the WP Settings form.
     *
     * Called by WordPress when the option is saved. Returns a clean array
     * containing only the recognized keys, each coerced to its expected type
     * and validated against allowed values where applicable.
     *
     * On validation errors an admin notice is added via add_settings_error()
     * and the previous valid value is preserved for that key.
     *
     * @param  mixed $raw Raw $_POST value (may not be an array).
     * @return array<string, mixed> Sanitized settings array.
     */
    public function sanitize(mixed $raw): array
    {
        $raw  = is_array($raw) ? $raw : [];
        $prev = (array) get_option(self::OPTION_NAME, []);
        $out  = [];

        // ── member upload toggles (shared options) ────────────────────────
        foreach ([self::KEY_MEMBER_UPLOAD_INDIVIDUAL, self::KEY_MEMBER_UPLOAD_BULK_CSV] as $toggle) {
            $out[$toggle] = array_key_exists($toggle, $raw)
                ? filter_var($raw[$toggle], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($prev[$toggle] ?? true);
        }

        // ── Legacy roster behaviour keys (moved to ACC configs, M1 T4) ────
        // The settings form no longer posts them. They are kept only when
        // already stored (or posted by an old client), never fabricated:
        // a fresh site must not get default values that would look like
        // real AORM settings to the account-centre migration.
        $legacy = [
            'roster_type' => fn (mixed $v): ?string => in_array((string) $v, self::VALID_ROSTER_TYPES, true)
                ? (string) $v
                : null,
            SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE => fn (mixed $v): string => sanitize_text_field((string) $v),
            SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE => fn (mixed $v): string => sanitize_key((string) $v),
            SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES => fn (mixed $v): array => $this->sanitizeSlugList($v),
            'email_address_type' => fn (mixed $v): string => sanitize_text_field((string) $v),
            'phone_number_type' => fn (mixed $v): string => sanitize_text_field((string) $v),
            MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE => fn (mixed $v): string => sanitize_text_field((string) $v),
            'security_roles' => fn (mixed $v): array => $this->sanitizeSlugList($v),
        ];

        foreach ($legacy as $key => $sanitize) {
            if (array_key_exists($key, $raw)) {
                $value = $sanitize($raw[$key]);

                if ($value !== null) {
                    $out[$key] = $value;
                } elseif (array_key_exists($key, $prev)) {
                    $out[$key] = $prev[$key];
                }

                continue;
            }

            if (array_key_exists($key, $prev)) {
                $out[$key] = $sanitize($prev[$key]);
            }
        }

        foreach (['sync_batch_size' => self::DEFAULT_BATCH_SIZE, 'cleanup_ttl_days' => self::DEFAULT_CLEANUP_TTL_DAYS] as $key => $default) {
            if (array_key_exists($key, $raw)) {
                $value = (int) $raw[$key];

                if ($value > 0) {
                    $out[$key] = $value;
                } else {
                    add_settings_error(
                        self::OPTION_NAME,
                        'invalid_' . $key,
                        __('This setting must be a positive integer. Reverting to previous value.', 'wicket-aorm'),
                    );

                    if (array_key_exists($key, $prev)) {
                        $out[$key] = (int) $prev[$key];
                    }
                }

                continue;
            }

            if (array_key_exists($key, $prev)) {
                $out[$key] = (int) $prev[$key];
            }
        }

        if (array_key_exists(MergeRules::SETTINGS_KEY, $raw)) {
            $out[MergeRules::SETTINGS_KEY] = $this->sanitizeMergeRules(
                $raw[MergeRules::SETTINGS_KEY] ?? null,
                $prev[MergeRules::SETTINGS_KEY] ?? [],
            );
        } elseif (array_key_exists(MergeRules::SETTINGS_KEY, $prev)) {
            $out[MergeRules::SETTINGS_KEY] = MergeRules::normalize($prev[MergeRules::SETTINGS_KEY]);
        }

        return $out;
    }

    /**
     * Sanitize the submitted merge rules against the previously saved ones.
     *
     * Always returns a complete field => rule map. A valid submitted rule is
     * kept; a missing or invalid one keeps the previous rule (itself
     * normalized, so it falls back to 'imported'). Unknown fields are dropped.
     *
     * @param mixed $raw  Submitted wicket_aorm_settings[merge_rules].
     * @param mixed $prev Previously stored wicket_aorm_settings[merge_rules].
     * @return array<string, string>
     *
     * @see AORM-11.11
     */
    private function sanitizeMergeRules(mixed $raw, mixed $prev): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = MergeRules::normalize($prev);

        foreach (MergeRules::FIELDS as $field) {
            if (! array_key_exists($field, $raw) || ! is_string($raw[$field])) {
                continue;
            }

            $rule = sanitize_text_field($raw[$field]);

            if (in_array($rule, MergeRules::VALID_RULES, true)) {
                $out[$field] = $rule;
            }
        }

        return $out;
    }

    /**
     * Coerce a raw slug-list value into a clean array of unique, non-empty slugs.
     *
     * Accepts either a comma-separated string (the free-text inputs used by the
     * security_roles and protected_relationship_types fields) or an array
     * (e.g. a value already stored in the option before this format changed).
     * Each entry is sanitized via sanitize_text_field(), trimmed, deduplicated,
     * and empty entries are dropped.
     *
     * @param  mixed $raw
     * @return string[]
     */
    private function sanitizeSlugList(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(
            array_unique(
                array_filter(
                    array_map(
                        static fn (string $s): string => sanitize_text_field(trim($s)),
                        array_map('strval', $items),
                    ),
                    static fn (string $s): bool => $s !== '',
                ),
            ),
        );
    }
}
