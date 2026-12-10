<?php
/**
 * Uninstall cleanup for GitHub Theme & Plugin Auto Deploy.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'ghad_check_github_theme' );
delete_option( 'ghad_settings' );
delete_option( 'ghad_status' );
delete_option( 'ghad_deploy_lock' );

// Deployed themes and plugins are deliberately left in place.
