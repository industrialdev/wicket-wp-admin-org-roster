<?php

declare(strict_types=1);

namespace WicketAORM\Admin;

use WP_Error;

/**
 * Per-org roster config binding UI and handler (WWID-3033, plan M3 T3).
 *
 * The bindings live in account-centre. AORM never writes their tables: it
 * calls account-centre's ConfigService::bindOrg() / unbindOrg() /
 * bindingForOrg(). When the ConfigService is absent (older account-centre),
 * the UI says so and no write path exists.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class RosterBinding
{
    public const ACTION = 'wicket_aorm_bind_roster_config';

    public const NONCE_PREFIX = 'wicket_aorm_bind_roster_config_';

    public const NOTICE_TRANSIENT_PREFIX = 'wicket_aorm_binding_notice_';

    /** Class name of the account-centre service that owns the bindings. */
    private const CONFIG_SERVICE = '\\WicketAcc\\RosterConfigs\\ConfigService';

    /**
     * Whether account-centre ships the roster ConfigService.
     */
    public static function accAvailable(): bool
    {
        if (! class_exists(self::CONFIG_SERVICE)) {
            return false;
        }

        foreach (['bindOrg', 'unbindOrg', 'bindingForOrg', 'all', 'get'] as $method) {
            if (! method_exists(self::CONFIG_SERVICE, $method)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Memoized published configs for this request (one query per page).
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $publishedCache = null;

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    /**
     * Published configs offered in the binding select.
     *
     * @return array<int, array<string, mixed>>
     */
    public function publishedConfigs(): array
    {
        if (! self::accAvailable()) {
            return [];
        }

        if ($this->publishedCache !== null) {
            return $this->publishedCache;
        }

        $class = self::CONFIG_SERVICE;
        $service = new $class();
        $configs = $service->all(['statuses' => ['published']]);

        $this->publishedCache = is_array($configs) ? $configs : [];

        return $this->publishedCache;
    }

    /**
     * Binding config id for one org: null when unbound, WP_Error when the
     * lookup itself failed (fail closed, never shown as "None").
     *
     * @return int|WP_Error|null
     */
    public function bindingConfigIdForOrg(string $orgUuid): int|WP_Error|null
    {
        $orgUuid = strtolower(trim($orgUuid));

        if (! self::accAvailable() || $orgUuid === '') {
            return null;
        }

        $class = self::CONFIG_SERVICE;
        $service = new $class();
        $binding = $service->bindingForOrg($orgUuid);

        if ($binding instanceof WP_Error) {
            return $binding;
        }

        if ($binding === null || ! is_array($binding)) {
            return null;
        }

        return (int) ($binding['config_id'] ?? 0);
    }

    /**
     * Binding for one org, or null when unbound / unavailable. A lookup
     * failure returns the WP_Error.
     *
     * @return array{config_id: int, name: string}|WP_Error|null
     */
    public function bindingForOrg(string $orgUuid): array|WP_Error|null
    {
        $configId = $this->bindingConfigIdForOrg($orgUuid);

        if ($configId instanceof WP_Error || $configId === null) {
            return $configId;
        }

        $class = self::CONFIG_SERVICE;
        $service = new $class();
        $config = $service->get($configId);

        return [
            'config_id' => $configId,
            'name'      => is_array($config) ? (string) $config['name'] : '#' . $configId,
        ];
    }

    /**
     * Per-org binding control rendered inside the list table row.
     *
     * @param array<int, array<string, mixed>> $configs Published configs.
     */
    public function renderRowControl(string $orgUuid, ?array $bound, array $configs): void
    {
        $orgUuid = strtolower(trim($orgUuid));

        if (! self::accAvailable()) {
            echo '<span class="description">' . esc_html__('Requires updated Account Centre', 'wicket-aorm') . '</span>';

            return;
        }

        $currentId = (int) ($bound['config_id'] ?? 0);

        if ($configs === [] && $currentId === 0) {
            echo '<span class="description">' . esc_html__('No published configurations', 'wicket-aorm') . '</span>';

            return;
        }

        // A bound config that is no longer published still shows as an option
        // so the admin can see it and clear the binding.
        if ($currentId > 0 && $bound !== null) {
            $found = false;
            foreach ($configs as $config) {
                if ((int) $config['id'] === $currentId) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                $configs[] = ['id' => $currentId, 'name' => (string) ((isset($bound['name']) && (string) $bound['name'] !== '') ? (string) $bound['name'] : '#' . $currentId)];
            }
        }

        $nonce = wp_create_nonce(self::NONCE_PREFIX . $orgUuid);
        ?>
        <select class="aorm-bind-config-select" data-aorm-bind-select="<?php echo esc_attr($orgUuid); ?>"
            aria-label="<?php echo esc_attr__('Roster configuration for this organization', 'wicket-aorm'); ?>">
            <option value="0"><?php esc_html_e('— None —', 'wicket-aorm'); ?></option>
            <?php foreach ($configs as $config) : ?>
                <option value="<?php echo esc_attr((string) $config['id']); ?>" <?php selected($currentId, (int) $config['id']); ?>>
                    <?php echo esc_html((string) $config['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="button button-small aorm-bind-config-btn"
            data-org="<?php echo esc_attr($orgUuid); ?>"
            data-nonce="<?php echo esc_attr($nonce); ?>"
            data-config="select"><?php esc_html_e('Save', 'wicket-aorm'); ?></button>
        <?php
    }

    /**
     * Admin-post handler: bind or unbind one org through account-centre.
     */
    public function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'wicket-aorm'), '', ['response' => 405]);
        }

        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to bind roster configurations.', 'wicket-aorm'), '', ['response' => 403]);
        }

        $orgUuid = isset($_POST['org_uuid']) && is_string($_POST['org_uuid'])
            ? strtolower(trim(wp_unslash($_POST['org_uuid'])))
            : '';

        check_admin_referer(self::NONCE_PREFIX . $orgUuid);

        $rawConfigId = isset($_POST['config_id']) && is_scalar($_POST['config_id'])
            ? trim((string) wp_unslash($_POST['config_id']))
            : '';

        $configId = self::parseConfigId($rawConfigId);

        if ($configId === null) {
            $this->setNotice('error', __('Invalid configuration selection.', 'wicket-aorm'));
            $this->redirectBack();
        }

        $result = $this->process($orgUuid, $configId);

        if ($result instanceof WP_Error) {
            $this->setNotice('error', $result->get_error_message());
        } else {
            $this->setNotice(
                'success',
                $configId > 0
                    ? __('Organization bound to the configuration.', 'wicket-aorm')
                    : __('Organization unbound from its configuration.', 'wicket-aorm'),
            );
        }

        $this->redirectBack();
    }

    /**
     * Parse the submitted config id: a non-negative integer string, or null
     * when the value is missing or junk (never silently treated as unbind).
     */
    public static function parseConfigId(string $raw): ?int
    {
        if ($raw === '' || ! ctype_digit($raw)) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * Redirect back to the list with its filters/search/sort intact when the
     * referer is the roster list; otherwise to the bare list page.
     */
    private function redirectBack(): never
    {
        $referer = wp_get_referer();
        $refererQuery = [];
        $refererQueryString = is_string($referer) ? wp_parse_url($referer, PHP_URL_QUERY) : null;

        if (is_string($refererQueryString)) {
            parse_str($refererQueryString, $refererQuery);
        }

        if (is_string($referer) && ($refererQuery['page'] ?? '') === MenuPage::MENU_SLUG) {
            wp_safe_redirect($referer);
        } else {
            wp_safe_redirect(admin_url('admin.php?page=' . MenuPage::MENU_SLUG));
        }

        exit;
    }

    /**
     * Bind (configId > 0) or unbind (configId 0) one org.
     */
    public function process(string $orgUuid, int $configId): true|WP_Error
    {
        if (! self::accAvailable()) {
            return new WP_Error(
                'aorm_binding_unavailable',
                __('Binding requires an updated Account Centre plugin.', 'wicket-aorm'),
            );
        }

        if ($orgUuid === '') {
            return new WP_Error('aorm_binding_invalid_org', __('Invalid organization.', 'wicket-aorm'));
        }

        $class = self::CONFIG_SERVICE;
        $service = new $class();

        $result = $configId > 0
            ? $service->bindOrg($orgUuid, $configId)
            : $service->unbindOrg($orgUuid);

        return $result instanceof WP_Error ? $result : true;
    }

    public function setNotice(string $type, string $message): void
    {
        set_transient(
            self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
            ['type' => $type, 'message' => $message],
            (defined('MINUTE_IN_SECONDS') ? 5 * MINUTE_IN_SECONDS : 300),
        );
    }

    public function renderNotice(): void
    {
        $key = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
        $notice = get_transient($key);

        if (! is_array($notice)) {
            return;
        }

        delete_transient($key);

        $type = in_array($notice['type'] ?? '', ['success', 'error'], true) ? (string) $notice['type'] : 'info';

        printf(
            '<div class="notice notice-%s"><p>%s</p></div>',
            esc_attr($type),
            esc_html((string) ($notice['message'] ?? '')),
        );
    }
}
