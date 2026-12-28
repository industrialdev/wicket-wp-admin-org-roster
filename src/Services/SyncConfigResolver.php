<?php

declare(strict_types=1);

namespace WicketAORM\Services;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Resolve the roster sync settings for one organization (WWID-3033, plan M7).
 *
 * Reads the org-scoped roster config through account-centre
 * ConfigService::forOrg(). Unbound orgs fall back to the legacy
 * wicket_aorm_settings option, byte-identical to before. A bound but
 * unusable config (missing, unpublished, unsupported type, or a lookup
 * failure) pauses that org's sync: no silent fallback to the global option.
 * When account-centre does not ship forOrg (older ACC), the legacy option
 * is used.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class SyncConfigResolver
{
    /** Account-centre roster config service. */
    public const ACC_SERVICE = '\\WicketAcc\\RosterConfigs\\ConfigService';

    /** Org-scoped config wrapper class. */
    public const ACC_SCOPED = '\\WicketAcc\\RosterConfigs\\OrgScopedConfig';

    /**
     * Defaults matching the M1 T4 key map (account-centre SettingsMigration).
     *
     * @var array<string, mixed>
     */
    private const DEFAULTS = [
        'base_member_role' => '',
        'relationship_type' => '',
        'protected_relationship_types' => [],
        'email_address_type' => 'work',
        'phone_number_type' => 'work',
        'phone_match_type' => '',
        'security_roles' => [],
        'sync_batch_size' => 50,
        'cleanup_ttl_days' => 30,
        'merge_rules' => [
            'first_name' => 'imported',
            'last_name' => 'imported',
            'email' => 'imported',
            'phone' => 'imported',
            'title' => 'imported',
        ],
    ];

    /**
     * @return array<string, mixed>|WP_Error Settings array, or a paused error.
     */
    public function resolve(string $orgUuid): array|WP_Error
    {
        $orgUuid = strtolower(trim($orgUuid));

        if ($orgUuid === '' || !$this->accSupportsForOrg()) {
            return $this->legacySettings();
        }

        // Non-UUID org ids (legacy test fixtures) can never be bound.
        if (function_exists('wp_is_uuid') && !wp_is_uuid($orgUuid)) {
            return $this->legacySettings();
        }

        // A cron job can run before ACC's admin_init/rest_api_init migrator:
        // make sure the bindings table exists so an unbound org is not paused
        // by a missing table after an upgrade. Only instantiate the migrator
        // when the stored schema version is behind (Migrator attaches hooks
        // on construction, so this must not run per record).
        if (
            class_exists('\\WicketAcc\\RosterConfigs\\Migrator')
            && function_exists('get_option')
            && get_option(\WicketAcc\RosterConfigs\Migrator::DB_VERSION_OPTION, '') !== \WicketAcc\RosterConfigs\Migrator::DB_VERSION
        ) {
            try {
                (new \WicketAcc\RosterConfigs\Migrator())->run();
            } catch (\Throwable $e) {
                $this->log('migrator run failed: ' . $e->getMessage());
            }
        }

        $serviceClass = self::ACC_SERVICE;
        $service = new $serviceClass();

        try {
            $scoped = $service->forOrg($orgUuid);
        } catch (\Throwable $e) {
            $this->log('forOrg failed: ' . $e->getMessage());

            return $this->paused('The roster configuration could not be read, so sync is paused for this organization.');
        }

        if ($scoped instanceof WP_Error) {
            return $this->paused('The roster configuration bound to this organization is not usable, so sync is paused. ' . $scoped->get_error_message());
        }

        // Unbound: legacy option, byte-identical to today. A null from forOrg
        // can also mean "bound but the resolve filter dropped the config";
        // check the binding so a bound org never silently falls back.
        if ($scoped === null) {
            $binding = $this->bindingFor($service, $orgUuid);

            if ($binding instanceof WP_Error) {
                return $this->paused('The roster binding could not be read, so sync is paused for this organization.');
            }

            if ($binding !== null) {
                return $this->paused('The roster configuration bound to this organization is not usable, so sync is paused.');
            }

            return $this->legacySettings();
        }

        $scopedClass = self::ACC_SCOPED;

        if (!$scoped instanceof $scopedClass) {
            return $this->paused('The roster configuration bound to this organization is not usable, so sync is paused.');
        }

        $row = $scoped->rosterConfig();

        // A config supplied only by the resolve filter for an unbound org has
        // no stored row; keep the legacy option for those orgs.
        if ($scoped->configId() <= 0) {
            return $this->legacySettings();
        }

        $scopedConfig = is_array($scoped->config()) ? $scoped->config() : [];
        $rosterSection = is_array($scopedConfig['roster'] ?? null) ? $scopedConfig['roster'] : [];
        $settings = is_array($rosterSection['settings'] ?? null)
            ? $rosterSection['settings']
            : (is_array($row['settings'] ?? null) ? $row['settings'] : []);

        // Strategy first (the resolve filter may change it), then the stored
        // roster type. AORM sync only implements the relationship and direct
        // assignment paths; anything else pauses instead of falling back.
        $strategy = $scopedConfig['membership']['strategy'] ?? null;
        $type = is_string($strategy) && $strategy !== ''
            ? $strategy
            : (string) ($row['roster_type'] ?? '');

        if ($type === 'direct_assignment' || $type === 'direct') {
            $aormType = SyncService::ROSTER_TYPE_DIRECT_ASSIGNMENT;
        } elseif ($type === 'relationship' || $type === 'cascading' || $type === 'cascade') {
            $aormType = SyncService::ROSTER_TYPE_RELATIONSHIP;
        } else {
            return $this->paused('The roster configuration type is not supported by AORM sync yet, so sync is paused for this organization.');
        }

        $resolved = self::DEFAULTS;

        foreach ($resolved as $key => $default) {
            if (array_key_exists($key, $settings)) {
                $resolved[$key] = $settings[$key];
            }
        }

        // Normalize the fields whose stored shape can vary.
        foreach (['email_address_type', 'phone_number_type'] as $contactKey) {
            $resolved[$contactKey] = is_string($resolved[$contactKey]) ? trim($resolved[$contactKey]) : '';

            if ($resolved[$contactKey] === '') {
                $resolved[$contactKey] = self::DEFAULTS[$contactKey];
            }
        }

        foreach (['security_roles', 'protected_relationship_types'] as $listKey) {
            $resolved[$listKey] = $this->slugList($resolved[$listKey]);
        }

        $resolved['merge_rules'] = \WicketAORM\Services\MergeRules::normalize($resolved['merge_rules'] ?? []);
        $resolved['roster_type'] = $aormType;
        $resolved['config_id'] = $scoped->configId();

        return $resolved;
    }

    /**
     * Binding lookup for one org (org first, then group): null when unbound,
     * WP_Error when the lookup failed.
     *
     * @param object $service ACC ConfigService instance.
     */
    private function bindingFor(object $service, string $orgUuid): array|WP_Error|null
    {
        foreach (['bindingForOrg', 'bindingForGroup'] as $method) {
            if (!method_exists($service, $method)) {
                continue;
            }

            try {
                $binding = $service->{$method}($orgUuid);
            } catch (\Throwable $e) {
                $this->log($method . ' failed: ' . $e->getMessage());

                return new WP_Error('roster_binding_lookup_failed', 'The roster binding could not be read.');
            }

            if ($binding instanceof WP_Error) {
                return $binding;
            }

            if (is_array($binding)) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * Legacy option read, unchanged.
     *
     * @return array<string, mixed>
     */
    public function legacySettings(): array
    {
        return (array) get_option(SyncService::SETTINGS_OPTION, []);
    }

    /**
     * Normalize a stored slug list (array or comma-separated string) to
     * unique non-empty strings.
     *
     * @return string[]
     */
    private function slugList(mixed $value): array
    {
        $items = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : []);
        $out = [];

        foreach ($items as $item) {
            if (is_scalar($item)) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $out[] = $item;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function log(string $message): void
    {
        if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
            \Wicket()->log()->warning($message, ['source' => 'wicket-aorm']);
        }
    }

    private function accSupportsForOrg(): bool
    {
        global $wpdb;

        // The AORM unit shim environment has no database: stay on legacy.
        if (defined('WICKET_AORM_DOING_TESTING') && WICKET_AORM_DOING_TESTING) {
            return false;
        }

        return $wpdb !== null
            && class_exists(self::ACC_SERVICE)
            && method_exists(self::ACC_SERVICE, 'forOrg')
            && method_exists(self::ACC_SERVICE, 'bindingForOrg')
            && class_exists(self::ACC_SCOPED);
    }

    private function paused(string $message): WP_Error
    {
        return new WP_Error('roster_config_paused', $message);
    }
}
