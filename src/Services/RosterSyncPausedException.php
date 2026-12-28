<?php

declare(strict_types=1);

namespace WicketAORM\Services;

// No direct access
defined('ABSPATH') || exit;

/**
 * Thrown when an organization's sync is paused because its bound roster
 * config is unusable (WWID-3033, plan M7). The sync runner marks the current
 * record failed and stops the batch instead of failing every record.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class RosterSyncPausedException extends \RuntimeException
{
}
