<?php
/**
 * Fired when EntropyAnti Supplier Feed Sync is uninstalled.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'sgsync_settings' );
delete_option( 'sgsync_audit_log' );
