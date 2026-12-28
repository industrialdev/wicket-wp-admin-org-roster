<?php

declare(strict_types=1);

namespace WicketAORM;

/**
 * Plugin singleton orchestrator.
 *
 * Registers admin menus, hooks, and initialises sub-components.
 */
final class Main
{
    private static ?self $instance = null;

    private function __construct()
    {
        $this->registerHooks();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Register WordPress hooks and filters.
     */
    private function registerHooks(): void
    {
        // Admin menu pages. Explicit priority so the ACC tether handshake
        // (AdminMenu::MENU_PRIORITY = 9) has already registered its menu.
        add_action('admin_menu', [$this, 'registerAdminMenus'], Admin\MenuPage::MENU_PRIORITY);

        // Per-org roster config binding handler (WWID-3033, plan M3 T3).
        (new Admin\RosterBinding())->register();

        // AORM-11.2: Register AORM settings via the WordPress Settings API.
        add_action('admin_init', [$this, 'registerSettings']);

        // Settings page "Fix stuck sessions" button (admin-post.php handler).
        add_action(
            'admin_post_' . Admin\StuckSessionsSection::ACTION,
            [new Admin\StuckSessionsSection(), 'handle'],
        );

        // REST API routes.
        add_action('rest_api_init', [$this, 'registerRestRoutes']);

        // Enqueue admin assets.
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);

        // AORM-7.2: Background MDP matching job — fired by Action Scheduler or
        // WP-Cron with the upload_session_id as the first (and only) argument.
        add_action(
            Services\MatchingJobRunner::HOOK,
            [new Services\MatchingJobRunner(), 'handle'],
        );

        // AORM-9.3: Background MDP sync job — fired by Action Scheduler or
        // WP-Cron with upload_session_id and ids as arguments.
        add_action(
            Services\SyncJobRunner::HOOK,
            [new Services\SyncJobRunner(), 'handle'],
            10,
            2,
        );

        // AORM-13.4: Daily cleanup job — purges completed staged records older
        // than the configured TTL (wicket_aorm_settings[cleanup_ttl_days]).
        add_action(
            Services\CleanupJobRunner::HOOK,
            [new Services\CleanupJobRunner(), 'handle'],
        );

        // AORM-13.4: Re-schedule the daily cleanup event on init in case the
        // scheduled event was cleared (e.g. after a database reset or a
        // wp_unschedule_hook call by a third party).  The scheduling happens on
        // every request but is cheap — wp_next_scheduled() returns immediately
        // when the event is already queued.
        add_action('init', [$this, 'maybeScheduleCleanup'], 20);
    }

    /**
     * Ensure the daily cleanup cron event is scheduled.
     *
     * Idempotent: does nothing when the event is already queued.  Called on
     * every 'init' (priority 20) as a resilience measure so the schedule
     * survives a cron purge without requiring plugin deactivation/reactivation.
     *
     * @see AORM-13.4
     */
    public function maybeScheduleCleanup(): void
    {
        if (! wp_next_scheduled(Services\CleanupJobRunner::HOOK)) {
            wp_schedule_event(time(), 'daily', Services\CleanupJobRunner::HOOK);
        }
    }

    /**
     * Register AORM settings and settings sections/fields via the WordPress Settings API.
     *
     * @see AORM-11.2
     * @see AORM-11.3
     */
    public function registerSettings(): void
    {
        $settingsPage = new Admin\SettingsPage();
        $settingsPage->registerSettings();
        $settingsPage->registerSections();
    }

    /**
     * Register admin menu pages.
     */
    public function registerAdminMenus(): void
    {
        $menuPage = new Admin\MenuPage();
        $menuPage->register();
    }

    /**
     * Register REST API routes.
     */
    public function registerRestRoutes(): void
    {
        (new Rest\RosterController())->register_routes();
        (new Rest\IndividualController())->register_routes();
        (new Rest\UploadController())->register_routes();
        (new Rest\StagedRecordController())->register_routes();
        (new Rest\SyncController())->register_routes();
        (new Rest\UploadStatusController())->register_routes();   // AORM-7.11
        (new Rest\UploadStagedController())->register_routes();    // AORM-8.1
        (new Rest\ReplacementDiffController())->register_routes(); // AORM-8B.4
        (new Rest\StagedMatchesController())->register_routes();  // AORM-8B.12
        (new Rest\StagedResolveController())->register_routes();  // AORM-8B.18
        (new Rest\CommitController())->register_routes();          // AORM-9.2
        (new Rest\SyncStatusController())->register_routes();     // AORM-9.28
        (new Rest\ActiveSessionController())->register_routes();  // AORM-7 cross-browser
        (new Rest\RosterSeatsController())->register_routes();    // Seat capacity (Add Individual warning)
    }

    /**
     * Enqueue admin scripts and styles.
     *
     * @param string $hookSuffix The current admin page hook suffix passed by
     *                           the admin_enqueue_scripts action.
     */
    public function enqueueAssets(string $hookSuffix): void
    {
        $assets = new Assets();
        $assets->enqueue($hookSuffix);
    }

    /**
     * Prevent cloning.
     */
    private function __clone()
    {
    }
}
