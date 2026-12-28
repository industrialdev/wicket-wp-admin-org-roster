<?php

declare(strict_types=1);

namespace WicketAORM\Admin;

use WicketAORM\Services\MatchingService;
use WicketAORM\Services\MdpClient;
use WicketAORM\Services\MergeRules;
use WicketAORM\Services\SyncService;
use WicketAORM\Services\SyncJobRunner;

/**
 * WordPress Settings API integration for AORM.
 *
 * Registers the `wicket_aorm_settings` option and its sanitization callback.
 * All AORM settings are stored as a single serialized array in wp_options.
 *
 * Keys registered here:
 *   - roster_type                   (string) 'relationship' | 'direct_assignment'
 *   - base_member_role              (string) MDP role slug, e.g. 'member'
 *   - relationship_type             (string) MDP person-to-org relationship type slug ('' = Account Centre default)
 *   - protected_relationship_types  (string[]) relationship type slugs never end-dated
 *   - email_address_type            (string) e.g. 'work', 'home', 'personal'
 *   - phone_number_type             (string) e.g. 'work', 'home', 'mobile'
 *   - phone_match_type              (string) e.g. '', 'work', 'home', 'mobile' ('' = Any type)
 *   - security_roles                (string[]) array of MDP role slug strings
 *   - sync_batch_size               (int) positive integer, default 50
 *   - cleanup_ttl_days              (int) positive integer, default 30
 *   - merge_rules                   (array<string, string>) field => 'imported' | 'original'
 *                                   for first_name/last_name/email/phone/title (AORM-11.11)
 *
 * base_member_role and protected_relationship_types were previously read from
 * the wicket-wp-account-centre plugin's OrgManConfig; they moved to AORM's own
 * settings so the plugin no longer depends on that config for sync behaviour.
 *
 * @see AORM-11.2
 */
class SettingsPage
{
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

    /** Section 1 — Roster type. */
    public const SECTION_ROSTER_TYPE = 'aorm_section_roster_type';

    /** Field ID for the roster_type select. */
    public const FIELD_ROSTER_TYPE = 'aorm_field_roster_type';

    /**
     * Section 2 — Relationship config.
     *
     * Restored in AORM-11.13 (previously removed in AORM-11.12 because it had
     * nothing to configure — the relationship-path settings were sourced from
     * the wicket-wp-account-centre plugin's OrgManConfig at the time). Now
     * hosts the base member role and protected relationship types settings
     * that moved off OrgManConfig and onto AORM's own settings page.
     */
    public const SECTION_RELATIONSHIP_CONFIG = 'aorm_section_relationship_config';

    /** Field ID for the base_member_role text input. */
    public const FIELD_BASE_MEMBER_ROLE = 'aorm_field_base_member_role';

    /**
     * Element ID of the cascading-roster helper notice rendered under the
     * base member role field. Toggled client-side when the Roster Type
     * select changes.
     */
    public const BASE_MEMBER_ROLE_CASCADE_NOTICE_ID = 'aorm_base_member_role_cascade_notice';

    /** Field ID for the relationship_type select. */
    public const FIELD_RELATIONSHIP_TYPE = 'aorm_field_relationship_type';

    /** Field ID for the protected_relationship_types text input. */
    public const FIELD_PROTECTED_RELATIONSHIP_TYPES = 'aorm_field_protected_relationship_types';

    /**
     * Section 3 — Security roles.
     *
     * Additional MDP role slugs (beyond the base member role) that are applied
     * to every synced roster member via applyPersonOrgRoles(). Entered as a
     * free-text, comma-separated list of role slugs rather than a checkbox
     * list, since AORM no longer sources a role-label list from OrgManConfig.
     *
     * @see AORM-11.6
     */
    public const SECTION_SECURITY_ROLES = 'aorm_section_security_roles';

    /** Field ID for the security_roles text input. */
    public const FIELD_SECURITY_ROLES = 'aorm_field_security_roles';

    /**
     * Section 4 — Default email type.
     *
     * Stores the MDP `email_type` value used when creating or updating a
     * person's email address during a roster sync. Available options are
     * fetched from the MDP schema definitions endpoint; the field falls back
     * to the well-known set ('work', 'home', 'personal') when the MDP is
     * unavailable.
     *
     * @see AORM-11.7
     */
    public const SECTION_EMAIL_TYPE = 'aorm_section_email_type';

    /** Field ID for the email_address_type select. */
    public const FIELD_EMAIL_TYPE = 'aorm_field_email_type';

    /**
     * Section 5 — Default phone type.
     *
     * Stores the MDP `phone_type` value used when creating or updating a
     * person's phone number during a roster sync. Available options are
     * fetched from the MDP schema definitions endpoint; the field falls back
     * to the well-known set ('work', 'home', 'mobile') when the MDP is
     * unavailable.
     *
     * @see AORM-11.8
     */
    public const SECTION_PHONE_TYPE = 'aorm_section_phone_type';

    /** Field ID for the phone_number_type select. */
    public const FIELD_PHONE_TYPE = 'aorm_field_phone_type';

    /**
     * Section 6 — Phone Match Type.
     *
     * Stores the MDP `phone_type` that MDP candidate matching/searching is
     * restricted to, and that the "Phone" column on the Roster Assignment tab
     * and Review Match modal displays. Distinct from Section 5's
     * phone_number_type (used only when creating a phone on sync) — see
     * MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE for the full contract.
     * Options are fetched from the MDP the same way as Section 5, with an
     * additional leading "Any type" option (empty string) that preserves the
     * original unrestricted matching/display behavior.
     */
    public const SECTION_PHONE_MATCH_TYPE = 'aorm_section_phone_match_type';

    /** Field ID for the phone_match_type select. */
    public const FIELD_PHONE_MATCH_TYPE = 'aorm_field_phone_match_type';

    /**
     * Section 7 — Background job settings.
     *
     * Controls the background processing behaviour for roster sync jobs:
     *   - sync_batch_size   (int) records per job invocation, default 50
     *   - cleanup_ttl_days  (int) days before completed staged records are purged, default 30
     *
     * @see AORM-11.10
     */
    public const SECTION_BACKGROUND_JOBS = 'aorm_section_background_jobs';

    /** Field ID for the sync_batch_size number input. */
    public const FIELD_SYNC_BATCH_SIZE = 'aorm_field_sync_batch_size';

    /** Field ID for the cleanup_ttl_days number input. */
    public const FIELD_CLEANUP_TTL = 'aorm_field_cleanup_ttl';

    /**
     * Section 8 — Sync merge logic.
     *
     * One select per imported field (first name, last name, email, phone,
     * title) choosing which value wins when an imported row is synced to an
     * MDP person: the imported value, or the original MDP value. Stored under
     * wicket_aorm_settings[merge_rules]; see MergeRules for the semantics.
     *
     * @see AORM-11.11
     */
    public const SECTION_MERGE_RULES = 'aorm_section_merge_rules';

    /**
     * Field ID prefix for the merge rule selects — the full ID is this prefix
     * followed by the MergeRules field key, e.g. "aorm_field_merge_rule_email".
     */
    public const FIELD_MERGE_RULE_PREFIX = 'aorm_field_merge_rule_';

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
        // ── Section 1: Roster Type ────────────────────────────────────────
        add_settings_section(
            self::SECTION_ROSTER_TYPE,
            __('Roster Type', 'wicket-aorm'),
            [$this, 'renderRosterTypeSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_ROSTER_TYPE,
            __('Roster type', 'wicket-aorm'),
            [$this, 'renderRosterTypeField'],
            self::PAGE_SLUG,
            self::SECTION_ROSTER_TYPE,
            ['label_for' => self::FIELD_ROSTER_TYPE],
        );

        // ── Section 2: Relationship Config ────────────────────────────────
        // Base member role and protected relationship types used by the
        // Relationship sync path (and by the base member role application
        // shared with the Direct Assignment path). Previously sourced from
        // OrgManConfig; now AORM's own settings.
        add_settings_section(
            self::SECTION_RELATIONSHIP_CONFIG,
            __('Relationship Config', 'wicket-aorm'),
            [$this, 'renderRelationshipConfigSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_BASE_MEMBER_ROLE,
            __('Base member role', 'wicket-aorm'),
            [$this, 'renderBaseMemberRoleField'],
            self::PAGE_SLUG,
            self::SECTION_RELATIONSHIP_CONFIG,
            ['label_for' => self::FIELD_BASE_MEMBER_ROLE],
        );

        add_settings_field(
            self::FIELD_RELATIONSHIP_TYPE,
            __('Relationship type', 'wicket-aorm'),
            [$this, 'renderRelationshipTypeField'],
            self::PAGE_SLUG,
            self::SECTION_RELATIONSHIP_CONFIG,
            ['label_for' => self::FIELD_RELATIONSHIP_TYPE],
        );

        add_settings_field(
            self::FIELD_PROTECTED_RELATIONSHIP_TYPES,
            __('Protected relationship types', 'wicket-aorm'),
            [$this, 'renderProtectedRelationshipTypesField'],
            self::PAGE_SLUG,
            self::SECTION_RELATIONSHIP_CONFIG,
            ['label_for' => self::FIELD_PROTECTED_RELATIONSHIP_TYPES],
        );

        // ── Section 3: Security Roles (AORM-11.6) ────────────────────────
        // Additional roles (beyond the base member role above) that are
        // applied to every synced roster member. Entered as a free-text list
        // of role slugs rather than sourced from OrgManConfig.
        add_settings_section(
            self::SECTION_SECURITY_ROLES,
            __('Security Roles', 'wicket-aorm'),
            [$this, 'renderSecurityRolesSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_SECURITY_ROLES,
            __('Additional security roles', 'wicket-aorm'),
            [$this, 'renderSecurityRolesField'],
            self::PAGE_SLUG,
            self::SECTION_SECURITY_ROLES,
        );

        // ── Section 4: Default Email Type (AORM-11.7) ────────────────────
        // The MDP email_type used when creating or adding an email to a person
        // record during a sync. Available options are fetched from the MDP at
        // render time, with a fallback to the well-known set.
        add_settings_section(
            self::SECTION_EMAIL_TYPE,
            __('Default Email Type', 'wicket-aorm'),
            [$this, 'renderEmailTypeSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_EMAIL_TYPE,
            __('Default email type', 'wicket-aorm'),
            [$this, 'renderEmailTypeField'],
            self::PAGE_SLUG,
            self::SECTION_EMAIL_TYPE,
            ['label_for' => self::FIELD_EMAIL_TYPE],
        );

        // ── Section 5: Default Phone Type (AORM-11.8) ────────────────────
        // The MDP phone_type used when creating or adding a phone number to a
        // person record during a sync. Available options are fetched from the MDP
        // at render time, with a fallback to the well-known set.
        add_settings_section(
            self::SECTION_PHONE_TYPE,
            __('Default Phone Type', 'wicket-aorm'),
            [$this, 'renderPhoneTypeSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_PHONE_TYPE,
            __('Default phone type', 'wicket-aorm'),
            [$this, 'renderPhoneTypeField'],
            self::PAGE_SLUG,
            self::SECTION_PHONE_TYPE,
            ['label_for' => self::FIELD_PHONE_TYPE],
        );

        // ── Section 6: Phone Match Type ───────────────────────────────────
        // The MDP phone_type that candidate matching/searching is restricted
        // to, and that the Roster Assignment tab / Review Match modal use to
        // label and populate the "Phone" column. "Any type" (empty string)
        // preserves the original unrestricted behavior.
        add_settings_section(
            self::SECTION_PHONE_MATCH_TYPE,
            __('Phone Match Type', 'wicket-aorm'),
            [$this, 'renderPhoneMatchTypeSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_PHONE_MATCH_TYPE,
            __('Phone match type', 'wicket-aorm'),
            [$this, 'renderPhoneMatchTypeField'],
            self::PAGE_SLUG,
            self::SECTION_PHONE_MATCH_TYPE,
            ['label_for' => self::FIELD_PHONE_MATCH_TYPE],
        );

        // ── Section 7: Background Job Settings (AORM-11.10) ──────────────
        // Controls sync batch size and how long completed staged records are
        // retained before a cleanup job purges them.
        add_settings_section(
            self::SECTION_BACKGROUND_JOBS,
            __('Background Job Settings', 'wicket-aorm'),
            [$this, 'renderBackgroundJobsSectionDescription'],
            self::PAGE_SLUG,
        );

        add_settings_field(
            self::FIELD_SYNC_BATCH_SIZE,
            __('Sync batch size', 'wicket-aorm'),
            [$this, 'renderSyncBatchSizeField'],
            self::PAGE_SLUG,
            self::SECTION_BACKGROUND_JOBS,
            ['label_for' => self::FIELD_SYNC_BATCH_SIZE],
        );

        add_settings_field(
            self::FIELD_CLEANUP_TTL,
            __('Staged record retention (days)', 'wicket-aorm'),
            [$this, 'renderCleanupTtlField'],
            self::PAGE_SLUG,
            self::SECTION_BACKGROUND_JOBS,
            ['label_for' => self::FIELD_CLEANUP_TTL],
        );

        // ── Section 8: Sync Merge Logic (AORM-11.11) ─────────────────────
        // Per-field choice of imported value vs original MDP value when an
        // imported row is synced to a person. One row per field so each
        // select gets its own <label for>.
        add_settings_section(
            self::SECTION_MERGE_RULES,
            __('Sync Merge Logic', 'wicket-aorm'),
            [$this, 'renderMergeRulesSectionDescription'],
            self::PAGE_SLUG,
        );

        foreach ($this->mergeRuleFieldLabels() as $field => $label) {
            add_settings_field(
                self::FIELD_MERGE_RULE_PREFIX . $field,
                $label,
                [$this, 'renderMergeRuleField'],
                self::PAGE_SLUG,
                self::SECTION_MERGE_RULES,
                [
                    'label_for' => self::FIELD_MERGE_RULE_PREFIX . $field,
                    'field'     => $field,
                ],
            );
        }
        // ── Member Uploads (shared options, Roster Manager M3) ────────────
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
        );

        add_settings_field(
            self::FIELD_MEMBER_UPLOAD_BULK_CSV,
            __('Bulk Upload', 'wicket-aorm'),
            [$this, 'renderMemberUploadBulkCsvField'],
            self::PAGE_SLUG,
            self::SECTION_MEMBER_UPLOADS,
        );

    }

    // -------------------------------------------------------------------------
    // Section / field render callbacks
    // -------------------------------------------------------------------------

    /**
     * Render the introductory description for Section 1 (Roster Type).
     *
     * @see AORM-11.3
     */
    public function renderRosterTypeSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose how members are associated with an organization in the MDP. This setting determines the sync path used when uploading a roster.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the roster_type <select> field.
     *
     * Reads the currently-stored value from wp_options so the control reflects
     * the saved configuration on page load. Defaults to "relationship" when no
     * value has been saved yet.
     *
     * Both roster types are selectable: the Direct Assignment sync path
     * (AORM-9.17-9.25) is fully implemented in SyncService, so this field is
     * no longer disabled/locked to "Relationship" as it was in Phase 1.
     *
     * @see AORM-11.3
     */
    public function renderRosterTypeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (string) ($options['roster_type'] ?? SyncService::ROSTER_TYPE_RELATIONSHIP);

        $choices = [
            SyncService::ROSTER_TYPE_RELATIONSHIP      => __('Relationship', 'wicket-aorm'),
            SyncService::ROSTER_TYPE_DIRECT_ASSIGNMENT => __('Direct Assignment', 'wicket-aorm'),
        ];

        echo '<select id="' . esc_attr(self::FIELD_ROSTER_TYPE) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[roster_type]">';

        foreach ($choices as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"'
                . selected($current, $value, false) . '>'
                . esc_html($label)
                . '</option>';
        }

        echo '</select>';
        echo '<p class="description">';
        echo esc_html__(
            'Relationship manages person-to-organization relationships for the roster org; Direct Assignment manages org membership assignments instead. Changing this setting affects future syncs only — it does not retroactively convert existing roster members. The base member role is configured below; Direct Assignment reuses the same base member role and security roles settings.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 2 (Relationship Config).
     *
     * @see AORM-11.13
     */
    public function renderRelationshipConfigSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Configure the base role and protected relationship types used when syncing roster members. These apply to both the Relationship and Direct Assignment roster types.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the base_member_role text field.
     *
     * Stores a single MDP role slug (e.g. "member") under
     * wicket_aorm_settings[base_member_role]. Applied to every person synced
     * to the roster, alongside any configured security roles, via the shared
     * ensureUserAndSecurityRoles() helper in SyncService. Left empty, no base
     * role is applied.
     *
     * When the roster type is cascading (Relationship), an extra helper
     * notice warns admins/IS not to enter the member role here: the
     * cascading relationship already assigns it, so adding it again makes the
     * role appear twice in the roster table's Roles column. It is styled as a
     * WP core inline warning notice and rendered with display:none for any
     * other roster type; a small inline script
     * toggles it when the Roster Type select changes, so the guidance updates
     * before the form is saved.
     *
     * @see AORM-11.13
     */
    public function renderBaseMemberRoleField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (string) ($options[SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE] ?? '');

        echo '<input'
            . ' type="text"'
            . ' id="' . esc_attr(self::FIELD_BASE_MEMBER_ROLE) . '"'
            . ' name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE) . ']"'
            . ' value="' . esc_attr($current) . '"'
            . ' class="regular-text"'
            . '>';
        echo '<p class="description">';
        echo esc_html__(
            'MDP role slug applied to every person synced to this roster (e.g. "member"). Leave blank to apply no base role.',
            'wicket-aorm',
        );
        echo '</p>';

        $rosterType  = (string) ($options['roster_type'] ?? SyncService::ROSTER_TYPE_RELATIONSHIP);
        $isCascading = $rosterType === SyncService::ROSTER_TYPE_RELATIONSHIP;

        // WP core inline warning notice (yellow left border). The `inline`
        // class stops WP's common.js from moving it to the top of the page.
        // Hidden via inline display:none rather than the `hidden` attribute,
        // which .notice styles can override.
        echo '<div class="notice notice-warning inline aorm-cascade-member-role-notice"'
            . ' id="' . esc_attr(self::BASE_MEMBER_ROLE_CASCADE_NOTICE_ID) . '"'
            . ($isCascading ? '' : ' style="display:none"')
            . '>';
        echo '<p>';
        echo '<strong>' . esc_html__('Cascading roster (Roster Type: Relationship):', 'wicket-aorm') . '</strong> ';
        echo esc_html__(
            'Do NOT enter the member role here. The member role is assigned automatically by the cascading relationship, so adding it here makes it appear twice in the Roles column of the roster table. Use this field only for a different base role, or leave it blank.',
            'wicket-aorm',
        );
        echo '</p>';
        echo '</div>';

        // Show/hide the notice live when the Roster Type select changes.
        echo '<script>(function(){'
            . 'var s=document.getElementById("' . esc_attr(self::FIELD_ROSTER_TYPE) . '"),'
            . 'n=document.getElementById("' . esc_attr(self::BASE_MEMBER_ROLE_CASCADE_NOTICE_ID) . '");'
            . 'if(!s||!n){return;}'
            . 's.addEventListener("change",function(){'
            . 'n.style.display=s.value==="' . esc_attr(SyncService::ROSTER_TYPE_RELATIONSHIP) . '"?"":"none";'
            . '});'
            . '})();</script>';
    }

    /**
     * Render the relationship_type <select> field.
     *
     * Options are the slugs from MdpClient::getRelationshipTypes() (MDP person-to-org
     * relationship resource types, with a fallback list), shown as-is, preceded by
     * a leading "Default (<slug>)" option (empty string) naming the Account Centre
     * default type — see buildDefaultRelationshipTypeLabel(). Empty means no type
     * override is passed to ConnectionService::ensurePersonConnection(), which
     * then resolves OrgManConfig relationships.defaults.type itself — the
     * pre-existing behavior. Only used by the Relationship roster type.
     *
     * A saved slug that is no longer returned by the MDP is still rendered as
     * a selected option so saving the page doesn't silently reset it.
     */
    public function renderRelationshipTypeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (string) (
            $options[SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE] ?? SyncService::DEFAULT_RELATIONSHIP_TYPE
        );
        $types = (new MdpClient())->getRelationshipTypes();

        if ($current !== '' && ! in_array($current, $types, true)) {
            $types[] = $current;
        }

        echo '<select id="' . esc_attr(self::FIELD_RELATIONSHIP_TYPE) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE) . ']">';

        echo '<option value=""' . selected($current, '', false) . '>'
            . esc_html($this->buildDefaultRelationshipTypeLabel())
            . '</option>';

        foreach ($types as $slug) {
            echo '<option value="' . esc_attr((string) $slug) . '"'
                . selected($current, (string) $slug, false) . '>'
                . esc_html((string) $slug)
                . '</option>';
        }

        echo '</select>';
        echo '<p class="description">';
        echo esc_html__(
            'Person-to-organization relationship type created for synced members when the roster type is Relationship. "Default" uses the type configured in the Account Centre org management config. Not used by Direct Assignment.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Build the label for the relationship_type dropdown's empty ("Default") option.
     *
     * Returns "Default (<slug>)", where <slug> is the Account Centre default
     * relationship type resolved via resolveDefaultRelationshipTypeSlug(), or
     * plain "Default" when no default can be resolved.
     */
    private function buildDefaultRelationshipTypeLabel(): string
    {
        $slug = $this->resolveDefaultRelationshipTypeSlug();

        if ($slug === '') {
            return __('Default', 'wicket-aorm');
        }

        return sprintf(
            /* translators: %s: default relationship type slug */
            __('Default (%s)', 'wicket-aorm'),
            $slug,
        );
    }

    /**
     * Resolve the Account Centre default relationship type slug — the same value
     * ConnectionService::ensurePersonConnection() falls back to when AORM passes
     * no type override (OrgManConfig relationships.defaults.type).
     *
     * Returns '' when the wicket-wp-account-centre helper is unavailable or throws.
     * Protected so tests can override it without stubbing WicketORM classes.
     */
    protected function resolveDefaultRelationshipTypeSlug(): string
    {
        if (! class_exists(\WicketORM\Helpers\RelationshipHelper::class)) {
            return '';
        }

        try {
            return trim((string) \WicketORM\Helpers\RelationshipHelper::get_default_relationship_type());
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Render the protected_relationship_types text field.
     *
     * Stores a comma-separated list of relationship type slugs under
     * wicket_aorm_settings[protected_relationship_types]. Passed as $skipTypes
     * to ConnectionService::endActivePersonOrganizationConnections() so
     * relationships of these types (e.g. admin roles) are never automatically
     * end-dated when a person's relationship to another org is superseded by
     * their relationship to the roster org.
     *
     * @see AORM-11.13
     */
    public function renderProtectedRelationshipTypesField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (array) ($options[SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES] ?? []);

        echo '<input'
            . ' type="text"'
            . ' id="' . esc_attr(self::FIELD_PROTECTED_RELATIONSHIP_TYPES) . '"'
            . ' name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES) . ']"'
            . ' value="' . esc_attr(implode(', ', $current)) . '"'
            . ' class="regular-text"'
            . '>';
        echo '<p class="description">';
        echo esc_html__(
            'Comma-separated relationship type slugs (e.g. "admin, staff") that should never be automatically ended when a synced person\'s relationship to another org is superseded by their relationship to this roster org.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 3 (Security Roles).
     *
     * @see AORM-11.6
     */
    public function renderSecurityRolesSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Enter additional MDP security roles to apply to every member synced via a roster upload. These roles are applied on top of the base member role configured above.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the security_roles text field.
     *
     * Entered as a comma-separated list of MDP role slugs (e.g.
     * "org_editor, membership_manager") rather than a checkbox list — AORM no
     * longer sources a role-label list from OrgManConfig, so there is no
     * dynamic set of options to check against.
     *
     * Posts to wicket_aorm_settings[security_roles] as a single string, which
     * the sanitize() callback splits on commas and stores as a string[].
     *
     * @see AORM-11.6
     */
    public function renderSecurityRolesField(): void
    {
        $options    = (array) get_option(self::OPTION_NAME, []);
        $savedRoles = (array) ($options['security_roles'] ?? []);

        echo '<input'
            . ' type="text"'
            . ' id="' . esc_attr(self::FIELD_SECURITY_ROLES) . '"'
            . ' name="' . esc_attr(self::OPTION_NAME) . '[security_roles]"'
            . ' value="' . esc_attr(implode(', ', $savedRoles)) . '"'
            . ' class="regular-text"'
            . '>';
        echo '<p class="description">';
        echo esc_html__(
            'Comma-separated MDP role slugs. These roles will be assigned (via POST people/{uuid}/roles) to every person synced to this roster, scoped to the roster organization.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 4 (Default Email Type).
     *
     * @see AORM-11.7
     */
    public function renderEmailTypeSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose the email address type applied when creating or updating a person\'s email in the MDP during a roster sync.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the email_address_type <select> field.
     *
     * Available options are fetched from the MDP via MdpClient::getEmailTypes()
     * at render time. When the MDP is unavailable the field falls back to the
     * well-known set (work / home / personal) so the settings page is always
     * usable. The current saved value is pre-selected; defaults to
     * SyncService::DEFAULT_EMAIL_TYPE ('work') when no value has been stored.
     *
     * @see AORM-11.7
     */
    public function renderEmailTypeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $saved    = (string) ($options[SyncService::SETTINGS_KEY_EMAIL_TYPE] ?? SyncService::DEFAULT_EMAIL_TYPE);
        $client   = new MdpClient();
        $types    = $client->getEmailTypes();
        $resolved = $client->resolvePersonEmailType($saved);

        // Pre-select what sync will actually use, so saving fixes an invalid value.
        $current = $resolved;

        echo '<select id="' . esc_attr(self::FIELD_EMAIL_TYPE) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(SyncService::SETTINGS_KEY_EMAIL_TYPE) . ']">';

        foreach ($types as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"'
                . selected($current, (string) $value, false) . '>'
                . esc_html((string) $label)
                . '</option>';
        }

        echo '</select>';

        if ($resolved !== $saved) {
            $this->renderUnavailableTypeNotice(sprintf(
                /* translators: 1: saved email type slug, 2: email type label sync will use instead. */
                __('The saved email type "%1$s" is not available for person records in the MDP. Roster sync will use "%2$s" instead. Save the settings to confirm a valid type.', 'wicket-aorm'),
                $saved,
                (string) ($types[$resolved] ?? $resolved),
            ));
        }
        echo '<p class="description">';
        echo esc_html__(
            'This type is assigned to email addresses created for new person records and merge operations during a roster sync.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 5 (Default Phone Type).
     *
     * @see AORM-11.8
     */
    public function renderPhoneTypeSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose the phone number type applied when creating or updating a person\'s phone number in the MDP during a roster sync.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the phone_number_type <select> field.
     *
     * Available options are fetched from the MDP via MdpClient::getPhoneTypes()
     * at render time. When the MDP is unavailable the field falls back to the
     * well-known set (work / home / mobile) so the settings page is always
     * usable. The current saved value is pre-selected; defaults to
     * SyncService::DEFAULT_PHONE_TYPE ('work') when no value has been stored.
     *
     * @see AORM-11.8
     */
    public function renderPhoneTypeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $saved    = (string) ($options[SyncService::SETTINGS_KEY_PHONE_TYPE] ?? SyncService::DEFAULT_PHONE_TYPE);
        $client   = new MdpClient();
        $types    = $client->getPhoneTypes();
        $resolved = $client->resolvePersonPhoneType($saved);

        // Pre-select what sync will actually use, so saving fixes an invalid value.
        $current = $resolved;

        echo '<select id="' . esc_attr(self::FIELD_PHONE_TYPE) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(SyncService::SETTINGS_KEY_PHONE_TYPE) . ']">';

        foreach ($types as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"'
                . selected($current, (string) $value, false) . '>'
                . esc_html((string) $label)
                . '</option>';
        }

        echo '</select>';

        if ($resolved !== $saved) {
            $this->renderUnavailableTypeNotice(sprintf(
                /* translators: 1: saved phone type slug, 2: phone type label sync will use instead. */
                __('The saved phone type "%1$s" is not available for person records in the MDP. Roster sync will use "%2$s" instead. Save the settings to confirm a valid type.', 'wicket-aorm'),
                $saved,
                (string) ($types[$resolved] ?? $resolved),
            ));
        }
        echo '<p class="description">';
        echo esc_html__(
            'This type is assigned to phone numbers created for new person records and merge operations during a roster sync.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render an inline WP warning notice under a phone/email type <select>
     * whose saved value is not available for person records in the MDP.
     *
     * Uses the `inline` class so common.js does not relocate the notice to the
     * top of the page (same pattern as the cascade member-role notice).
     *
     * @param string $message Already-translated, unescaped message.
     */
    private function renderUnavailableTypeNotice(string $message): void
    {
        echo '<div class="notice notice-warning inline aorm-unavailable-type-notice"><p>'
            . esc_html($message)
            . '</p></div>';
    }

    /**
     * Render the introductory description for Section 6 (Phone Match Type).
     */
    public function renderPhoneMatchTypeSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose the phone number type used to match uploaded/added records against existing MDP people, and shown in the "Phone" column on the Roster Assignment tab and Review Match modal. Choose "Any type" to match on any phone number regardless of type (original behavior).',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the phone_match_type <select> field.
     *
     * Options are the same MdpClient::getPhoneTypes() set used by Section 5,
     * with a leading "Any type" option (empty string) that preserves the
     * original unrestricted matching/display behavior. The current saved
     * value is pre-selected; defaults to
     * MatchingService::DEFAULT_PHONE_MATCH_TYPE ('' / Any type) when no value
     * has been stored.
     */
    public function renderPhoneMatchTypeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (string) (
            $options[MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE] ?? MatchingService::DEFAULT_PHONE_MATCH_TYPE
        );
        $client = new MdpClient();
        $types  = $client->getPhoneTypes();

        // A saved type that is not person-applicable (e.g. organization-only)
        // can never match a person's phone. resolvePersonPhoneType() returns
        // the value unchanged when the MDP is unavailable, so no false warning
        // is shown against the fallback list. When invalid, "Any type" is
        // pre-selected (the saved slug is not among the options anyway).
        $invalid  = $current !== '' && $client->resolvePersonPhoneType($current) !== $current;
        $selected = $invalid ? '' : $current;

        echo '<select id="' . esc_attr(self::FIELD_PHONE_MATCH_TYPE) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE) . ']">';

        echo '<option value=""' . selected($selected, '', false) . '>'
            . esc_html__('Any type', 'wicket-aorm')
            . '</option>';

        foreach ($types as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"'
                . selected($selected, (string) $value, false) . '>'
                . esc_html((string) $label)
                . '</option>';
        }

        echo '</select>';

        if ($invalid) {
            $this->renderUnavailableTypeNotice(sprintf(
                /* translators: %s: saved phone match type slug. */
                __('The saved phone match type "%s" is not available for person records in the MDP, so no phone numbers will match. Choose a type (or "Any type") and save the settings.', 'wicket-aorm'),
                $current,
            ));
        }

        echo '<p class="description">';
        echo esc_html__(
            'Restricts matching to phone numbers of this type only, and shows that type\'s number (blank if the person has none) instead of the primary phone.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 7 (Background Job Settings).
     *
     * @see AORM-11.10
     */
    public function renderBackgroundJobsSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Configure how background sync jobs process roster uploads and how long staged records are retained after a sync completes.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the sync_batch_size number input.
     *
     * Determines how many staged records are processed per background job
     * invocation. Large batches finish faster but put more load on the MDP API.
     * Defaults to self::DEFAULT_BATCH_SIZE (50) when no value has been saved.
     *
     * @see AORM-11.10
     */
    public function renderSyncBatchSizeField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (int) ($options['sync_batch_size'] ?? self::DEFAULT_BATCH_SIZE);

        echo '<input'
            . ' type="number"'
            . ' id="' . esc_attr(self::FIELD_SYNC_BATCH_SIZE) . '"'
            . ' name="' . esc_attr(self::OPTION_NAME) . '[sync_batch_size]"'
            . ' value="' . esc_attr((string) $current) . '"'
            . ' min="1"'
            . ' step="1"'
            . ' class="small-text"'
            . '>';
        echo '<p class="description">';
        echo esc_html__(
            'Number of records synced per background job run. Increase for faster processing; decrease to reduce MDP API load. Default: 50.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the cleanup_ttl_days number input.
     *
     * Determines how many days completed staged records are retained in the
     * wp_wicket_aorm_staged_records table before a scheduled cleanup job purges
     * them. Defaults to self::DEFAULT_CLEANUP_TTL_DAYS (30) when no value has
     * been saved.
     *
     * @see AORM-11.10
     */
    public function renderCleanupTtlField(): void
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        $current = (int) ($options['cleanup_ttl_days'] ?? self::DEFAULT_CLEANUP_TTL_DAYS);

        echo '<input'
            . ' type="number"'
            . ' id="' . esc_attr(self::FIELD_CLEANUP_TTL) . '"'
            . ' name="' . esc_attr(self::OPTION_NAME) . '[cleanup_ttl_days]"'
            . ' value="' . esc_attr((string) $current) . '"'
            . ' min="1"'
            . ' step="1"'
            . ' class="small-text"'
            . '>';
        echo '<p class="description">';
        echo esc_html__(
            'Number of days to retain staged records after a sync completes before they are purged by the cleanup job. Default: 30.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render the introductory description for Section 8 (Sync Merge Logic).
     *
     * @see AORM-11.11
     */
    public function renderMergeRulesSectionDescription(): void
    {
        echo '<p class="description">';
        echo esc_html__(
            'Choose which value to keep for each field when an imported record is synced to a person in the MDP. "Imported value" writes the value from the uploaded file (blank cells never clear MDP data). "Original value" never overwrites an existing person, even when the MDP field is empty. A brand-new person is always created with the imported first name, last name and email, because the MDP requires them; title and phone still follow these rules.',
            'wicket-aorm',
        );
        echo '</p>';
    }

    /**
     * Render one merge rule <select> (Imported value / Original value).
     *
     * Called once per MergeRules field via add_settings_field(); the field key
     * arrives in $args['field']. Reflects the saved rule, defaulting to
     * MergeRules::DEFAULT_RULE ('imported'). Email and phone get a short
     * description of what "original" means for them.
     *
     * @param array<string, mixed> $args add_settings_field() args.
     *
     * @see AORM-11.11
     */
    public function renderMergeRuleField(array $args = []): void
    {
        $field = (string) ($args['field'] ?? '');

        if (! in_array($field, MergeRules::FIELDS, true)) {
            return;
        }

        $current = MergeRules::fromSettings()[$field];

        $choices = [
            MergeRules::IMPORTED => __('Imported value', 'wicket-aorm'),
            MergeRules::ORIGINAL => __('Original value', 'wicket-aorm'),
        ];

        echo '<select id="' . esc_attr(self::FIELD_MERGE_RULE_PREFIX . $field) . '" '
            . 'name="' . esc_attr(self::OPTION_NAME) . '[' . esc_attr(MergeRules::SETTINGS_KEY) . '][' . esc_attr($field) . ']">';

        foreach ($choices as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"'
                . selected($current, $value, false) . '>'
                . esc_html($label)
                . '</option>';
        }

        echo '</select>';

        if ($field === MergeRules::FIELD_EMAIL) {
            echo '<p class="description">';
            echo esc_html__(
                'With "Original value" the imported email is dropped entirely — it is not added to the person as a primary or secondary address.',
                'wicket-aorm',
            );
            echo '</p>';
        }

        if ($field === MergeRules::FIELD_PHONE) {
            echo '<p class="description">';
            echo esc_html(
                sprintf(
                    /* translators: %s: phone type label, e.g. "Work" */
                    __('Applies to the person\'s %s phone (the Default Phone Type setting above).', 'wicket-aorm'),
                    $this->configuredPhoneTypeLabel(),
                ),
            );
            echo '</p>';
        }
    }

    /**
     * Labels for the Section 8 rows, keyed by MergeRules field.
     *
     * @return array<string, string>
     */
    private function mergeRuleFieldLabels(): array
    {
        return [
            MergeRules::FIELD_FIRST_NAME => __('First Name', 'wicket-aorm'),
            MergeRules::FIELD_LAST_NAME  => __('Last Name', 'wicket-aorm'),
            MergeRules::FIELD_EMAIL      => __('Email Address', 'wicket-aorm'),
            MergeRules::FIELD_PHONE      => __('Phone', 'wicket-aorm'),
            MergeRules::FIELD_TITLE      => __('Title', 'wicket-aorm'),
        ];
    }

    /**
     * Human label of the configured phone_number_type (the type the sync
     * writes), falling back to SyncService::DEFAULT_PHONE_TYPE when unset.
     */
    private function configuredPhoneTypeLabel(): string
    {
        $options   = (array) get_option(self::OPTION_NAME, []);
        $phoneType = trim((string) ($options[SyncService::SETTINGS_KEY_PHONE_TYPE] ?? ''));

        if ($phoneType === '') {
            $phoneType = SyncService::DEFAULT_PHONE_TYPE;
        }

        return (string) ((new MdpClient())->getPhoneTypes()[$phoneType] ?? ucfirst($phoneType));
    }

    // -------------------------------------------------------------------------
    // Sanitization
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

        // ── roster_type ───────────────────────────────────────────────────
        if (array_key_exists('roster_type', $raw)) {
            $value = sanitize_text_field((string) ($raw['roster_type'] ?? ''));

            if (in_array($value, self::VALID_ROSTER_TYPES, true)) {
                $out['roster_type'] = $value;
            } else {
                add_settings_error(
                    self::OPTION_NAME,
                    'invalid_roster_type',
                    sprintf(
                        /* translators: %s: submitted value */
                        __('Invalid roster type "%s". Keeping previous value.', 'wicket-aorm'),
                        esc_html($value),
                    ),
                );
                $out['roster_type'] = $prev['roster_type'] ?? SyncService::ROSTER_TYPE_RELATIONSHIP;
            }
        } else {
            $out['roster_type'] = $prev['roster_type'] ?? SyncService::ROSTER_TYPE_RELATIONSHIP;
        }

        // ── base_member_role ──────────────────────────────────────────────
        $out[SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE] = sanitize_text_field(
            (string) ($raw[SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE] ?? $prev[SyncService::SETTINGS_KEY_BASE_MEMBER_ROLE] ?? ''),
        );

        // ── relationship_type ─────────────────────────────────────────────
        // Empty string is meaningful (the "Default" option), same as
        // phone_match_type. sanitize_key() matches how ACC normalizes
        // relationship slugs (CascadeStrategy::resolveRelationshipInputs()).
        $out[SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE] = sanitize_key(
            (string) (
                $raw[SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE]
                    ?? $prev[SyncService::SETTINGS_KEY_RELATIONSHIP_TYPE]
                    ?? SyncService::DEFAULT_RELATIONSHIP_TYPE
            ),
        );

        // ── protected_relationship_types ──────────────────────────────────
        $out[SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES] = $this->sanitizeSlugList(
            $raw[SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES]
                ?? $prev[SyncService::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES]
                ?? [],
        );

        // ── email_address_type ────────────────────────────────────────────
        $out['email_address_type'] = sanitize_text_field(
            (string) ($raw['email_address_type'] ?? $prev['email_address_type'] ?? SyncService::DEFAULT_EMAIL_TYPE),
        );

        // ── phone_number_type ─────────────────────────────────────────────
        $out['phone_number_type'] = sanitize_text_field(
            (string) ($raw['phone_number_type'] ?? $prev['phone_number_type'] ?? SyncService::DEFAULT_PHONE_TYPE),
        );

        // ── phone_match_type ──────────────────────────────────────────────
        // Empty string is a valid, meaningful value here ("Any type" — no
        // restriction), unlike phone_number_type above which always wants a
        // concrete type. No whitelist validation, matching the precedent set
        // by phone_number_type/email_address_type — both trust the rendered
        // <select> options rather than re-validating against the MDP.
        $out[MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE] = sanitize_text_field(
            (string) (
                $raw[MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE]
                    ?? $prev[MatchingService::SETTINGS_KEY_PHONE_MATCH_TYPE]
                    ?? MatchingService::DEFAULT_PHONE_MATCH_TYPE
            ),
        );

        // ── security_roles ────────────────────────────────────────────────
        $out['security_roles'] = $this->sanitizeSlugList(
            $raw['security_roles'] ?? $prev['security_roles'] ?? [],
        );

        // ── sync_batch_size ───────────────────────────────────────────────
        $batchRaw = $raw['sync_batch_size'] ?? $prev['sync_batch_size'] ?? self::DEFAULT_BATCH_SIZE;
        $batch    = (int) $batchRaw;

        if ($batch > 0) {
            $out['sync_batch_size'] = $batch;
        } else {
            add_settings_error(
                self::OPTION_NAME,
                'invalid_sync_batch_size',
                __('Sync batch size must be a positive integer. Reverting to previous value.', 'wicket-aorm'),
            );
            $out['sync_batch_size'] = (int) ($prev['sync_batch_size'] ?? self::DEFAULT_BATCH_SIZE);
        }

        // ── cleanup_ttl_days ──────────────────────────────────────────────
        $ttlRaw = $raw['cleanup_ttl_days'] ?? $prev['cleanup_ttl_days'] ?? self::DEFAULT_CLEANUP_TTL_DAYS;
        $ttl    = (int) $ttlRaw;

        if ($ttl > 0) {
            $out['cleanup_ttl_days'] = $ttl;
        } else {
            add_settings_error(
                self::OPTION_NAME,
                'invalid_cleanup_ttl_days',
                __('Staged record retention must be a positive integer. Reverting to previous value.', 'wicket-aorm'),
            );
            $out['cleanup_ttl_days'] = (int) ($prev['cleanup_ttl_days'] ?? self::DEFAULT_CLEANUP_TTL_DAYS);
        }

        // ── merge_rules (AORM-11.11) ──────────────────────────────────────
        $out[MergeRules::SETTINGS_KEY] = $this->sanitizeMergeRules(
            $raw[MergeRules::SETTINGS_KEY] ?? null,
            $prev[MergeRules::SETTINGS_KEY] ?? [],
        );


        // Legacy roster keys appear only when posted or already stored. The
        // Settings form renders the legacy fields, so saving it persists the
        // posted legacy values (unbound-org defaults); a programmatic call
        // that posts only the upload toggles never fabricates them.
        foreach ([
            'roster_type',
            'base_member_role',
            'relationship_type',
            'protected_relationship_types',
            'email_address_type',
            'phone_number_type',
            'phone_match_type',
            'security_roles',
            'sync_batch_size',
            'cleanup_ttl_days',
            'merge_rules',
        ] as $legacyKey) {
            if (! array_key_exists($legacyKey, $raw) && ! array_key_exists($legacyKey, $prev)) {
                unset($out[$legacyKey]);
            }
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
