<?php

declare(strict_types=1);

namespace WicketAORM\Services;

/**
 * Sync staged records to MDP (relationships, persons).
 *
 * The per-record sync logic is implemented ticket-by-ticket in AORM-9.4+.
 * This class is instantiated by SyncJobRunner (AORM-9.3); the syncRecord()
 * entry point is the only public surface called by the runner.
 */
class SyncService
{
    /**
     * WordPress option key for plugin settings.
     *
     * The 'roster_type' key within this option controls whether the Relationship
     * or Direct Assignment sync path is used, via syncRecord()'s routing
     * (AORM-9.4, Phase 2). Any value other than ROSTER_TYPE_DIRECT_ASSIGNMENT —
     * absent, unrecognised, or explicitly ROSTER_TYPE_RELATIONSHIP — routes to
     * the Relationship path.
     */
    public const SETTINGS_OPTION = 'wicket_aorm_settings';

    /**
     * Roster type value for the Relationship sync path.
     *
     * Persons are linked to the org via a person-to-org relationship record.
     * This is the default path — used whenever roster_type is absent,
     * unrecognised, or explicitly set to this value.
     */
    public const ROSTER_TYPE_RELATIONSHIP = 'relationship';

    /**
     * Roster type value for the Direct Assignment sync path (Phase 2).
     *
     * Persons are linked via a membership assignment. syncRecord() routes to
     * this path (via syncViaDirectAssignmentPath()) when wicket_aorm_settings
     * [roster_type] is set to this value (AORM-9.4).
     */
    public const ROSTER_TYPE_DIRECT_ASSIGNMENT = 'direct_assignment';

    /**
     * Settings key for the security roles applied to a person when added to a roster.
     *
     * Stored under wicket_aorm_settings[security_roles] as an array of role slug strings.
     * Roles are applied scoped to the roster org after relationship creation.
     *
     * @see AORM-9.7
     */
    public const SETTINGS_KEY_SECURITY_ROLES = 'security_roles';

    /**
     * Settings key for the email address type used when creating a person in MDP.
     *
     * Stored under wicket_aorm_settings[email_address_type]. Defaults to 'work'.
     *
     * @see AORM-9.5
     */
    public const SETTINGS_KEY_EMAIL_TYPE = 'email_address_type';

    /**
     * Settings key for the phone number type used when creating a person in MDP.
     *
     * Stored under wicket_aorm_settings[phone_number_type]. Defaults to 'work'.
     *
     * @see AORM-9.5
     */
    public const SETTINGS_KEY_PHONE_TYPE = 'phone_number_type';

    /**
     * Default email address type sent to PersonService when the setting is absent.
     *
     * @see AORM-9.5
     */
    public const DEFAULT_EMAIL_TYPE = 'work';

    /**
     * Default phone number type sent to PersonService when the setting is absent.
     *
     * @see AORM-9.5
     */
    public const DEFAULT_PHONE_TYPE = 'work';

    /**
     * Settings key for the base member role applied to every person synced to a roster.
     *
     * Stored under wicket_aorm_settings[base_member_role] as a single MDP role slug
     * string (e.g. 'member'). Applied alongside any configured security roles via the
     * shared ensureUserAndSecurityRoles() helper. May be an empty string when
     * unconfigured, in which case no base role is applied.
     *
     * @see AORM-9.7
     */
    public const SETTINGS_KEY_BASE_MEMBER_ROLE = 'base_member_role';

    /**
     * Settings key for relationship types protected from being ended when a person's
     * relationship to another org is ended in favour of the roster org (e.g. an
     * admin-type relationship that should never be automatically removed).
     *
     * Stored under wicket_aorm_settings[protected_relationship_types] as an array of
     * relationship type slug strings. Passed as $skipTypes to
     * ConnectionService::endActivePersonOrganizationConnections() so relationships of
     * these types are left untouched. May be empty.
     *
     * @see AORM-9.9
     * @see AORM-9.15
     */
    public const SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES = 'protected_relationship_types';

    /**
     * Settings key for the person-to-organization relationship type created by the
     * Relationship sync path.
     *
     * Stored under wicket_aorm_settings[relationship_type] as a single MDP relationship
     * type slug (e.g. 'employee_staff'). When non-empty it is passed as the 'type'
     * override to ConnectionService::ensurePersonConnection(); when empty (the default,
     * the "Default" option) no override is passed and ConnectionService falls
     * back to RelationshipHelper::get_default_relationship_type()
     * (OrgManConfig relationships.defaults.type).
     *
     * Not used by the Direct Assignment path, which never creates relationships.
     */
    public const SETTINGS_KEY_RELATIONSHIP_TYPE = 'relationship_type';

    /** Default relationship_type value — '' means "defer to Account Centre config". */
    public const DEFAULT_RELATIONSHIP_TYPE = '';

    /**
     * @param \WicketORM\Services\PersonService|null    $personService
     *   Optional PersonService instance for DI / testing. When null, a fresh
     *   instance is created on first use.
     * @param \WicketORM\Services\ConnectionService|null $connectionService
     *   Optional ConnectionService instance for DI / testing. When null, a
     *   fresh instance is created on first use.
     * @param MdpClient|null                             $mdpClient
     *   Optional MdpClient instance for DI / testing. When null, a fresh
     *   instance is created on first use.
     * @param \WicketORM\Services\MembershipService|null $membershipService
     *   Optional MembershipService instance for DI / testing. When null, a
     *   fresh instance is created on first use.
     *
     * @see AORM-9.24 — membershipService added for the Direct Assignment remove_existing path
     */
    /**
     * Per-instance cache of person-applicable contact types resolved via
     * MdpClient::resolvePersonPhoneType()/resolvePersonEmailType(), keyed by
     * "<kind>:<configured slug>". One SyncService is used per sync batch, so
     * this limits the MDP resource_types lookup to once per batch.
     *
     * @var array<string, string>
     */
    private array $resolvedContactTypes = [];

    /**
     * Transient holding per-org paused notices (keyed by md5 of the org UUID).
     */
    public const PAUSED_TRANSIENT = 'wicket_aorm_sync_paused';

    /** Lifetime of a paused-sync notice (12 hours). */
    public const PAUSED_TTL = 43200;

    /**
     * Settings resolved for the sync currently running (org-scoped config or
     * the legacy option). Null outside a syncRecord() call.
     *
     * @var array<string, mixed>|null
     */
    private ?array $activeSettings = null;

    public function __construct(
        private readonly ?\WicketORM\Services\PersonService $personService = null,
        private readonly ?\WicketORM\Services\ConnectionService $connectionService = null,
        private readonly ?MdpClient $mdpClient = null,
        private readonly ?\WicketORM\Services\MembershipService $membershipService = null,
        private readonly ?SyncConfigResolver $configResolver = null,
    ) {
    }

    /**
     * Settings for the sync in progress, or the legacy option when none is.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        if ($this->activeSettings !== null) {
            return $this->activeSettings;
        }

        return (array) get_option(self::SETTINGS_OPTION, []);
    }

    /**
     * Sync a single staged record to MDP.
     *
     * Reads the roster type from wicket_aorm_settings and branches to the
     * appropriate sync path (AORM-9.4, Phase 2): wicket_aorm_settings
     * [roster_type] === ROSTER_TYPE_DIRECT_ASSIGNMENT routes to
     * syncViaDirectAssignmentPath(); any other value (absent, unrecognised,
     * or explicitly ROSTER_TYPE_RELATIONSHIP) routes to
     * syncViaRelationshipPath().
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.4  — roster type routing
     * @see AORM-9.5  — new_record: create person
     * @see AORM-9.6  — new_record: create relationship
     * @see AORM-9.8  — exact_match / already_on_roster: update title
     * @see AORM-9.11 — merging_to_record: update name/title
     * @see AORM-9.12 — merging_to_record: add imported email as primary, demote existing
     * @see AORM-9.13 — merging_to_record: end other-org relationships, ensure roster-org relationship
     * @see AORM-9.14 — merging_to_record: apply config security roles, keep existing
     * @see AORM-9.15 — remove_existing: end-date relationship
     * @see AORM-9.16 — remove_existing: revoke config security roles
     * @see AORM-9.17 — Direct Assignment new_record: create person
     * @see AORM-9.18 — Direct Assignment new_record: create membership assignment (roster org, start = today)
     * @see AORM-9.19 — Direct Assignment new_record: apply user role + config security roles
     * @see AORM-9.20 — Direct Assignment exact_match/already_on_roster: update title, create assignment if not active
     * @see AORM-9.21 — Direct Assignment exact_match/already_on_roster: ensure roles
     * @see AORM-9.22 — Direct Assignment merging_to_record: update fields, add email as primary, create assignment if missing
     * @see AORM-9.23 — Direct Assignment merging_to_record: apply config security roles, keep existing
     * @see AORM-9.24 — Direct Assignment remove_existing: end date assignment (today + timestamp)
     * @see AORM-9.25 — Direct Assignment remove_existing: revoke config security roles
     */
    public function syncRecord(array $record): void
    {
        $orgUuid  = strtolower(trim((string) ($record['org_uuid'] ?? '')));
        $resolver = $this->configResolver ?? new SyncConfigResolver();
        $settings = $resolver->resolve($orgUuid);

        // A bound but unusable config pauses this org's sync (no silent
        // fallback to the global option).
        if ($settings instanceof \WP_Error) {
            $this->pauseForConfig($orgUuid, $settings);

            // Throw the dedicated pause exception so the runner marks the
            // record failed (retryable) and stops the batch: nothing reached
            // MDP and the pause is recorded once.
            throw new RosterSyncPausedException('Roster sync paused: ' . $settings->get_error_message());
        }

        $this->clearPausedNotice($orgUuid);
        $this->activeSettings = $settings;

        try {
            $rosterType = (string) ($settings['roster_type'] ?? self::ROSTER_TYPE_RELATIONSHIP);

            // Phase 2 (AORM-9.4): route based on the configured roster type. Any
            // value other than ROSTER_TYPE_DIRECT_ASSIGNMENT (absent, unrecognised,
            // or explicitly 'relationship') falls through to the Relationship path.
            if ($rosterType === self::ROSTER_TYPE_DIRECT_ASSIGNMENT) {
                $this->syncViaDirectAssignmentPath($record);

                return;
            }

            $this->syncViaRelationshipPath($record);
        } finally {
            $this->activeSettings = null;
        }
    }

    /**
     * Record a paused-sync notice for one org and announce it.
     */
    private function pauseForConfig(string $orgUuid, \WP_Error $error): void
    {
        $paused = get_transient(self::PAUSED_TRANSIENT);
        $paused = is_array($paused) ? $paused : [];

        // Drop expired entries so the transient never grows without bound.
        $now = time();

        foreach ($paused as $key => $entry) {
            if (!is_array($entry) || (int) ($entry['time'] ?? 0) < $now - self::PAUSED_TTL) {
                unset($paused[$key]);
            }
        }

        $paused[md5($orgUuid)] = [
            'org_uuid' => $orgUuid,
            'message' => $error->get_error_message(),
            'time' => time(),
        ];
        set_transient(self::PAUSED_TRANSIENT, $paused, self::PAUSED_TTL);

        if (function_exists('do_action')) {
            try {
                do_action('wicket/roster/sync_paused', $orgUuid, $error);
            } catch (\Throwable $e) {
                // A listener must never break the pause path: the runner
                // stops the batch only when the exception is the pause type.
                if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
                    \Wicket()->log()->warning('roster sync_paused listener failed: ' . $e->getMessage(), ['source' => 'wicket-aorm']);
                }
            }
        }
    }

    /**
     * Remove the paused notice for one org after a successful resolve.
     */
    private function clearPausedNotice(string $orgUuid): void
    {
        $paused = get_transient(self::PAUSED_TRANSIENT);

        if (!is_array($paused) || !isset($paused[md5($orgUuid)])) {
            return;
        }

        unset($paused[md5($orgUuid)]);

        if ($paused === []) {
            delete_transient(self::PAUSED_TRANSIENT);
        } else {
            set_transient(self::PAUSED_TRANSIENT, $paused, self::PAUSED_TTL);
        }
    }

    /**
     * Fire wicket/roster/notify for one resolved member action.
     *
     * @param array<string, mixed> $record
     */
    private function notifyMemberAction(array $record, string $personUuid, string $action): void
    {
        $personUuid = strtolower(trim($personUuid));
        $orgUuid = strtolower(trim((string) ($record['org_uuid'] ?? '')));

        if ($personUuid === '' || $orgUuid === '') {
            return;
        }

        $settings = $this->settings();

        if (!function_exists('do_action')) {
            return;
        }

        $payload = [
            'org_uuid' => $orgUuid,
            'person_uuid' => $personUuid,
            'action' => $action,
            'config_id' => isset($settings['config_id']) ? (int) $settings['config_id'] : null,
        ];

        $membershipUuid = strtolower(trim((string) ($record['membership_uuid'] ?? '')));

        if ($membershipUuid !== '') {
            $payload['membership_uuid'] = $membershipUuid;
        }

        // A listener failure must never fail a record after the MDP writes.
        try {
            do_action('wicket/roster/notify', $payload);
        } catch (\Throwable $e) {
            if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
                \Wicket()->log()->warning('roster notify listener failed: ' . $e->getMessage(), ['source' => 'wicket-aorm']);
            }
        }
    }

    // ── Sync paths ────────────────────────────────────────────────────────

    /**
     * Sync a single record via the Relationship path.
     *
     * Dispatches to per-status handlers based on the record's record_status:
     *   new_record            → AORM-9.5 / AORM-9.6 / AORM-9.7
     *   exact_match           → AORM-9.8 / AORM-9.9 / AORM-9.10
     *   already_on_roster     → AORM-9.8 / AORM-9.10
     *   merging_to_record     → AORM-9.11 / AORM-9.12 / AORM-9.13 / AORM-9.14
     *   remove_existing       → AORM-9.15 / AORM-9.16
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.5  through AORM-9.15 — per-status handlers
     * @see AORM-9.11 — merging_to_record: update name/title from import
     */
    protected function syncViaRelationshipPath(array $record): void
    {
        $status = (string) ($record['record_status'] ?? '');

        match ($status) {
            'new_record'        => $this->syncNewRecordViaRelationship($record),
            'exact_match'       => $this->syncExactMatchViaRelationship($record),
            'already_on_roster' => $this->syncAlreadyOnRosterViaRelationship($record),
            'merging_to_record' => $this->syncMergingToRecordViaRelationship($record),
            'remove_existing'   => $this->syncRemoveExistingViaRelationship($record),
            default             => null,
        };
    }

    /**
     * Sync a single record via the Direct Assignment path.
     *
     * Dispatches to per-status handlers based on the record's record_status,
     * mirroring syncViaRelationshipPath()'s dispatch table:
     *   new_record            → AORM-9.17 / AORM-9.18 / AORM-9.19
     *   exact_match           → AORM-9.20 / AORM-9.21
     *   already_on_roster     → AORM-9.20 / AORM-9.21
     *   merging_to_record     → AORM-9.22 / AORM-9.23
     *   remove_existing       → AORM-9.24 / AORM-9.25
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.4  — roster type routing (Phase 2: routes here when configured)
     * @see AORM-9.17 through AORM-9.25 — per-status handlers
     */
    protected function syncViaDirectAssignmentPath(array $record): void
    {
        $status = (string) ($record['record_status'] ?? '');

        match ($status) {
            'new_record'        => $this->syncNewRecordViaDirectAssignment($record),
            'exact_match'       => $this->syncExactMatchViaDirectAssignment($record),
            'already_on_roster' => $this->syncAlreadyOnRosterViaDirectAssignment($record),
            'merging_to_record' => $this->syncMergingToRecordViaDirectAssignment($record),
            'remove_existing'   => $this->syncRemoveExistingViaDirectAssignment($record),
            default             => null,
        };
    }

    // ── Per-status handlers ───────────────────────────────────────────────

    /**
     * Handle new_record sync via the Relationship path.
     *
     * 1. Finds or creates the person in MDP via PersonService::createOrGetPerson(),
     *    using the email and phone types configured in wicket_aorm_settings (AORM-9.5).
     * 2. Creates (or confirms existence of) a person-to-org relationship via
     *    ConnectionService::ensurePersonConnection() (AORM-9.6). The relationship
     *    type is wicket_aorm_settings[relationship_type] when configured; otherwise
     *    it is resolved internally by ConnectionService via
     *    RelationshipHelper::get_default_relationship_type(). Start date and
     *    idempotency are handled by the service — do not reimplement.
     * 3. Applies the base member role (from wicket_aorm_settings[base_member_role])
     *    and any configured security roles (from wicket_aorm_settings[security_roles])
     *    to the person, scoped to the roster org, via the shared
     *    ensureUserAndSecurityRoles() helper, which wraps
     *    MdpClient::applyPersonOrgRoles() (AORM-9.7 / AORM-9.10). Duplicate slugs are
     *    deduplicated; empty slugs are filtered out.
     *
     * wicket_create_or_get_person() may resolve an EXISTING person by email
     * rather than creating one. Phone and title are therefore NOT passed as
     * create extras (the base helper would append a duplicate phone to an
     * existing person); instead the imported name/title/email/phone are
     * applied afterwards via applyImportedProfileFields(), which updates the
     * person in place whether it was just created or already existed.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     * @return string  MDP person UUID.
     *
     * @see AORM-9.5 — create person
     * @see AORM-9.6 — create relationship to roster org
     * @see AORM-9.7 — apply user role + config security roles
     */
    protected function syncNewRecordViaRelationship(array $record): string
    {
        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        // ── AORM-9.5: find or create the person ──────────────────────────

        $personUuid = $this->createOrGetPersonFromRawData($rawData);

        // ── CSV is the source of truth: apply imported fields ────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.6: create default-type relationship to roster org ──────

        $orgUuid           = (string) ($record['org_uuid'] ?? '');

        $connectionService = $this->connectionService ?? new \WicketORM\Services\ConnectionService();
        $bound             = isset($this->settings()['config_id']) && (int) $this->settings()['config_id'] > 0;
        $relationshipType  = trim((string) ($this->settings()[self::SETTINGS_KEY_RELATIONSHIP_TYPE] ?? ''));

        if ($relationshipType === '' && class_exists('\\WicketORM\\Helpers\\RelationshipHelper')) {
            $relationshipType = (string) \WicketORM\Helpers\RelationshipHelper::get_default_relationship_type();
        }
        // Unbound legacy sync keeps the legacy MDP call pattern (no extra
        // lookup); bound configs check the active connection first so
        // member_added fires only when a connection is created.
        $hadConnection     = $bound
            ? $this->hasActiveRosterConnection($connectionService, $personUuid, $orgUuid, $relationshipType)
            : false;
        $connectionResult  = $connectionService->ensurePersonConnection($personUuid, $orgUuid, $this->buildRelationshipConnectionOverrides());

        // Notify before roles: a role write failure on retry must not lose it.
        if (!is_wp_error($connectionResult) && !$hadConnection) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.7: apply user role + config security roles ─────────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);

        return $personUuid;
    }

    /**
     * Handle exact_match sync via the Relationship path.
     *
     * 1. Applies the imported first/last name, title, email (as primary) and
     *    phone (of the configured phone_number_type) to the person via
     *    applyImportedProfileFields() — the CSV is the source of truth for every
     *    non-empty field it supplies (originally title-only, AORM-9.8).
     * 2. Ends default-type relationships to other orgs (skipping protected
     *    relationship types such as admin roles) and ensures a default-type
     *    relationship exists to the roster org, creating one if missing (AORM-9.9).
     * 3. Ensures the user role + configured security roles scoped to the roster
     *    org via the shared ensureUserAndSecurityRoles() helper (AORM-9.10).
     *
     * The person UUID is resolved from the first entry in `matched_persons`.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.8  — update title
     * @see AORM-9.9  — end other-org relationships, ensure roster-org relationship
     * @see AORM-9.10 — ensure roles
     */
    protected function syncExactMatchViaRelationship(array $record): void
    {
        $personUuid = $this->extractPersonUuidFromMatchedPersons($record);

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $orgUuid = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.8: apply imported name/title/email/phone ───────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.9: end other-org relationships, ensure roster-org one ──

        if ($this->endOtherOrgRelationshipsAndEnsureRosterRelationship($personUuid, $orgUuid)) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.10: ensure user role + config security roles ───────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle already_on_roster sync via the Relationship path.
     *
     * 1. Applies the imported first/last name, title, email (as primary) and
     *    phone (of the configured phone_number_type) to the person via
     *    applyImportedProfileFields() (originally title-only, AORM-9.8).
     * 2. Ensures the user role + configured security roles scoped to the roster
     *    org via the shared ensureUserAndSecurityRoles() helper (AORM-9.10).
     *
     * The person UUID is resolved from the first entry in `matched_persons`.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.8  — update title
     * @see AORM-9.10 — ensure roles
     */
    protected function syncAlreadyOnRosterViaRelationship(array $record): void
    {
        $personUuid = $this->extractPersonUuidFromMatchedPersons($record);

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $orgUuid = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.8: apply imported name/title/email/phone ───────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.10: ensure user role + config security roles ───────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle merging_to_record sync via the Relationship path.
     *
     * 1. Updates the merge target's first name, last name, and job title in
     *    MDP from the imported raw_data fields, when at least one of them is
     *    present (AORM-9.11).
     * 2. Adds the imported `email_address` as the merge target's new primary
     *    email and demotes whichever address(es) currently hold the primary
     *    flag, when a non-empty email is present (AORM-9.12).
     * 3. Ends default-type relationships to other orgs (skipping protected
     *    relationship types such as admin roles) and ensures a default-type
     *    relationship exists to the roster org, creating one if missing
     *    (AORM-9.13). Delegates to the shared
     *    endOtherOrgRelationshipsAndEnsureRosterRelationship() helper —
     *    same logic as the exact_match path (AORM-9.9).
     * 4. Applies the configured security roles (and user role) scoped to the
     *    roster org via the shared ensureUserAndSecurityRoles() helper
     *    (AORM-9.14). Roles are applied additively via POST — existing roles
     *    on the person are preserved ("keep existing").
     *
     * The person to update is the admin-selected merge target — NOT the first
     * `matched_persons` candidate. It is resolved from the staged record's
     * `merge_target_uuid` column, which is set when the admin chose "Merge to
     * Existing" in the Review Match modal and saved via
     * `PATCH /wicket-aorm/v1/staged/{id}/resolve` (AORM-8B.18). The handler is
     * a no-op when that column is empty.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.11 — update first/last name + title from import
     * @see AORM-9.12 — add imported email as primary, demote existing
     * @see AORM-9.13 — end other-org relationships, ensure roster-org relationship
     * @see AORM-9.14 — apply config security roles, keep existing
     */
    protected function syncMergingToRecordViaRelationship(array $record): void
    {
        $personUuid = (string) ($record['merge_target_uuid'] ?? '');

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $orgUuid = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.11 / 9.12: name/title, email as primary, phone ─────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.13: end other-org relationships, ensure roster-org one ──

        if ($this->endOtherOrgRelationshipsAndEnsureRosterRelationship($personUuid, $orgUuid)) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.14: apply config security roles, keep existing ─────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle remove_existing sync via the Relationship path.
     *
     * End-dates the person's active default-type relationship(s) to the roster
     * org by delegating to
     * ConnectionService::endActivePersonOrganizationConnections(). Protected
     * relationship types (e.g. admin roles) configured in
     * wicket_aorm_settings[protected_relationship_types] are passed as
     * $skipTypes so they are left untouched.
     *
     * The person UUID is read from raw_data.person_uuid (not matched_persons —
     * that field is always null for synthetic remove_existing rows generated by
     * ReplacementDiffController). The handler is a no-op when either UUID is
     * absent or empty.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.15 — end-date relationship
     * @see AORM-9.16 — revoke config security roles scoped to roster org
     */
    protected function syncRemoveExistingViaRelationship(array $record): void
    {
        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $personUuid = (string) ($rawData['person_uuid'] ?? '');
        $orgUuid    = (string) ($record['org_uuid'] ?? '');

        if ($personUuid === '' || $orgUuid === '') {
            return;
        }

        $connectionService = $this->connectionService ?? new \WicketORM\Services\ConnectionService();
        $settings          = $this->settings();

        $skipTypes = array_values(array_filter(
            array_map('strval', (array) ($settings[self::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES] ?? [])),
            fn (string $type): bool => $type !== '',
        ));

        // ── AORM-9.15: end-date the relationship to the roster org ───────────

        $endResult = $connectionService->endActivePersonOrganizationConnections($personUuid, $orgUuid, $skipTypes);
        $removed   = !is_wp_error($endResult)
            && (int) (is_array($endResult) ? ($endResult['count'] ?? 0) : 0) > 0;

        // Notify before role revocation: a role-write failure on retry must
        // not lose member_removed (attempt 2 sees nothing left to end).
        if ($removed) {
            $this->notifyMemberAction($record, $personUuid, 'member_removed');
        }

        // ── AORM-9.16: revoke config security roles scoped to roster org ─────

        $this->revokeConfigSecurityRoles($personUuid, $orgUuid);
    }

    // ── Direct Assignment path (Phase 2) ─────────────────────────────────

    /**
     * Handle new_record sync via the Direct Assignment path.
     *
     * Finds or creates the person in MDP via PersonService::createOrGetPerson(),
     * using the same email/phone type settings as the Relationship path
     * (wicket_aorm_settings[email_address_type]/[phone_number_type], defaulting
     * to self::DEFAULT_EMAIL_TYPE/DEFAULT_PHONE_TYPE).
     *
     * Person creation is identical between sync paths: WicketORM's
     * PersonService::createOrGetPerson() / createOrUpdatePerson() are both thin
     * wrappers around the same wicket_create_or_get_person() call regardless of
     * how the person is subsequently linked to the roster org (relationship vs.
     * membership assignment), so this reuses the exact call shape used by
     * syncNewRecordViaRelationship() (AORM-9.5) rather than introducing a second
     * convention.
     *
     * Also creates the Direct Assignment membership record linking the
     * person to the roster org — a `person_memberships` resource, not a
     * `connections` resource like the Relationship path — via
     * MdpClient::createPersonMembershipAssignment(), using the roster
     * membership_uuid already present on the staged record row (AORM-9.18).
     * The assignment's start date is the current sync action time, not the
     * underlying membership tier's own cycle start date.
     *
     * Finally applies the base member role (from
     * wicket_aorm_settings[base_member_role]) and any configured security roles
     * (from wicket_aorm_settings[security_roles]) to the person, scoped to the
     * roster org, via the same shared ensureUserAndSecurityRoles() helper used
     * by the Relationship path (AORM-9.7 / AORM-9.10 / AORM-9.14) — role
     * application is identical between paths regardless of how the person is
     * linked to the roster org (relationship vs. membership assignment)
     * (AORM-9.19).
     *
     * Dispatched from syncRecord() via syncViaDirectAssignmentPath() when
     * wicket_aorm_settings[roster_type] is ROSTER_TYPE_DIRECT_ASSIGNMENT
     * (AORM-9.4, Phase 2).
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     * @return string  MDP person UUID.
     *
     * @see AORM-9.17 — create person
     * @see AORM-9.18 — create membership assignment (roster org, start = today)
     * @see AORM-9.19 — apply user role + config security roles
     */
    protected function syncNewRecordViaDirectAssignment(array $record): string
    {
        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        // ── AORM-9.17: find or create the person ──────────────────────────

        $personUuid = $this->createOrGetPersonFromRawData($rawData);

        // ── CSV is the source of truth: apply imported fields ────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.18: create membership assignment to the roster org ─────

        $membershipUuid = (string) ($record['membership_uuid'] ?? '');
        $bound          = isset($this->settings()['config_id']) && (int) $this->settings()['config_id'] > 0;

        if ($bound) {
            $created = $this->ensureActiveMembershipAssignment($personUuid, $membershipUuid);
        } else {
            // Legacy unbound path: create the assignment exactly as before,
            // but only report member_added when a write was actually possible.
            $mdpClient = $this->mdpClient ?? new MdpClient();
            $canWrite = $personUuid !== '' && $membershipUuid !== ''
                && (!method_exists($mdpClient, 'createPersonMembershipAssignment') || function_exists('wicket_api_client'));
            $mdpClient->createPersonMembershipAssignment($personUuid, $membershipUuid);
            $created = $canWrite;
        }

        if ($created) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.19: apply user role + config security roles ────────────

        $orgUuid = (string) ($record['org_uuid'] ?? '');

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);

        return $personUuid;
    }

    /**
     * Handle exact_match sync via the Direct Assignment path.
     *
     * 1. Applies the imported first/last name, title, email (as primary) and
     *    phone (of the configured phone_number_type) via the same
     *    applyImportedProfileFields() helper as the Relationship path
     *    (originally title-only, AORM-9.8/9.20).
     * 2. Ensures an ACTIVE Direct Assignment membership exists linking the
     *    person to the roster's org membership. A prior assignment may exist
     *    but have already ended (e.g. the person was previously removed), so
     *    this checks specifically for an active row via
     *    MdpClient::hasActivePersonMembershipAssignment() and only creates a
     *    new assignment via MdpClient::createPersonMembershipAssignment() when
     *    none is currently active.
     *
     * 3. Ensures the user role + configured security roles scoped to the
     *    roster org via the shared ensureUserAndSecurityRoles() helper — same
     *    helper used by the Relationship path (AORM-9.10) and the Direct
     *    Assignment new_record path (AORM-9.19) (AORM-9.21).
     *
     * The person UUID is resolved from the first entry in `matched_persons`,
     * same as syncExactMatchViaRelationship().
     *
     * Dispatched from syncRecord() via syncViaDirectAssignmentPath() when
     * wicket_aorm_settings[roster_type] is ROSTER_TYPE_DIRECT_ASSIGNMENT
     * (AORM-9.4, Phase 2).
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.20 — update title, create assignment if not active
     * @see AORM-9.21 — ensure roles
     */
    protected function syncExactMatchViaDirectAssignment(array $record): void
    {
        $personUuid = $this->extractPersonUuidFromMatchedPersons($record);

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $membershipUuid = (string) ($record['membership_uuid'] ?? '');
        $orgUuid        = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.20: apply imported name/title/email/phone ──────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.20: create assignment if not active ────────────────────

        if ($this->ensureActiveMembershipAssignment($personUuid, $membershipUuid)) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.21: ensure user role + config security roles ───────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle already_on_roster sync via the Direct Assignment path.
     *
     * Identical behaviour to syncExactMatchViaDirectAssignment() — applies the
     * imported name/title/email/phone, then ensures an ACTIVE Direct Assignment membership
     * exists, creating one only when none is currently active. Direct
     * Assignment has no relationship records to end-date between the two
     * statuses (unlike the Relationship path, where exact_match additionally
     * ends other-org relationships), so both statuses share the same steps
     * for this ticket.
     *
     * 3. Ensures the user role + configured security roles scoped to the
     *    roster org via the shared ensureUserAndSecurityRoles() helper (same
     *    helper used by syncExactMatchViaDirectAssignment()) (AORM-9.21).
     *
     * The person UUID is resolved from the first entry in `matched_persons`,
     * same as syncAlreadyOnRosterViaRelationship().
     *
     * Dispatched from syncRecord() via syncViaDirectAssignmentPath() when
     * wicket_aorm_settings[roster_type] is ROSTER_TYPE_DIRECT_ASSIGNMENT
     * (AORM-9.4, Phase 2).
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.20 — update title, create assignment if not active
     * @see AORM-9.21 — ensure roles
     */
    protected function syncAlreadyOnRosterViaDirectAssignment(array $record): void
    {
        $personUuid = $this->extractPersonUuidFromMatchedPersons($record);

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $membershipUuid = (string) ($record['membership_uuid'] ?? '');
        $orgUuid        = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.20: apply imported name/title/email/phone ──────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.20: create assignment if not active ────────────────────

        if ($this->ensureActiveMembershipAssignment($personUuid, $membershipUuid)) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.21: ensure user role + config security roles ───────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle merging_to_record sync via the Direct Assignment path.
     *
     * 1. Updates the merge target's first name, last name, and job title in
     *    MDP from the imported raw_data fields, when at least one of them is
     *    present — reuses the same updatePersonNameAndTitleIfPresent() helper
     *    as the Relationship path (AORM-9.11).
     * 2. Adds the imported email as the merge target's new primary email and
     *    demotes whichever address(es) currently hold the primary flag, when
     *    a non-empty email is present — reuses the same
     *    addImportedEmailAsPrimaryIfPresent() helper as the Relationship path
     *    (AORM-9.12).
     * 3. Ensures an ACTIVE Direct Assignment membership exists linking the
     *    merge target to the roster's org membership, creating one only when
     *    none is currently active — reuses the shared
     *    ensureActiveMembershipAssignment() helper introduced for
     *    syncExactMatchViaDirectAssignment() / syncAlreadyOnRosterViaDirectAssignment()
     *    (AORM-9.20). Direct Assignment has no relationship records to end-date
     *    or roster-relationship to ensure (unlike the Relationship path's
     *    AORM-9.13 step), so this step replaces it.
     * 4. Applies the configured security roles (and user role) scoped to the
     *    roster org via the shared ensureUserAndSecurityRoles() helper
     *    (AORM-9.23). Roles are applied additively via POST — existing roles
     *    on the merge target are preserved ("keep existing"), same as the
     *    Relationship path's merge handler (AORM-9.14).
     *
     * The person to update is the admin-selected merge target — NOT the first
     * `matched_persons` candidate. It is resolved from the staged record's
     * `merge_target_uuid` column, same as syncMergingToRecordViaRelationship().
     * The handler is a no-op when that column is empty.
     *
     * Dispatched from syncRecord() via syncViaDirectAssignmentPath() when
     * wicket_aorm_settings[roster_type] is ROSTER_TYPE_DIRECT_ASSIGNMENT
     * (AORM-9.4, Phase 2).
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.22 — update fields, add email as primary, create assignment if missing
     * @see AORM-9.23 — apply config security roles, keep existing
     */
    protected function syncMergingToRecordViaDirectAssignment(array $record): void
    {
        $personUuid = (string) ($record['merge_target_uuid'] ?? '');

        if ($personUuid === '') {
            return;
        }

        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $membershipUuid = (string) ($record['membership_uuid'] ?? '');
        $orgUuid        = (string) ($record['org_uuid'] ?? '');

        // ── AORM-9.22: name/title, email as primary, phone ────────────────

        $this->applyImportedProfileFields($personUuid, $rawData);

        // ── AORM-9.22: create assignment if not already active ────────────

        if ($this->ensureActiveMembershipAssignment($personUuid, $membershipUuid)) {
            $this->notifyMemberAction($record, $personUuid, 'member_added');
        }

        // ── AORM-9.23: apply config security roles, keep existing ─────────

        $this->ensureUserAndSecurityRoles($personUuid, $orgUuid);
    }

    /**
     * Handle remove_existing sync via the Direct Assignment path.
     *
     * End-dates the person's active Direct Assignment membership(s) on the
     * roster's org membership by delegating to
     * WicketORM\Services\MembershipService::endAllActivePersonMembershipsForOrg()
     * — the Direct Assignment counterpart to
     * syncRemoveExistingViaRelationship()'s
     * ConnectionService::endActivePersonOrganizationConnections() call
     * (AORM-9.15). Unlike the Relationship path, there are no other-org
     * relationships to consider here — a person_memberships assignment only
     * ever links to the one roster org membership it was created against.
     *
     * MembershipService::endAllActivePersonMembershipsForOrg() is existing,
     * already-used logic from wicket-wp-account-centre's OrgMan library (the
     * same package AORM already depends on for PersonService/ConnectionService)
     * — it queries `/person_memberships/query` for every
     * person_membership on the given org membership, filters to active rows,
     * and end-dates each one via the shared endPersonMembershipToday() helper
     * (which honours the configured removal anchor —
     * config['removal']['end_date_anchor'], 'action_time' or
     * 'day_start_utc'). It is reused here rather than reimplemented in
     * MdpClient, both to avoid duplicating that end-dating logic and because
     * it already handles the case of more than one active person_membership
     * row for the same org membership (a single hasActivePersonMembershipAssignment
     * ()-style lookup would only surface the first). It logs its own
     * failures: per-record end failures come back in the `errors` array of
     * `['ended' => [...], 'errors' => [...]]`, and a failed lookup returns a
     * `WP_Error` (WWID-2219 change). Same as
     * syncRemoveExistingViaRelationship()'s call to
     * ConnectionService::endActivePersonOrganizationConnections(), the return
     * value is not inspected here: the staged sync keeps its documented
     * partial-success contract and retries on the next run.
     *
     * The person UUID is read from raw_data.person_uuid (not matched_persons
     * — that field is always null for synthetic remove_existing rows
     * generated by ReplacementDiffController), same as
     * syncRemoveExistingViaRelationship(). The membership UUID is read from
     * the staged record's membership_uuid column (the roster's org
     * membership) — the same column syncNewRecordViaDirectAssignment()
     * (AORM-9.18) and ensureActiveMembershipAssignment() (AORM-9.20/9.22) use
     * to identify the assignment. The handler is a no-op when either UUID is
     * absent or empty.
     *
     * After end-dating the assignment, also revokes the configured security
     * roles (wicket_aorm_settings[security_roles]) scoped to the roster org
     * by delegating to the shared revokeConfigSecurityRoles() helper — the
     * same helper syncRemoveExistingViaRelationship() calls for the
     * Relationship path (AORM-9.16). As with that path, only the security
     * roles from settings are revoked; the base member role is intentionally
     * left alone (its lifecycle is tied to the assignment end-dating above,
     * not to role deletion). The org UUID is read from the staged record's
     * org_uuid column, same as syncRemoveExistingViaRelationship() (AORM-9.25).
     *
     * Dispatched from syncRecord() via syncViaDirectAssignmentPath() when
     * wicket_aorm_settings[roster_type] is ROSTER_TYPE_DIRECT_ASSIGNMENT
     * (AORM-9.4, Phase 2).
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     *
     * @see AORM-9.24 — end date assignment (today + timestamp)
     * @see AORM-9.25 — revoke config security roles scoped to roster org
     */
    protected function syncRemoveExistingViaDirectAssignment(array $record): void
    {
        $rawData = is_string($record['raw_data'] ?? null)
            ? (array) (json_decode((string) $record['raw_data'], true) ?? [])
            : (array) ($record['raw_data'] ?? []);

        $personUuid     = (string) ($rawData['person_uuid'] ?? '');
        $membershipUuid = (string) ($record['membership_uuid'] ?? '');
        $orgUuid        = (string) ($record['org_uuid'] ?? '');

        if ($personUuid === '' || $membershipUuid === '') {
            return;
        }

        $membershipService = $this->membershipService ?? new \WicketORM\Services\MembershipService();

        // ── AORM-9.24: end-date all active Direct Assignment membership(s) ────

        $endResult = $membershipService->endAllActivePersonMembershipsForOrg($personUuid, $membershipUuid);
        $removed   = !is_wp_error($endResult)
            && is_array($endResult)
            && empty($endResult['errors'])
            && !empty($endResult['ended']);

        if ($removed && $orgUuid !== '') {
            $this->notifyMemberAction($record, $personUuid, 'member_removed');
        }

        // ── AORM-9.25: revoke config security roles scoped to roster org ─────

        $this->revokeConfigSecurityRoles($personUuid, $orgUuid);
    }

    // ── Shared helpers ────────────────────────────────────────────────────────

    /**
     * Find or create the MDP person for an imported row.
     *
     * Only the identity fields (first/last name, email) and the email type are
     * passed to PersonService::createOrGetPerson(). Phone and job title are
     * deliberately NOT passed as extras: wicket_create_or_get_person() applies
     * them even when it resolves an existing person by email, and its phone
     * handling always POSTs a new phone (duplicating the existing one). Callers
     * apply those fields afterwards via applyImportedProfileFields().
     *
     * @param array<string, mixed> $rawData Decoded raw_data from a staged record.
     * @return string MDP person UUID.
     *
     * @throws \Exception When the person cannot be created or resolved.
     *
     * @see AORM-9.5
     * @see AORM-9.17
     */
    private function createOrGetPersonFromRawData(array $rawData): string
    {
        // Deliberately NOT filtered by MergeRules (AORM-11.11): first/last
        // name + email are required to create a person. For an existing
        // person found by email, wicket_create_or_get_person() leaves the
        // names untouched, so "original" names stay protected.

        $settings  = $this->settings();
        $emailType = $this->resolvePersonContactType(
            'emails',
            (string) ($settings[self::SETTINGS_KEY_EMAIL_TYPE] ?? self::DEFAULT_EMAIL_TYPE),
        );

        $personService = $this->personService ?? new \WicketORM\Services\PersonService();

        $personResult = $personService->createOrGetPerson(
            (string) ($rawData['first_name'] ?? ''),
            (string) ($rawData['last_name'] ?? ''),
            (string) ($rawData['email'] ?? ''),
            [
                'email_type' => $emailType,
            ]
        );

        if (is_wp_error($personResult)) {
            throw new \Exception($personResult->get_error_message());
        }

        return (string) $personResult;
    }

    /**
     * Apply the imported row's profile fields to an MDP person.
     *
     * The CSV is the source of truth for every non-empty field it supplies, on
     * every sync path that touches a person (new_record, exact_match,
     * already_on_roster, merging_to_record — both roster types). Blank CSV
     * cells never clear MDP values.
     *
     * AORM-11.11: the Settings page "Sync Merge Logic" section can set any of
     * first_name / last_name / email / phone / title to "original value".
     * Those fields are blanked via MergeRules::filterRawData() before the
     * writers below run, so they never overwrite the MDP person (even when
     * the MDP value is empty; an "original" email is dropped entirely).
     * Exception: createOrGetPersonFromRawData() runs BEFORE this and always
     * uses the imported first/last name + email — a brand-new person can't be
     * created without them. An existing person resolved by email keeps their
     * names (wicket_create_or_get_person() doesn't update them).
     *
     *   1. first/last name + title → updatePersonNameAndTitleIfPresent()
     *   2. email                   → addImportedEmailAsPrimaryIfPresent()
     *                                (added as primary, old primary demoted, not deleted)
     *   3. phone                   → upsertImportedPhoneIfPresent()
     *                                (phone of the configured phone_number_type)
     *
     * No-op when the person UUID is empty.
     *
     * @param string               $personUuid Person UUID.
     * @param array<string, mixed> $rawData    Decoded raw_data from a staged record.
     *
     * @throws \Exception When any MDP write fails.
     */
    private function applyImportedProfileFields(string $personUuid, array $rawData): void
    {
        if ($personUuid === '') {
            return;
        }

        // AORM-11.11: drop every field configured as "original value". Uses
        // the resolved org-scoped settings (legacy option for unbound orgs).
        $settings = $this->settings();
        $mergeRules = MergeRules::normalize($settings[MergeRules::SETTINGS_KEY] ?? []);
        $rawData = MergeRules::filterRawData($rawData, $mergeRules);

        $this->updatePersonNameAndTitleIfPresent($personUuid, $rawData);
        $this->addImportedEmailAsPrimaryIfPresent($personUuid, $rawData);
        $this->upsertImportedPhoneIfPresent($personUuid, $rawData);
    }

    /**
     * Insert or update the person's phone of the configured type from the import.
     *
     * Reads `phone` from `$rawData` and the phone type from
     * wicket_aorm_settings[phone_number_type] (default DEFAULT_PHONE_TYPE), then
     * delegates to MdpClient::upsertPersonPhone(). Skipped when the imported
     * phone is empty.
     *
     * @param string               $personUuid Person UUID.
     * @param array<string, mixed> $rawData    Decoded raw_data from a staged record.
     *
     * @throws \Exception When the MDP write fails.
     */
    private function upsertImportedPhoneIfPresent(string $personUuid, array $rawData): void
    {
        $phone = trim((string) ($rawData['phone'] ?? ''));

        if ($phone === '') {
            return;
        }

        $settings  = $this->settings();
        $phoneType = trim((string) ($settings[self::SETTINGS_KEY_PHONE_TYPE] ?? ''));

        if ($phoneType === '') {
            $phoneType = self::DEFAULT_PHONE_TYPE;
        }

        $phoneType = $this->resolvePersonContactType('phones', $phoneType);

        $mdpClient = $this->mdpClient ?? new MdpClient();
        $mdpClient->upsertPersonPhone($personUuid, $phone, $phoneType);
    }

    /**
     * Update a merge target's first name, last name, and title in MDP from the
     * imported row, when at least one of those fields is present.
     *
     * Reads `first_name`, `last_name`, and `title` from `$rawData` and
     * delegates to MdpClient::updatePersonNameAndTitle(), which omits any
     * empty fields from the PATCH so untouched MDP attributes are preserved.
     * Skipped entirely when all three values are empty.
     *
     * @param string               $personUuid  Merge target person UUID.
     * @param array<string, mixed> $rawData     Decoded raw_data from a staged record.
     *
     * Shared by syncMergingToRecordViaRelationship() (AORM-9.11) and
     * syncMergingToRecordViaDirectAssignment() (AORM-9.22).
     *
     * @throws \Exception When the MDP PATCH call fails.
     *
     * @see AORM-9.11
     * @see AORM-9.22
     */
    private function updatePersonNameAndTitleIfPresent(string $personUuid, array $rawData): void
    {
        $givenName  = (string) ($rawData['first_name'] ?? '');
        $familyName = (string) ($rawData['last_name'] ?? '');
        $title      = (string) ($rawData['title'] ?? '');

        if ($givenName === '' && $familyName === '' && $title === '') {
            return;
        }

        $mdpClient = $this->mdpClient ?? new MdpClient();
        $mdpClient->updatePersonNameAndTitle($personUuid, $givenName, $familyName, $title);
    }

    /**
     * Add a merge target's imported email as their new primary address in MDP,
     * demoting whichever email(s) currently hold the primary flag, when the
     * imported row supplies a non-empty `email_address`.
     *
     * Reads the `email_address` key from `$rawData` and the configured email
     * type from `wicket_aorm_settings[email_address_type]` (same setting and
     * default used by the new_record path — AORM-9.5), then delegates to
     * MdpClient::addImportedEmailAsPrimary(). Skipped entirely when the
     * imported email is absent or empty.
     *
     * @param string               $personUuid  Merge target person UUID.
     * @param array<string, mixed> $rawData     Decoded raw_data from a staged record.
     *
     * Shared by syncMergingToRecordViaRelationship() (AORM-9.12) and
     * syncMergingToRecordViaDirectAssignment() (AORM-9.22).
     *
     * @throws \Exception When any MDP POST/PATCH call fails.
     *
     * @see AORM-9.12
     * @see AORM-9.22
     */
    private function addImportedEmailAsPrimaryIfPresent(string $personUuid, array $rawData): void
    {
        $email = (string) ($rawData['email'] ?? '');

        if ($email === '') {
            return;
        }

        $settings  = $this->settings();
        $emailType = $this->resolvePersonContactType(
            'emails',
            (string) ($settings[self::SETTINGS_KEY_EMAIL_TYPE] ?? self::DEFAULT_EMAIL_TYPE),
        );

        $mdpClient = $this->mdpClient ?? new MdpClient();
        $mdpClient->addImportedEmailAsPrimary($personUuid, $email, $emailType);
    }

    /**
     * Resolve a configured phone/email type to one the MDP accepts on a person.
     *
     * A saved setting (or the 'work' default) may name a type that is
     * organization-only or does not exist in this MDP, which would make the
     * person phone/email write fail. Delegates to
     * MdpClient::resolvePersonPhoneType()/resolvePersonEmailType(), which keep
     * a valid type, substitute the MDP default person type otherwise, and
     * return the configured value unchanged when the MDP cannot be reached.
     *
     * Memoized per SyncService instance (one per sync batch).
     *
     * @param string $kind       'phones' or 'emails'.
     * @param string $configured Configured type slug.
     * @return string Type slug to send to the MDP.
     */
    private function resolvePersonContactType(string $kind, string $configured): string
    {
        $key = $kind . ':' . $configured;

        if (! array_key_exists($key, $this->resolvedContactTypes)) {
            $mdpClient = $this->mdpClient ?? new MdpClient();

            $this->resolvedContactTypes[$key] = $kind === 'phones'
                ? $mdpClient->resolvePersonPhoneType($configured)
                : $mdpClient->resolvePersonEmailType($configured);
        }

        return $this->resolvedContactTypes[$key];
    }

    /**
     * Ensure a person has an ACTIVE Direct Assignment membership on the given
     * org membership (roster), creating one only when none is currently active.
     *
     * Delegates the active check to MdpClient::hasActivePersonMembershipAssignment()
     * and, when it returns false, creates a new assignment via
     * MdpClient::createPersonMembershipAssignment() — the same call used by
     * syncNewRecordViaDirectAssignment() (AORM-9.18). No-ops when either UUID
     * is empty.
     *
     * Shared by syncExactMatchViaDirectAssignment() and
     * syncAlreadyOnRosterViaDirectAssignment() (AORM-9.20), and by
     * syncMergingToRecordViaDirectAssignment() (AORM-9.22).
     *
     * @param string $personUuid     Person UUID.
     * @param string $membershipUuid Org-membership (roster) UUID.
     *
     * @throws \Exception When the MDP API call fails.
     *
     * @see AORM-9.20
     * @see AORM-9.22
     */
    private function ensureActiveMembershipAssignment(string $personUuid, string $membershipUuid): bool
    {
        if ($personUuid === '' || $membershipUuid === '') {
            return false;
        }

        $mdpClient = $this->mdpClient ?? new MdpClient();

        if ($mdpClient->hasActivePersonMembershipAssignment($personUuid, $membershipUuid)) {
            return false;
        }

        $mdpClient->createPersonMembershipAssignment($personUuid, $membershipUuid);

        return true;
    }

    /**
     * Ensure the user role + configured security roles are applied to a person,
     * scoped to the roster org.
     *
     * Base member role: wicket_aorm_settings[base_member_role] — the default role
     * assigned to a person when they are added to the roster org (e.g. 'member').
     * May be an empty string when unconfigured.
     *
     * Config security roles: wicket_aorm_settings[security_roles] — an array
     * of additional role slugs configured in the AORM Settings page (e.g.
     * 'org_editor', 'membership_manager'). May be empty.
     *
     * Roles are merged, deduplicated, and filtered for emptiness before being
     * sent to MDP via MdpClient::applyPersonOrgRoles(). The MDP call is skipped
     * entirely when the resulting role list is empty.
     *
     * Shared by syncNewRecordViaRelationship() (AORM-9.7),
     * syncExactMatchViaRelationship() / syncAlreadyOnRosterViaRelationship()
     * (AORM-9.10), syncMergingToRecordViaRelationship() (AORM-9.14),
     * syncNewRecordViaDirectAssignment() (AORM-9.19),
     * syncExactMatchViaDirectAssignment() / syncAlreadyOnRosterViaDirectAssignment()
     * (AORM-9.21), and syncMergingToRecordViaDirectAssignment() (AORM-9.23).
     *
     * @param string $personUuid Person UUID.
     * @param string $orgUuid    Roster org UUID to scope the roles to.
     *
     * @throws \Exception When the MDP API call fails.
     *
     * @see AORM-9.7
     * @see AORM-9.10
     * @see AORM-9.14
     * @see AORM-9.19
     * @see AORM-9.21
     * @see AORM-9.23
     */
    private function ensureUserAndSecurityRoles(string $personUuid, string $orgUuid): void
    {
        if ($personUuid === '' || $orgUuid === '') {
            return;
        }

        $settings = $this->settings();

        $userRole      = (string) ($settings[self::SETTINGS_KEY_BASE_MEMBER_ROLE] ?? '');
        $securityRoles = array_values(array_filter(
            array_map('strval', (array) ($settings[self::SETTINGS_KEY_SECURITY_ROLES] ?? [])),
            fn (string $r): bool => $r !== '',
        ));

        $allRoles = array_values(array_unique(array_filter(
            array_merge($userRole !== '' ? [$userRole] : [], $securityRoles),
            fn (string $r): bool => $r !== '',
        )));

        if (empty($allRoles)) {
            return;
        }

        $mdpClient = $this->mdpClient ?? new MdpClient();
        $mdpClient->applyPersonOrgRoles($personUuid, $orgUuid, $allRoles);
    }

    /**
     * Revoke the configured security roles for a person, scoped to the roster org.
     *
     * Config security roles: wicket_aorm_settings[security_roles] — the array
     * of role slugs configured in the AORM Settings page (e.g. 'org_editor',
     * 'membership_manager'). These were applied by ensureUserAndSecurityRoles()
     * when the person was added; they must be explicitly revoked when the person
     * is removed.
     *
     * Only the security roles from settings are revoked here — the base member
     * role from settings is intentionally excluded. For the Relationship path
     * (AORM-9.16) its lifecycle is tied to the relationship end-dating in
     * AORM-9.15; for the Direct Assignment path (AORM-9.25) it is tied to the
     * assignment end-dating in AORM-9.24 — neither revokes the base role via
     * role deletion.
     *
     * Roles are filtered for emptiness before being sent to MDP via
     * MdpClient::revokePersonOrgRoles(). The MDP call is skipped entirely when
     * the role list is empty or either UUID is absent.
     *
     * Shared by syncRemoveExistingViaRelationship() (AORM-9.16) and
     * syncRemoveExistingViaDirectAssignment() (AORM-9.25).
     *
     * @param string $personUuid Person UUID.
     * @param string $orgUuid    Roster org UUID to scope the revocation to.
     *
     * @throws \Exception When the MDP API call fails.
     *
     * @see AORM-9.16
     * @see AORM-9.25
     */
    private function revokeConfigSecurityRoles(string $personUuid, string $orgUuid): void
    {
        if ($personUuid === '' || $orgUuid === '') {
            return;
        }

        $settings      = $this->settings();
        $securityRoles = array_values(array_unique(array_filter(
            array_map('strval', (array) ($settings[self::SETTINGS_KEY_SECURITY_ROLES] ?? [])),
            fn (string $r): bool => $r !== '',
        )));

        if (empty($securityRoles)) {
            return;
        }

        $mdpClient = $this->mdpClient ?? new MdpClient();
        $mdpClient->revokePersonOrgRoles($personUuid, $orgUuid, $securityRoles);
    }

    /**
     * End the person's default-type relationships to other orgs and ensure a
     * default-type relationship exists to the roster org.
     *
     * 1. Resolves the distinct set of other orgs the person currently has a
     *    person-to-organization connection with (excluding the roster org)
     *    via ConnectionService::getPersonConnectionsById().
     * 2. For each other org, ends active connections via
     *    ConnectionService::endActivePersonOrganizationConnections(), passing
     *    the configured protected relationship types (e.g. admin roles) as
     *    $skipTypes so they are left untouched.
     * 3. Ensures (creates if missing) a default-type relationship to the
     *    roster org via ConnectionService::ensurePersonConnection() — handles
     *    payload building, start date, and idempotency.
     *
     * @param string $personUuid    Person UUID.
     * @param string $rosterOrgUuid Roster org UUID (record['org_uuid']).
     *
     * @see AORM-9.9
     */
    /**
     * Whether the person already has an active connection to the roster org
     * (optionally narrowed to one relationship type slug). Fails closed to
     * "exists" so a lookup error never produces a false member_added.
     */
    private function hasActiveRosterConnection(object $connectionService, string $personUuid, string $rosterOrgUuid, string $relationshipType = ''): bool
    {
        if (!method_exists($connectionService, 'getActivePersonOrganizationConnections')) {
            return true;
        }

        try {
            $existing = $connectionService->getActivePersonOrganizationConnections($personUuid, $rosterOrgUuid);
        } catch (\Throwable $e) {
            if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
                \Wicket()->log()->warning('hasActiveRosterConnection lookup failed: ' . $e->getMessage(), ['source' => 'wicket-aorm']);
            }

            return true;
        }

        if (is_wp_error($existing)) {
            return true;
        }

        if (!is_array($existing)) {
            return !empty($existing);
        }

        if ($relationshipType === '') {
            return !empty($existing);
        }

        foreach ($existing as $connection) {
            if (!is_array($connection)) {
                continue;
            }

            // JSON:API connection rows carry the type under attributes.type.
            $type = (string) ($connection['attributes']['type'] ?? $connection['type'] ?? $connection['connection_type'] ?? '');
            $normalize = static fn (string $value): string => strtolower(str_replace([' ', '-'], '_', trim($value)));

            if ($type === '' || $normalize($type) === $normalize($relationshipType)) {
                return true;
            }
        }

        return false;
    }

    private function endOtherOrgRelationshipsAndEnsureRosterRelationship(string $personUuid, string $rosterOrgUuid): bool
    {
        if ($personUuid === '' || $rosterOrgUuid === '') {
            return false;
        }

        $connectionService = $this->connectionService ?? new \WicketORM\Services\ConnectionService();
        $settings          = $this->settings();

        $skipTypes = array_values(array_filter(
            array_map('strval', (array) ($settings[self::SETTINGS_KEY_PROTECTED_RELATIONSHIP_TYPES] ?? [])),
            fn (string $type): bool => $type !== '',
        ));

        foreach ($this->resolveOtherOrgUuidsFromConnections($connectionService, $personUuid, $rosterOrgUuid) as $otherOrgUuid) {
            $connectionService->endActivePersonOrganizationConnections($personUuid, $otherOrgUuid, $skipTypes);
        }

        // Detect whether the roster relationship existed before this sync so
        // member_added fires only when one is actually created.
        $relationshipType = (string) ($this->settings()[self::SETTINGS_KEY_RELATIONSHIP_TYPE] ?? '');
        $had_connection = $this->hasActiveRosterConnection($connectionService, $personUuid, $rosterOrgUuid, $relationshipType);

        $result = $connectionService->ensurePersonConnection($personUuid, $rosterOrgUuid, $this->buildRelationshipConnectionOverrides());

        if (is_wp_error($result)) {
            return false;
        }

        return !$had_connection;
    }

    /**
     * Build the $overrides argument for ConnectionService::ensurePersonConnection().
     *
     * Returns ['type' => $slug] when wicket_aorm_settings[relationship_type] is set,
     * or [] when it is empty (the "Default" option) so ConnectionService
     * resolves the type itself via RelationshipHelper::get_default_relationship_type().
     *
     * @return array<string, string>
     */
    private function buildRelationshipConnectionOverrides(): array
    {
        $settings = $this->settings();
        $type     = trim((string) ($settings[self::SETTINGS_KEY_RELATIONSHIP_TYPE] ?? self::DEFAULT_RELATIONSHIP_TYPE));

        return $type !== '' ? ['type' => $type] : [];
    }

    /**
     * Resolve the distinct set of org UUIDs (excluding the roster org) that the
     * person currently has a person-to-organization connection with.
     *
     * Reads the person's full connection list via
     * ConnectionService::getPersonConnectionsById() and collects the
     * organization id from each `person_to_organization` connection entry.
     * Active-status filtering for end-dating is delegated to
     * ConnectionService::endActivePersonOrganizationConnections() per org —
     * not reimplemented here.
     *
     * @param \WicketORM\Services\ConnectionService $connectionService
     * @param string                                 $personUuid
     * @param string                                 $rosterOrgUuid
     * @return string[]  Distinct other-org UUIDs.
     *
     * @see AORM-9.9
     */
    private function resolveOtherOrgUuidsFromConnections(
        \WicketORM\Services\ConnectionService $connectionService,
        string $personUuid,
        string $rosterOrgUuid,
    ): array {
        $connections = $connectionService->getPersonConnectionsById($personUuid);

        if (! is_array($connections) || empty($connections['data'])) {
            return [];
        }

        $otherOrgUuids = [];

        foreach ((array) $connections['data'] as $connection) {
            $connectionType = (string) ($connection['attributes']['connection_type'] ?? '');
            $orgUuid        = (string) ($connection['relationships']['organization']['data']['id'] ?? '');

            if ($connectionType !== 'person_to_organization' || $orgUuid === '' || $orgUuid === $rosterOrgUuid) {
                continue;
            }

            $otherOrgUuids[$orgUuid] = true;
        }

        return array_keys($otherOrgUuids);
    }

    /**
     * Extract the person UUID from the first entry in a record's matched_persons.
     *
     * `matched_persons` may arrive as a JSON string (raw DB row) or as a decoded
     * PHP array (pre-processed by StagedRecordsTable). Returns an empty string
     * when no candidates are present or the UUID field is absent.
     *
     * @param array<string, mixed> $record  A row from wp_wicket_aorm_staged_records.
     * @return string  Person UUID, or empty string when none is available.
     */
    private function extractPersonUuidFromMatchedPersons(array $record): string
    {
        $raw = $record['matched_persons'] ?? null;

        $persons = match (true) {
            is_string($raw) => (array) (json_decode($raw, true) ?? []),
            is_array($raw)  => $raw,
            default         => [],
        };

        return (string) ($persons[0]['uuid'] ?? '');
    }
}
