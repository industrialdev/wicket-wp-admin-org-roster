<?php

declare(strict_types=1);

namespace WicketAORM\Rest;

use WicketAORM\Database\ActivityLogTable;
use WicketAORM\Services\ActivityLogger;
use WicketAORM\Services\MdpClient;

/**
 * Roster list/detail/members endpoints.
 *
 * Routes registered under the wicket-aorm/v1 namespace:
 *   GET    /rosters/{org_uuid}/{membership_uuid}          — org+membership detail (AORM-4.1)
 *   GET    /rosters/{org_uuid}/{membership_uuid}/members  — paginated member list (AORM-4.5), optional
 *                                                            ?search= filters by name/email (AORM-4.21)
 *   DELETE /rosters/{org_uuid}/{membership_uuid}/members  — bulk remove members   (AORM-4.9)
 *   POST   /rosters/{org_uuid}/{membership_uuid}/roles    — bulk add/remove roles (AORM-4.10); action
 *                                                            'update' applies add_role_slugs +
 *                                                            remove_role_slugs in one call (Edit Roles modal)
 *   GET   /rosters/{org_uuid}/{membership_uuid}/activity — paginated activity log (AORM-4.18)
 *
 * Logging (AORM-4.15): every mutating operation (delete_members, update_member_roles)
 * calls ActivityLogger::logRosterAction() to write an audit entry and keep the
 * wp_wicket_aorm_roster_meta row current.
 */
class RosterController extends RestController
{
    /**
     * UUID v4 route parameter pattern (lowercase hex with dashes).
     */
    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly ?MdpClient $mdpClient = null,
        private readonly ?ActivityLogger $activityLogger = null,
        private readonly ?ActivityLogTable $activityLogTable = null,
    ) {
    }

    /**
     * Valid values for the `action` parameter on the /roles endpoint.
     */
    private const VALID_ROLE_ACTIONS = ['add', 'remove', self::ROLE_ACTION_UPDATE];

    /**
     * `action` value used by the Edit Roles modal: applies `add_role_slugs`
     * and `remove_role_slugs` together, changing only what differs from each
     * person's current org-scoped roles (see MdpClient::updateMemberRoleChanges()).
     */
    public const ROLE_ACTION_UPDATE = 'update';

    /**
     * Roles an admin can assign/remove from the Roster Assignment tab.
     * Mirrors EDITABLE_ROLES in resources/js/components/EditPermissionsModal.js.
     * Enforced only for the 'update' action; the legacy 'add'/'remove'
     * actions are left unrestricted for backward compatibility.
     */
    public const EDITABLE_ROLE_SLUGS = ['membership_manager', 'org_editor'];

    /**
     * Register all roster routes.
     */
    public function register_routes(): void
    {
        register_rest_route(
            $this->namespace,
            '/rosters/(?P<org_uuid>' . self::UUID_PATTERN . ')/(?P<membership_uuid>' . self::UUID_PATTERN . ')',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_item'],
                    'permission_callback' => [$this, 'get_item_permissions_check'],
                    'args'                => [
                        'org_uuid'        => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'membership_uuid' => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ],
        );

        register_rest_route(
            $this->namespace,
            '/rosters/(?P<org_uuid>' . self::UUID_PATTERN . ')/(?P<membership_uuid>' . self::UUID_PATTERN . ')/members',
            [
                // GET — paginated member list (AORM-4.5)
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_members'],
                    'permission_callback' => [$this, 'get_members_permissions_check'],
                    'args'                => [
                        'org_uuid'        => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'membership_uuid' => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'page'            => [
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                            'default'           => 1,
                        ],
                        'per_page'        => [
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                            'default'           => 25,
                        ],
                        'search'          => [
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                            'default'           => '',
                        ],
                    ],
                ],
                // DELETE — bulk remove members (AORM-4.9)
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => [$this, 'delete_members'],
                    'permission_callback' => [$this, 'delete_members_permissions_check'],
                    'args'                => [
                        'org_uuid'        => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'membership_uuid' => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'person_uuids'    => [
                            'required'          => true,
                            'type'              => 'array',
                            'items'             => ['type' => 'string'],
                            'sanitize_callback' => static function (mixed $value): array {
                                return array_values(array_filter(
                                    array_map('sanitize_text_field', (array) $value),
                                    fn (string $v): bool => $v !== '',
                                ));
                            },
                        ],
                    ],
                ],
            ],
        );

        register_rest_route(
            $this->namespace,
            '/rosters/(?P<org_uuid>' . self::UUID_PATTERN . ')/(?P<membership_uuid>' . self::UUID_PATTERN . ')/roles',
            [
                // POST — bulk add/remove roles (AORM-4.10)
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'update_member_roles'],
                    'permission_callback' => [$this, 'update_member_roles_permissions_check'],
                    'args'                => [
                        'org_uuid'        => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'membership_uuid' => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'person_uuids'    => [
                            'required'          => true,
                            'type'              => 'array',
                            'items'             => ['type' => 'string'],
                            'sanitize_callback' => static function (mixed $value): array {
                                return array_values(array_filter(
                                    array_map('sanitize_text_field', (array) $value),
                                    fn (string $v): bool => $v !== '',
                                ));
                            },
                        ],
                        'action'          => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        // Not required at the route level: the legacy 'add'/'remove'
                        // actions validate it in update_member_roles() (400 when
                        // empty), while action 'update' uses add_role_slugs /
                        // remove_role_slugs instead and never sends it.
                        'role_slugs'        => self::roleSlugListArg(),
                        'add_role_slugs'    => self::roleSlugListArg(),
                        'remove_role_slugs' => self::roleSlugListArg(),
                    ],
                ],
            ],
        );

        register_rest_route(
            $this->namespace,
            '/rosters/(?P<org_uuid>' . self::UUID_PATTERN . ')/(?P<membership_uuid>' . self::UUID_PATTERN . ')/activity',
            [
                // GET — paginated activity log (AORM-4.18)
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_activity'],
                    'permission_callback' => [$this, 'get_activity_permissions_check'],
                    'args'                => [
                        'org_uuid'        => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'membership_uuid' => [
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'page'            => [
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                            'default'           => 1,
                        ],
                        'per_page'        => [
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                            'default'           => 20,
                        ],
                        'action'          => [
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'level'           => [
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'date_from'       => [
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'date_to'         => [
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ],
        );
    }

    /**
     * Permission check for GET /rosters/{org_uuid}/{membership_uuid}.
     *
     * @param \WP_REST_Request $request
     */
    public function get_item_permissions_check($request): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Handle GET /rosters/{org_uuid}/{membership_uuid}.
     *
     * Fetches org + membership detail from the MDP and returns a flat JSON
     * representation suitable for consumption by the React detail view.
     *
     * Returns 404 when no matching record is found in the MDP.
     *
     * @param \WP_REST_Request $request
     */
    public function get_item($request): \WP_REST_Response
    {
        $orgUuid        = (string) $request->get_param('org_uuid');
        $membershipUuid = (string) $request->get_param('membership_uuid');

        $client = $this->mdpClient ?? new MdpClient();
        $data   = $client->getOrgMembershipDetail($membershipUuid);

        if (empty($data)) {
            return new \WP_REST_Response(['message' => 'Roster not found.'], 404);
        }

        return new \WP_REST_Response($data, 200);
    }

    /**
     * Permission check for GET /rosters/{org_uuid}/{membership_uuid}/members.
     *
     * @param \WP_REST_Request $request
     */
    public function get_members_permissions_check($request): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Handle GET /rosters/{org_uuid}/{membership_uuid}/members.
     *
     * Fetches the list of people assigned to the roster from the MDP and
     * returns a paginated JSON payload with member details.
     *
     * Accepts an optional `search` param (AORM-4.21) that filters the result
     * to members whose name or email address contains the given term —
     * passed straight through to MdpClient::getRosterMembers(), which applies
     * it as a Ransack `filter[]` param on the MDP request.
     *
     * @param \WP_REST_Request $request
     */
    public function get_members($request): \WP_REST_Response
    {
        $orgUuid        = (string) $request->get_param('org_uuid');
        $membershipUuid = (string) $request->get_param('membership_uuid');
        $page           = max(1, (int) ($request->get_param('page') ?? 1));
        $perPage        = max(1, (int) ($request->get_param('per_page') ?? 10));
        $search         = (string) ($request->get_param('search') ?? '');

        $client = $this->mdpClient ?? new MdpClient();
        // pin_owner: the membership owner is returned separately under
        // `owner` (and excluded from `members`) so the UI can show them as a
        // sticky first row on every page/search, member or not.
        $result = $client->getRosterMembers($orgUuid, $membershipUuid, [
            'page'      => $page,
            'per_page'  => $perPage,
            'search'    => $search,
            'pin_owner' => true,
        ]);

        return new \WP_REST_Response($result, 200);
    }

    /**
     * Permission check for DELETE /rosters/{org_uuid}/{membership_uuid}/members.
     *
     * @param \WP_REST_Request $request
     */
    public function delete_members_permissions_check($request): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Handle DELETE /rosters/{org_uuid}/{membership_uuid}/members.
     *
     * Accepts a JSON body with a `person_uuids` array.  Delegates to
     * MdpClient::removeRosterMembers() which removes each person's
     * person_membership record and strips any configured security roles
     * scoped to the roster org.
     *
     * Returns 400 when `person_uuids` is absent or empty.
     * Returns 200 with `{removed, failed}` lists on success (partial
     * successes are allowed — callers should inspect `failed` and retry
     * or surface errors to the admin).
     *
     * @param \WP_REST_Request $request
     */
    public function delete_members($request): \WP_REST_Response
    {
        $orgUuid        = (string) $request->get_param('org_uuid');
        $membershipUuid = (string) $request->get_param('membership_uuid');
        $personUuids    = (array) ($request->get_param('person_uuids') ?? []);

        if (empty($personUuids)) {
            return new \WP_REST_Response(
                ['message' => 'person_uuids must be a non-empty array.'],
                400,
            );
        }

        $client = $this->mdpClient ?? new MdpClient();
        $result = $client->removeRosterMembers($orgUuid, $membershipUuid, $personUuids);

        if (!empty($result['paused'])) {
            return new \WP_REST_Response(
                [
                    'message' => (string) $result['paused'],
                    'paused'  => true,
                    'removed' => [],
                    'failed'  => $result['failed'] ?? [],
                ],
                409,
            );
        }

        // ── Audit log + roster_meta update (AORM-4.15) ───────────────────
        $removedCount = count($result['removed']);
        $failedCount  = count($result['failed']);
        $rosterStatus = $failedCount > 0 ? 'has_failures' : 'idle';
        $message      = sprintf(
            '%d member(s) removed from roster%s.',
            $removedCount,
            $failedCount > 0 ? ", {$failedCount} failed" : '',
        );

        $logger = $this->activityLogger ?? new ActivityLogger();
        $logger->logRosterAction(
            $orgUuid,
            $membershipUuid,
            'members_removed',
            $message,
            [
                'removed' => $result['removed'],
                'failed'  => $result['failed'],
            ],
            $rosterStatus,
        );

        return new \WP_REST_Response($result, 200);
    }

    /**
     * Permission check for POST /rosters/{org_uuid}/{membership_uuid}/roles.
     *
     * @param \WP_REST_Request $request
     */
    public function update_member_roles_permissions_check($request): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Handle POST /rosters/{org_uuid}/{membership_uuid}/roles.
     *
     * Accepts a JSON body with `person_uuids` (array), `action` ('add'|'remove'),
     * and `role_slugs` (array).  Delegates to MdpClient::updateMemberRoles()
     * which adds or removes touch-point role assignments scoped to the roster org.
     *
     * `action: 'update'` (Edit Roles modal) instead takes `add_role_slugs` and
     * `remove_role_slugs` — see update_member_role_changes().
     *
     * Returns 400 when required params are absent/empty or when `action` is
     * not 'add', 'remove' or 'update'.
     * Returns 200 with `{updated, failed}` lists on success (partial successes
     * are allowed — callers should inspect `failed` and surface errors to the admin).
     *
     * @param \WP_REST_Request $request
     */
    public function update_member_roles($request): \WP_REST_Response
    {
        $orgUuid        = (string) $request->get_param('org_uuid');
        $membershipUuid = (string) $request->get_param('membership_uuid');
        $personUuids    = (array) ($request->get_param('person_uuids') ?? []);
        $action         = (string) ($request->get_param('action') ?? '');
        $roleSlugs      = (array) ($request->get_param('role_slugs') ?? []);

        if (empty($personUuids)) {
            return new \WP_REST_Response(
                ['message' => 'person_uuids must be a non-empty array.'],
                400,
            );
        }

        if (! in_array($action, self::VALID_ROLE_ACTIONS, true)) {
            return new \WP_REST_Response(
                ['message' => 'action must be one of: ' . implode(', ', self::VALID_ROLE_ACTIONS) . '.'],
                400,
            );
        }

        if ($action === self::ROLE_ACTION_UPDATE) {
            return $this->update_member_role_changes($request, $orgUuid, $membershipUuid, $personUuids);
        }

        if (empty($roleSlugs)) {
            return new \WP_REST_Response(
                ['message' => 'role_slugs must be a non-empty array.'],
                400,
            );
        }

        $client = $this->mdpClient ?? new MdpClient();
        $result = $client->updateMemberRoles($orgUuid, $membershipUuid, $personUuids, $action, $roleSlugs);

        // ── Audit log + roster_meta update (AORM-4.15) ───────────────────
        $updatedCount = count($result['updated']);
        $failedCount  = count($result['failed']);
        $rosterStatus = $failedCount > 0 ? 'has_failures' : 'idle';
        $actionLabel  = $action === 'add' ? 'added' : 'removed';
        $message      = sprintf(
            'Role(s) %s for %d member(s)%s.',
            $actionLabel,
            $updatedCount,
            $failedCount > 0 ? ", {$failedCount} failed" : '',
        );

        $logger = $this->activityLogger ?? new ActivityLogger();
        $logger->logRosterAction(
            $orgUuid,
            $membershipUuid,
            "roles_{$actionLabel}",
            $message,
            [
                'action'     => $action,
                'role_slugs' => $roleSlugs,
                'updated'    => $result['updated'],
                'failed'     => $result['failed'],
            ],
            $rosterStatus,
        );

        return new \WP_REST_Response($result, 200);
    }

    /**
     * Handle `action: 'update'` on POST /rosters/{org_uuid}/{membership_uuid}/roles.
     *
     * Used by the Edit Roles modal, which merges the old Add/Remove Role(s)
     * flows: checking a role adds it, unchecking an active role removes it.
     * Body: `add_role_slugs` (array) and `remove_role_slugs` (array) — at
     * least one must be non-empty, every slug must be in EDITABLE_ROLE_SLUGS,
     * and the same slug cannot appear in both lists.
     *
     * Delegates to MdpClient::updateMemberRoleChanges(), which only POSTs
     * roles a person doesn't already have and only DELETEs roles they do,
     * reporting people who needed no change under `unchanged`.
     *
     * Returns 200 `{updated, failed, unchanged}`; 400 on invalid input.
     *
     * @param \WP_REST_Request $request
     * @param string[]         $personUuids
     */
    private function update_member_role_changes(
        $request,
        string $orgUuid,
        string $membershipUuid,
        array $personUuids,
    ): \WP_REST_Response {
        $addSlugs    = $this->normalizeRoleSlugList($request->get_param('add_role_slugs'));
        $removeSlugs = $this->normalizeRoleSlugList($request->get_param('remove_role_slugs'));

        if (empty($addSlugs) && empty($removeSlugs)) {
            return new \WP_REST_Response(
                ['message' => 'add_role_slugs or remove_role_slugs must contain at least one role.'],
                400,
            );
        }

        $unsupported = array_diff(array_merge($addSlugs, $removeSlugs), self::EDITABLE_ROLE_SLUGS);

        if (! empty($unsupported)) {
            return new \WP_REST_Response(
                ['message' => 'Unsupported role(s). Allowed roles: ' . implode(', ', self::EDITABLE_ROLE_SLUGS) . '.'],
                400,
            );
        }

        if (! empty(array_intersect($addSlugs, $removeSlugs))) {
            return new \WP_REST_Response(
                ['message' => 'A role cannot be both added and removed in the same request.'],
                400,
            );
        }

        $client = $this->mdpClient ?? new MdpClient();
        $result = $client->updateMemberRoleChanges($orgUuid, $membershipUuid, $personUuids, $addSlugs, $removeSlugs);

        $updatedCount   = count($result['updated']);
        $failedCount    = count($result['failed']);
        $unchangedCount = count($result['unchanged']);
        $rosterStatus   = $failedCount > 0 ? 'has_failures' : 'idle';
        $message        = sprintf(
            'Roles updated for %d member(s)%s%s.',
            $updatedCount,
            $unchangedCount > 0 ? ", {$unchangedCount} unchanged" : '',
            $failedCount > 0 ? ", {$failedCount} failed" : '',
        );

        $logger = $this->activityLogger ?? new ActivityLogger();
        $logger->logRosterAction(
            $orgUuid,
            $membershipUuid,
            'roles_updated',
            $message,
            [
                'action'            => self::ROLE_ACTION_UPDATE,
                'add_role_slugs'    => $addSlugs,
                'remove_role_slugs' => $removeSlugs,
                'updated'           => $result['updated'],
                'failed'            => $result['failed'],
                'unchanged'         => $result['unchanged'],
            ],
            $rosterStatus,
        );

        return new \WP_REST_Response($result, 200);
    }

    /**
     * Route arg definition for an optional list of role slugs on POST /roles.
     *
     * @return array<string, mixed>
     */
    private static function roleSlugListArg(): array
    {
        return [
            'required'          => false,
            'type'              => 'array',
            'items'             => ['type' => 'string'],
            'sanitize_callback' => static function (mixed $value): array {
                return array_values(array_filter(
                    array_map('sanitize_key', (array) $value),
                    fn (string $v): bool => $v !== '',
                ));
            },
        ];
    }

    /**
     * Normalize a role-slug request param into a de-duplicated list of
     * non-empty strings. Non-array input yields an empty list.
     *
     * @param mixed $value
     *
     * @return list<string>
     */
    private function normalizeRoleSlugList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $slugs = [];

        foreach ($value as $slug) {
            if (! is_string($slug)) {
                continue;
            }

            $slug = trim($slug);

            if ($slug !== '' && ! in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * Permission check for GET /rosters/{org_uuid}/{membership_uuid}/activity.
     *
     * @param \WP_REST_Request $request
     */
    public function get_activity_permissions_check($request): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Handle GET /rosters/{org_uuid}/{membership_uuid}/activity.
     *
     * Returns a paginated, optionally filtered list of audit log entries for
     * the given roster. Entries are sourced from wp_wicket_aorm_logs and
     * normalised into a flat JSON-friendly shape. Results are ordered newest
     * first.
     *
     * Supported query parameters:
     *   page      — 1-based page number (default 1).
     *   per_page  — rows per page (default 20).
     *   action    — filter by exact action slug (e.g. 'members_removed').
     *   level     — filter by log level ('info', 'warning', 'error', 'debug').
     *   date_from — lower bound date (YYYY-MM-DD).
     *   date_to   — upper bound date (YYYY-MM-DD).
     *
     * @param \WP_REST_Request $request
     */
    public function get_activity($request): \WP_REST_Response
    {
        $orgUuid        = (string) $request->get_param('org_uuid');
        $membershipUuid = (string) $request->get_param('membership_uuid');

        $logTable = $this->activityLogTable ?? new ActivityLogTable();
        $result   = $logTable->getEntries($orgUuid, $membershipUuid, [
            'page'      => max(1, (int) ($request->get_param('page') ?? 1)),
            'per_page'  => max(1, (int) ($request->get_param('per_page') ?? 20)),
            'action'    => (string) ($request->get_param('action') ?? ''),
            'level'     => (string) ($request->get_param('level') ?? ''),
            'date_from' => (string) ($request->get_param('date_from') ?? ''),
            'date_to'   => (string) ($request->get_param('date_to') ?? ''),
        ]);

        return new \WP_REST_Response($result, 200);
    }
}
