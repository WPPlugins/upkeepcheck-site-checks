<?php
/**
 * Removes UpkeepCheck Site Checks' settings and last results.
 *
 * @package UpkeepSiteChecks
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'upkeep_sc_opts' );
delete_option( 'upkeep_sc_state' );
delete_option( 'upkeep_sc_clean_log' );
wp_clear_scheduled_hook( 'upkeep_sc_daily' );
wp_clear_scheduled_hook( 'upkeep_sc_step' );
