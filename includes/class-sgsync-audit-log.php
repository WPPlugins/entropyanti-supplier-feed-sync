<?php
/**
 * Audit Log storage for the last 20 manual sync runs.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_Audit_Log
 */
class SGSYNC_Audit_Log {

	/**
	 * Maximum number of stored sync runs.
	 */
	const MAX_ENTRIES = 20;

	/**
	 * Return stored audit entries, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_entries() {
		$entries = get_option( SGSYNC_OPTION_AUDIT_LOG, array() );
		if ( ! is_array( $entries ) ) {
			return array();
		}
		return $entries;
	}

	/**
	 * Record a completed sync run and trim history to MAX_ENTRIES.
	 *
	 * @param array<string, mixed> $entry Run summary.
	 * @return array<string, mixed> Saved entry.
	 */
	public static function record( $entry ) {
		$user = wp_get_current_user();

		$clean = array(
			'id'            => uniqid( 'run_', true ),
			'timestamp'     => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'user'          => $user && $user->exists() ? $user->user_login : 'system',
			'source_label'  => isset( $entry['source_label'] ) ? sanitize_text_field( (string) $entry['source_label'] ) : '',
			'rows_scanned'  => isset( $entry['rows_scanned'] ) ? absint( $entry['rows_scanned'] ) : 0,
			'matched'       => isset( $entry['matched'] ) ? absint( $entry['matched'] ) : 0,
			'updated'       => isset( $entry['updated'] ) ? absint( $entry['updated'] ) : 0,
			'unchanged'     => isset( $entry['unchanged'] ) ? absint( $entry['unchanged'] ) : 0,
			'unmatched'     => isset( $entry['unmatched'] ) ? absint( $entry['unmatched'] ) : 0,
			'errors'        => isset( $entry['errors'] ) ? absint( $entry['errors'] ) : 0,
			'guard_status'  => isset( $entry['guard_status'] ) ? sanitize_text_field( (string) $entry['guard_status'] ) : 'passed',
			'duration_ms'   => isset( $entry['duration_ms'] ) ? absint( $entry['duration_ms'] ) : 0,
		);

		$entries = self::get_entries();
		array_unshift( $entries, $clean );
		$entries = array_slice( $entries, 0, self::MAX_ENTRIES );

		update_option( SGSYNC_OPTION_AUDIT_LOG, $entries, false );

		return $clean;
	}

	/**
	 * Clear all audit log entries.
	 */
	public static function clear() {
		update_option( SGSYNC_OPTION_AUDIT_LOG, array(), false );
	}
}
