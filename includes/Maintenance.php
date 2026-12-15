<?php
/**
 * Daily housekeeping.
 *
 * @package Airlock
 */

namespace Airlock;

defined( 'ABSPATH' ) || exit;

use Airlock\Audit\AuditLog;
use Airlock\Changesets\ChangesetService;

/**
 * Prunes the audit log and expires abandoned changesets.
 */
final class Maintenance {

	/**
	 * Cron callback.
	 */
	public static function run_daily(): void {
		ChangesetService::expire_stale( (int) Settings::get( 'open_expiry_days' ) );
		AuditLog::prune( (int) Settings::get( 'retention_days' ) );
	}
}
