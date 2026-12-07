<?php
/**
 * Uninstall cleanup for WP Git Deployer.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'wp_git_deployer_check_github' );
wp_clear_scheduled_hook( 'ghad_check_github_theme' );
delete_option( 'wp_git_deployer_settings' );
delete_option( 'wp_git_deployer_status' );
delete_option( 'wp_git_deployer_deploy_lock' );
// Legacy keys from the former plugin name.
delete_option( 'ghad_settings' );
delete_option( 'ghad_status' );
delete_option( 'ghad_deploy_lock' );

// Deployed themes and plugins are deliberately left in place.
