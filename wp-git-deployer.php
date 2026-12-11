<?php
/**
 * Plugin Name: WP Git Deployer
 * Description: Automatically deploys a WordPress theme and plugin from public or private GitHub repository branches using scheduled checks.
 * Version: 2.0.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Site Administrator
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-git-deployer
 */

defined( 'ABSPATH' ) || exit;

final class WP_Git_Deployer {
	const VERSION       = '2.0.0';
	const SETTINGS_KEY  = 'wp_git_deployer_settings';
	const STATUS_KEY    = 'wp_git_deployer_status';
	const LOCK_KEY      = 'wp_git_deployer_deploy_lock';
	const CRON_HOOK     = 'wp_git_deployer_check_github';
	const ADMIN_PAGE    = 'wp-git-deployer';
	// Legacy identifiers from the former "GitHub Theme & Plugin Auto Deploy" name.
	// Kept so existing installs keep their settings, schedule, and tokens after the rename.
	const LEGACY_SETTINGS_KEY = 'ghad_settings';
	const LEGACY_STATUS_KEY   = 'ghad_status';
	const LEGACY_LOCK_KEY     = 'ghad_deploy_lock';
	const LEGACY_CRON_HOOK    = 'ghad_check_github_theme';
	const MAX_ZIP_BYTES = 104857600; // 100 MB.
	const MAX_TREE_BYTES = 262144000; // 250 MB uncompressed.
	const MAX_TREE_FILES = 20000;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedules' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_legacy_admin_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'cleanup_legacy_plugin' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'add_plugin_action_links' ) );
		add_action( 'admin_post_wp_git_deployer_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_wp_git_deployer_run_now', array( __CLASS__, 'run_now' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_webhook_route' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_automatic_check' ) );
	}

	public static function activate() {
		self::migrate_legacy_options();
		self::cleanup_legacy_plugin();
		add_option( self::SETTINGS_KEY, self::default_settings(), '', false );
		add_option( self::STATUS_KEY, self::default_status(), '', false );
		wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
	}

	/**
	 * Deactivate and remove any older "GitHub Theme Auto Deploy" installation
	 * so it cannot conflict with WP Git Deployer.
	 */
	public static function cleanup_legacy_plugin() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$current_plugin = plugin_basename( __FILE__ );
		$all_plugins    = function_exists( 'get_plugins' ) ? get_plugins() : array();
		$plugins_dir    = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : trailingslashit( WP_CONTENT_DIR ) . 'plugins';
		$removed        = false;

		foreach ( $all_plugins as $plugin_file => $plugin_data ) {
			if ( $plugin_file === $current_plugin ) {
				continue;
			}
			$is_legacy_file = ( false !== strpos( $plugin_file, 'github-theme-auto-deploy.php' ) );
			$is_legacy_name = isset( $plugin_data['Name'] ) && false !== stripos( $plugin_data['Name'], 'GitHub Theme' ) && false !== stripos( $plugin_data['Name'], 'Auto Deploy' );
			if ( $is_legacy_file || $is_legacy_name ) {
				if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ) {
					deactivate_plugins( $plugin_file, true );
				}
				$legacy_dir = trailingslashit( $plugins_dir ) . dirname( $plugin_file );
				if ( '.' !== dirname( $plugin_file ) && is_dir( $legacy_dir ) && realpath( $legacy_dir ) !== realpath( dirname( __FILE__ ) ) ) {
					self::remove_path( $legacy_dir );
					$removed = true;
				}
			}
		}
		if ( $removed && function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		delete_option( self::LOCK_KEY );
		delete_option( self::LEGACY_LOCK_KEY );
	}

	/**
	 * Copy settings/status saved under the old plugin name to the new option keys.
	 */
	private static function migrate_legacy_options() {
		foreach ( array( self::SETTINGS_KEY => self::LEGACY_SETTINGS_KEY, self::STATUS_KEY => self::LEGACY_STATUS_KEY ) as $new_key => $legacy_key ) {
			if ( false === get_option( $new_key, false ) && false !== get_option( $legacy_key, false ) ) {
				update_option( $new_key, get_option( $legacy_key ), false );
			}
		}
		// The deploy lock is transient; a stale legacy lock must not block the first run.
		delete_option( self::LEGACY_LOCK_KEY );
	}

	private static function default_settings() {
		return array(
			// These keys retain the v1 theme configuration so existing installs upgrade without losing settings.
			'repo_url'             => '',
			'github_token'         => '',
			'branch'               => 'main',
			'repo_subdir'          => '',
			'theme_slug'           => '',
			'auto_enabled'         => 0,
			'plugin_repo_url'      => '',
			'plugin_github_token'  => '',
			'plugin_branch'        => 'main',
			'plugin_repo_subdir'   => '',
			'plugin_slug'          => '',
			'plugin_enabled'       => 0,
			'auto_activate'        => 0,
			'plugin_auto_activate' => 0,
			'auto_clear_cache'     => 1,
			'webhook_secret'       => '',
			'extra_plugins'        => array(),
			'interval_minutes'     => 5,
			'interval_seconds'     => 300,
		);
	}

	private static function default_target_status() {
		return array(
			'last_checked'      => 0,
			'last_deploy_time'  => 0,
			'last_deployed_sha' => '',
			'last_config_hash'  => '',
			'last_error'        => '',
			'last_message'      => 'Not configured yet.',
		);
	}

	private static function default_status() {
		return array(
			'theme'  => self::default_target_status(),
			'plugin' => self::default_target_status(),
		);
	}

	private static function settings() {
		$saved = get_option( self::SETTINGS_KEY, false );
		if ( false === $saved ) {
			// Fall back to the pre-rename option key so upgrades keep their settings.
			$saved = get_option( self::LEGACY_SETTINGS_KEY, array() );
		}
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		// Older installs only stored interval_minutes; derive seconds from it.
		if ( ! isset( $saved['interval_seconds'] ) && isset( $saved['interval_minutes'] ) ) {
			$saved['interval_seconds'] = absint( $saved['interval_minutes'] ) * MINUTE_IN_SECONDS;
		}
		return wp_parse_args( $saved, self::default_settings() );
	}

	/**
	 * Allowed check intervals in seconds (5 seconds up to 60 minutes).
	 */
	private static function allowed_intervals() {
		return array( 5, 30, 60, 300, 600, 900, 1800, 3600 );
	}

	private static function interval_seconds( $settings ) {
		$seconds = isset( $settings['interval_seconds'] ) ? absint( $settings['interval_seconds'] ) : 0;
		if ( ! in_array( $seconds, self::allowed_intervals(), true ) ) {
			$minutes = isset( $settings['interval_minutes'] ) ? absint( $settings['interval_minutes'] ) : 5;
			$seconds = $minutes * MINUTE_IN_SECONDS;
		}
		if ( ! in_array( $seconds, self::allowed_intervals(), true ) ) {
			$seconds = 300;
		}
		return $seconds;
	}

	private static function schedule_key( $seconds ) {
		if ( $seconds < MINUTE_IN_SECONDS ) {
			return 'wpgd_' . $seconds . '_seconds';
		}
		return 'wpgd_' . (int) ( $seconds / MINUTE_IN_SECONDS ) . '_minutes';
	}

	private static function interval_label( $seconds ) {
		if ( $seconds < MINUTE_IN_SECONDS ) {
			return sprintf( _n( 'Every %d second', 'Every %d seconds', $seconds, 'wp-git-deployer' ), $seconds );
		}
		$minutes = (int) ( $seconds / MINUTE_IN_SECONDS );
		return sprintf( _n( 'Every %d minute', 'Every %d minutes', $minutes, 'wp-git-deployer' ), $minutes );
	}

	private static function status() {
		$saved = get_option( self::STATUS_KEY, false );
		if ( false === $saved ) {
			$saved = get_option( self::LEGACY_STATUS_KEY, array() );
		}
		$defaults = self::default_status();
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		// Migrate the flat status saved by v1.x to the theme status entry.
		if ( isset( $saved['last_checked'] ) ) {
			$legacy_status = $saved;
			$saved         = array(
				'theme'  => $legacy_status,
				'plugin' => $defaults['plugin'],
			);
		}
		$theme_status  = isset( $saved['theme'] ) && is_array( $saved['theme'] ) ? $saved['theme'] : array();
		$plugin_status = isset( $saved['plugin'] ) && is_array( $saved['plugin'] ) ? $saved['plugin'] : array();
		return array(
			'theme'  => wp_parse_args( $theme_status, $defaults['theme'] ),
			'plugin' => wp_parse_args( $plugin_status, $defaults['plugin'] ),
		);
	}

	private static function target_settings( $settings, $type ) {
		if ( 'plugin' === $type ) {
			return array(
				'repo_url'    => $settings['plugin_repo_url'],
				'github_token'=> $settings['plugin_github_token'],
				'branch'      => $settings['plugin_branch'],
				'repo_subdir' => $settings['plugin_repo_subdir'],
				'slug'           => $settings['plugin_slug'],
				'enabled'       => $settings['plugin_enabled'],
				'auto_activate' => ! empty( $settings['plugin_auto_activate'] ),
				'token_constant'       => 'WP_GIT_DEPLOYER_PLUGIN_GITHUB_TOKEN',
				'legacy_token_constant' => 'GHAD_PLUGIN_GITHUB_TOKEN',
			);
		}
		return array(
			'repo_url'    => $settings['repo_url'],
			'github_token'=> $settings['github_token'],
			'branch'      => $settings['branch'],
			'repo_subdir' => $settings['repo_subdir'],
			'slug'           => $settings['theme_slug'],
			'enabled'       => $settings['auto_enabled'],
			'auto_activate' => ! empty( $settings['auto_activate'] ),
			'token_constant'       => 'WP_GIT_DEPLOYER_GITHUB_TOKEN',
			'legacy_token_constant' => 'GHAD_GITHUB_TOKEN',
		);
	}

	private static function target_is_configured( $target ) {
		return ! empty( $target['repo_url'] ) && ! empty( $target['branch'] ) && ! empty( $target['slug'] );
	}

	private static function any_target_enabled( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::settings();
		}
		foreach ( array( 'theme', 'plugin' ) as $type ) {
			$target = self::target_settings( $settings, $type );
			if ( ! empty( $target['enabled'] ) && self::target_is_configured( $target ) ) {
				return true;
			}
		}
		if ( ! empty( $settings['extra_plugins'] ) && is_array( $settings['extra_plugins'] ) ) {
			foreach ( $settings['extra_plugins'] as $extra ) {
				if ( ! empty( $extra['enabled'] ) && self::target_is_configured( $extra ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function store_target_status( $type, $target_status, $extra_id = '' ) {
		$status = self::status();
		if ( '' !== $extra_id ) {
			if ( ! isset( $status['extra_plugins'] ) || ! is_array( $status['extra_plugins'] ) ) {
				$status['extra_plugins'] = array();
			}
			$status['extra_plugins'][ $extra_id ] = $target_status;
		} else {
			$status[ $type ] = $target_status;
		}
		update_option( self::STATUS_KEY, $status, false );
	}

	public static function add_cron_schedules( $schedules ) {
		foreach ( self::allowed_intervals() as $seconds ) {
			$key                = self::schedule_key( $seconds );
			$schedules[ $key ] = array(
				'interval' => $seconds,
				'display'  => $seconds < MINUTE_IN_SECONDS ? sprintf( 'Every %d seconds', $seconds ) : sprintf( 'Every %d minutes', (int) ( $seconds / MINUTE_IN_SECONDS ) ),
			);
		}
		return $schedules;
	}

	public static function redirect_legacy_admin_page() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_GET['page'] ) && in_array( $_GET['page'], array( 'ghad-github-theme-auto-deploy', 'github-theme-auto-deploy' ), true ) ) {
			wp_safe_redirect( add_query_arg( 'page', self::ADMIN_PAGE, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	public static function add_admin_page() {
		add_menu_page(
			__( 'WP Git Deployer', 'wp-git-deployer' ),
			__( 'WP Git Deployer', 'wp-git-deployer' ),
			'manage_options',
			self::ADMIN_PAGE,
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-update',
			80
		);
		foreach ( array( 'ghad-github-theme-auto-deploy', 'github-theme-auto-deploy' ) as $legacy_slug ) {
			add_submenu_page(
				null,
				__( 'WP Git Deployer', 'wp-git-deployer' ),
				__( 'WP Git Deployer', 'wp-git-deployer' ),
				'manage_options',
				$legacy_slug,
				array( __CLASS__, 'render_admin_page' )
			);
		}
	}

	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'toplevel_page_' . self::ADMIN_PAGE, 'tools_page_' . self::ADMIN_PAGE ), true ) ) {
			return;
		}
		wp_enqueue_style( 'wpgd-admin', plugins_url( 'assets/admin.css', __FILE__ ), array(), self::VERSION );
		wp_enqueue_script( 'wpgd-admin', plugins_url( 'assets/admin.js', __FILE__ ), array(), self::VERSION, true );
	}

	public static function add_plugin_action_links( $links ) {
		$url = add_query_arg( 'page', self::ADMIN_PAGE, admin_url( 'admin.php' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Configure', 'wp-git-deployer' ) . '</a>' );
		return $links;
	}

	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings      = self::settings();
		$status        = self::status();
		$theme_target  = self::target_settings( $settings, 'theme' );
		$plugin_target = self::target_settings( $settings, 'plugin' );
		$theme_active  = ! empty( $theme_target['enabled'] ) && self::target_is_configured( $theme_target );
		$plugin_active = ! empty( $plugin_target['enabled'] ) && self::target_is_configured( $plugin_target );
		$any_active    = $theme_active || $plugin_active;
		$notice        = isset( $_GET['wp_git_deployer_notice'] ) ? sanitize_key( wp_unslash( $_GET['wp_git_deployer_notice'] ) ) : '';
		$notices       = array(
			'saved'             => array( 'success', __( 'Settings saved. Enabled targets will deploy automatically when their branches change.', 'wp-git-deployer' ) ),
			'paused'            => array( 'success', __( 'Settings saved. Both deployment targets are paused.', 'wp-git-deployer' ) ),
			'invalid_theme'     => array( 'error', __( 'Check the theme repository URL, branch, and destination folder.', 'wp-git-deployer' ) ),
			'invalid_plugin'    => array( 'error', __( 'Check the plugin repository URL, branch, and destination folder.', 'wp-git-deployer' ) ),
			'bad_theme_subdir'  => array( 'error', __( 'The theme source folder must be a safe relative path.', 'wp-git-deployer' ) ),
			'bad_plugin_subdir' => array( 'error', __( 'The plugin source folder must be a safe relative path.', 'wp-git-deployer' ) ),
			'bad_token'         => array( 'error', __( 'The token format is invalid. Use a GitHub personal access token with letters, numbers, and underscores.', 'wp-git-deployer' ) ),
			'bad_interval'      => array( 'error', __( 'Choose one of the available check intervals.', 'wp-git-deployer' ) ),
			'ran_now'           => array( 'success', __( 'Manual check completed. See the target status cards below for details.', 'wp-git-deployer' ) ),
			'controller_target' => array( 'error', __( 'The auto-deployer cannot replace its own plugin folder. Choose a different plugin destination folder.', 'wp-git-deployer' ) ),
		);
		$badge_class   = $any_active ? 'is-on' : 'is-off';
		if ( $theme_active && $plugin_active ) {
			$badge_text = __( 'Theme and plugin auto-deploy are on', 'wp-git-deployer' );
		} elseif ( $theme_active ) {
			$badge_text = __( 'Theme auto-deploy is on', 'wp-git-deployer' );
		} elseif ( $plugin_active ) {
			$badge_text = __( 'Plugin auto-deploy is on', 'wp-git-deployer' );
		} elseif ( ! empty( $theme_target['repo_url'] ) || ! empty( $plugin_target['repo_url'] ) ) {
			$badge_text = __( 'Deployment is paused', 'wp-git-deployer' );
		} else {
			$badge_text = __( 'Set up a theme, plugin, or both', 'wp-git-deployer' );
		}
		$next_check = wp_next_scheduled( self::CRON_HOOK );
		?>
		<div class="wrap wpgd-wrap">
			<div class="wpgd-header">
				<div>
					<div class="wpgd-kicker"><?php esc_html_e( 'One dashboard. Two deployment targets.', 'wp-git-deployer' ); ?></div>
					<h1><?php esc_html_e( 'WP Git Deployer', 'wp-git-deployer' ); ?></h1>
					<p class="wpgd-intro"><?php esc_html_e( 'Connect a theme repository, a plugin repository, or both. WordPress checks each selected branch and deploys new commits automatically.', 'wp-git-deployer' ); ?></p>
				</div>
				<div class="wpgd-live-badge <?php echo esc_attr( $badge_class ); ?>"><span class="wpgd-status-dot" aria-hidden="true"></span><?php echo esc_html( $badge_text ); ?></div>
			</div>

			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible wpgd-notice"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
				<div class="wpgd-wpcron-warning"><strong><?php esc_html_e( 'One hosting setting to check:', 'wp-git-deployer' ); ?></strong> <?php esc_html_e( 'WordPress-Cron is disabled. Ask your host to schedule wp-cron.php at least as often as the interval you choose below.', 'wp-git-deployer' ); ?></div>
			<?php endif; ?>

			<div class="wpgd-stats" aria-label="<?php esc_attr_e( 'Deployment overview', 'wp-git-deployer' ); ?>">
				<div class="wpgd-stat">
					<span class="wpgd-stat-label"><?php esc_html_e( 'Theme target', 'wp-git-deployer' ); ?></span>
					<strong><?php echo esc_html( ! empty( $theme_target['repo_url'] ) ? ( $theme_active ? __( 'Automatic deployment on', 'wp-git-deployer' ) : __( 'Configured, but paused', 'wp-git-deployer' ) ) : __( 'Not configured', 'wp-git-deployer' ) ); ?></strong>
					<small><?php echo esc_html( self::format_time( $status['theme']['last_deploy_time'] ) ); ?></small>
				</div>
				<div class="wpgd-stat">
					<span class="wpgd-stat-label"><?php esc_html_e( 'Plugin target', 'wp-git-deployer' ); ?></span>
					<strong><?php echo esc_html( ! empty( $plugin_target['repo_url'] ) ? ( $plugin_active ? __( 'Automatic deployment on', 'wp-git-deployer' ) : __( 'Configured, but paused', 'wp-git-deployer' ) ) : __( 'Not configured', 'wp-git-deployer' ) ); ?></strong>
					<small><?php echo esc_html( self::format_time( $status['plugin']['last_deploy_time'] ) ); ?></small>
				</div>
				<div class="wpgd-stat">
					<span class="wpgd-stat-label"><?php esc_html_e( 'Last check', 'wp-git-deployer' ); ?></span>
					<strong><?php echo esc_html( self::format_time( max( (int) $status['theme']['last_checked'], (int) $status['plugin']['last_checked'] ) ) ); ?></strong>
					<small><?php esc_html_e( 'WordPress-Cron checks enabled targets', 'wp-git-deployer' ); ?></small>
				</div>
				<div class="wpgd-stat">
					<span class="wpgd-stat-label"><?php esc_html_e( 'Next check', 'wp-git-deployer' ); ?></span>
					<strong><?php echo esc_html( self::format_time( $next_check ? $next_check : 0 ) ); ?></strong>
					<small><?php echo esc_html( self::interval_label( self::interval_seconds( $settings ) ) ); ?></small>
				</div>
			</div>

			<div class="wpgd-main-grid">
				<main>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpgd-form">
						<input type="hidden" name="action" value="wp_git_deployer_save_settings" />
						<?php wp_nonce_field( 'wp_git_deployer_save_settings' ); ?>
						<?php self::render_target_card( 'theme', $settings, $status['theme'] ); ?>
						<?php self::render_target_card( 'plugin', $settings, $status['plugin'] ); ?>
						<div id="wpgd-extra-plugins">
							<?php
							if ( ! empty( $settings['extra_plugins'] ) && is_array( $settings['extra_plugins'] ) ) :
								foreach ( $settings['extra_plugins'] as $extra_id => $extra_plugin ) :
									$extra_status = isset( $status['extra_plugins'][ $extra_id ] ) && is_array( $status['extra_plugins'][ $extra_id ] ) ? $status['extra_plugins'][ $extra_id ] : self::default_target_status();
									self::render_extra_plugin_card( $extra_id, $extra_plugin, $extra_status );
								endforeach;
							endif;
							?>
						</div>
						<div class="wpgd-add-plugin-wrap">
							<button type="button" class="button button-secondary wpgd-add-plugin-btn" id="wpgd-add-plugin-btn"><?php esc_html_e( '+ Add another plugin', 'wp-git-deployer' ); ?></button>
						</div>

						<section class="wpgd-card">
							<div class="wpgd-section-heading">
								<span class="wpgd-step-number">3</span>
								<div><h2><?php esc_html_e( 'Set the shared check schedule', 'wp-git-deployer' ); ?></h2><p><?php esc_html_e( 'This interval applies to both targets. You can enable either one or both.', 'wp-git-deployer' ); ?></p></div>
							</div>
							<div class="wpgd-field">
								<label class="wpgd-label" for="wpgd_interval_seconds"><?php esc_html_e( 'Check GitHub', 'wp-git-deployer' ); ?></label>
								<div class="wpgd-schedule-line">
									<select class="wpgd-control" name="wpgd_interval_seconds" id="wpgd_interval_seconds">
										<?php foreach ( self::allowed_intervals() as $seconds ) : ?>
											<option value="<?php echo esc_attr( $seconds ); ?>" <?php selected( self::interval_seconds( $settings ), $seconds ); ?>><?php echo esc_html( self::interval_label( $seconds ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<span><?php esc_html_e( 'and deploy each target if its branch has changed.', 'wp-git-deployer' ); ?></span>
								</div>
								<p class="wpgd-cron-note"><?php esc_html_e( 'WordPress-Cron runs when your site receives visits, so a quiet site may check late. For a true every-5-seconds check, ask your host to call wp-cron.php every 5 seconds. Frequent checks use more GitHub API quota.', 'wp-git-deployer' ); ?></p>
							</div>
							<div class="wpgd-field">
								<label class="wpgd-checkbox">
									<input type="checkbox" name="wpgd_auto_clear_cache" value="1" <?php checked( ! empty( $settings['auto_clear_cache'] ) ); ?>>
									<span><?php esc_html_e( 'Automatically clear WordPress &amp; plugin caches after each deployment', 'wp-git-deployer' ); ?></span>
								</label>
							</div>
						</section>

						<section class="wpgd-card wpgd-webhook-card">
							<div class="wpgd-section-heading">
								<span class="wpgd-step-number">⚡</span>
								<div>
									<h2><?php esc_html_e( 'GitHub Webhook (Instant Deploy)', 'wp-git-deployer' ); ?></h2>
									<p><?php esc_html_e( 'Optional: Add this webhook in your GitHub repo (Settings → Webhooks → Add webhook) to deploy immediately on every push.', 'wp-git-deployer' ); ?></p>
								</div>
							</div>
							<div class="wpgd-field-grid">
								<div class="wpgd-field">
									<label class="wpgd-label"><?php esc_html_e( 'Payload URL', 'wp-git-deployer' ); ?></label>
									<input type="text" class="wpgd-control wpgd-mono" readonly value="<?php echo esc_attr( rest_url( 'wp-git-deployer/v1/webhook' ) ); ?>" onclick="this.select();">
								</div>
								<div class="wpgd-field">
									<label class="wpgd-label"><?php esc_html_e( 'Secret (application/json)', 'wp-git-deployer' ); ?></label>
									<input type="text" class="wpgd-control wpgd-mono" readonly value="<?php echo esc_attr( self::webhook_secret() ); ?>" onclick="this.select();">
								</div>
							</div>
						</section>

						<div class="wpgd-actions">
							<button type="submit" class="button button-primary button-hero wpgd-save"><?php esc_html_e( 'Save settings', 'wp-git-deployer' ); ?></button>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_git_deployer_run_now' ), 'wp_git_deployer_run_now' ) ); ?>" class="button button-secondary button-hero wpgd-run-now"><?php esc_html_e( 'Check &amp; Deploy Now', 'wp-git-deployer' ); ?></a>
							<span class="wpgd-save-note"><?php esc_html_e( 'Set up a theme, a plugin, or both. Once saved, new commits deploy without another click.', 'wp-git-deployer' ); ?></span>
						</div>
					</form>
				</main>

				<aside class="wpgd-sidebar">
					<div class="wpgd-card wpgd-side-card">
						<h2><?php esc_html_e( 'How it works', 'wp-git-deployer' ); ?></h2>
						<ol class="wpgd-how-list">
							<li><strong><?php esc_html_e( 'Set up either target.', 'wp-git-deployer' ); ?></strong> <?php esc_html_e( 'Use separate repository settings for the theme and plugin.', 'wp-git-deployer' ); ?></li>
							<li><strong><?php esc_html_e( 'Save once.', 'wp-git-deployer' ); ?></strong> <?php esc_html_e( 'The enabled targets are checked on the shared schedule.', 'wp-git-deployer' ); ?></li>
							<li><strong><?php esc_html_e( 'Commits deploy automatically.', 'wp-git-deployer' ); ?></strong> <?php esc_html_e( 'Each target is validated and updated independently.', 'wp-git-deployer' ); ?></li>
						</ol>
					</div>
					<div class="wpgd-card wpgd-side-card wpgd-warning-card">
						<h2><?php esc_html_e( 'Before you start', 'wp-git-deployer' ); ?></h2>
						<ul>
							<li><?php esc_html_e( 'The selected destination folder is mirrored from GitHub. Local-only files and edits are removed.', 'wp-git-deployer' ); ?></li>
							<li><?php esc_html_e( 'PHP must be able to write to both wp-content/themes and wp-content/plugins for the targets you enable.', 'wp-git-deployer' ); ?></li>
							<li><?php esc_html_e( 'Themes and plugins can execute PHP. Only deploy repositories and branches you trust.', 'wp-git-deployer' ); ?></li>
							<li><?php esc_html_e( 'The auto-deployer will not replace its own plugin folder.', 'wp-git-deployer' ); ?></li>
						</ul>
					</div>
				</aside>
			</div>
		</div>
		<?php
	}

	private static function render_extra_plugin_card( $extra_id, $extra_plugin, $target_status ) {
		$prefix       = 'wpgd_extra_plugins[' . esc_attr( $extra_id ) . ']';
		$enabled      = ! empty( $extra_plugin['enabled'] );
		$auto_act     = ! empty( $extra_plugin['auto_activate'] );
		$repo_url     = isset( $extra_plugin['repo_url'] ) ? $extra_plugin['repo_url'] : '';
		$branch       = isset( $extra_plugin['branch'] ) ? $extra_plugin['branch'] : 'main';
		$slug         = isset( $extra_plugin['slug'] ) ? $extra_plugin['slug'] : '';
		$repo_subdir  = isset( $extra_plugin['repo_subdir'] ) ? $extra_plugin['repo_subdir'] : '';
		$has_token    = ! empty( $extra_plugin['github_token'] );
		?>
		<section class="wpgd-card wpgd-extra-plugin-card" data-extra-id="<?php echo esc_attr( $extra_id ); ?>">
			<div class="wpgd-section-heading">
				<span class="wpgd-step-number">+</span>
				<div class="wpgd-target-heading-copy">
					<h2><?php esc_html_e( 'Additional plugin', 'wp-git-deployer' ); ?></h2>
					<p><?php esc_html_e( 'Deploy another WordPress plugin from its own GitHub repository.', 'wp-git-deployer' ); ?></p>
				</div>
				<button type="button" class="button-link-delete wpgd-remove-plugin-btn"><?php esc_html_e( 'Remove', 'wp-git-deployer' ); ?></button>
			</div>
			<label class="wpgd-auto-row">
				<input type="checkbox" name="<?php echo $prefix; ?>[enabled]" value="1" <?php checked( $enabled ); ?>>
				<span>
					<strong><?php esc_html_e( 'Enable automatic deployment for this plugin', 'wp-git-deployer' ); ?></strong>
					<span><?php esc_html_e( 'When enabled, new commits on this repository branch deploy automatically.', 'wp-git-deployer' ); ?></span>
				</span>
			</label>
			<div class="wpgd-field-grid">
				<div class="wpgd-field">
					<label class="wpgd-label"><?php esc_html_e( 'GitHub repository URL', 'wp-git-deployer' ); ?> <span class="wpgd-required"><?php esc_html_e( 'Required', 'wp-git-deployer' ); ?></span></label>
					<input type="url" class="wpgd-control" name="<?php echo $prefix; ?>[repo_url]" value="<?php echo esc_attr( $repo_url ); ?>" placeholder="https://github.com/owner/plugin-repo">
				</div>
				<div class="wpgd-field">
					<label class="wpgd-label"><?php esc_html_e( 'Branch', 'wp-git-deployer' ); ?> <span class="wpgd-required"><?php esc_html_e( 'Required', 'wp-git-deployer' ); ?></span></label>
					<input type="text" class="wpgd-control" name="<?php echo $prefix; ?>[branch]" value="<?php echo esc_attr( $branch ); ?>" placeholder="main">
				</div>
				<div class="wpgd-field">
					<label class="wpgd-label"><?php esc_html_e( 'Plugin folder name', 'wp-git-deployer' ); ?> <span class="wpgd-optional"><?php esc_html_e( 'Optional', 'wp-git-deployer' ); ?></span></label>
					<input type="text" class="wpgd-control" name="<?php echo $prefix; ?>[slug]" value="<?php echo esc_attr( $slug ); ?>" placeholder="my-plugin">
				</div>
				<div class="wpgd-field">
					<label class="wpgd-label"><?php esc_html_e( 'Subfolder inside repository', 'wp-git-deployer' ); ?> <span class="wpgd-optional"><?php esc_html_e( 'Optional', 'wp-git-deployer' ); ?></span></label>
					<input type="text" class="wpgd-control" name="<?php echo $prefix; ?>[repo_subdir]" value="<?php echo esc_attr( $repo_subdir ); ?>" placeholder="src/plugin">
				</div>
			</div>
			<div class="wpgd-field wpgd-field-full">
				<label class="wpgd-label"><?php esc_html_e( 'GitHub token (for private repos)', 'wp-git-deployer' ); ?> <span class="wpgd-optional"><?php esc_html_e( 'Optional', 'wp-git-deployer' ); ?></span></label>
				<input type="password" class="wpgd-control" name="<?php echo $prefix; ?>[github_token]" value="" placeholder="<?php echo $has_token ? esc_attr__( 'Token saved — leave blank to keep', 'wp-git-deployer' ) : esc_attr__( 'ghp_... or github_pat_...', 'wp-git-deployer' ); ?>" autocomplete="new-password">
			</div>
			<label class="wpgd-checkbox" style="margin-top:10px;">
				<input type="checkbox" name="<?php echo $prefix; ?>[auto_activate]" value="1" <?php checked( $auto_act ); ?>>
				<span><?php esc_html_e( 'Automatically activate after deployment', 'wp-git-deployer' ); ?></span>
			</label>
			<?php if ( ! empty( $target_status['last_message'] ) || ! empty( $target_status['last_error'] ) ) : ?>
				<div class="wpgd-target-result">
					<?php if ( ! empty( $target_status['last_message'] ) ) : ?>
						<strong><?php esc_html_e( 'Latest:', 'wp-git-deployer' ); ?></strong> <?php echo esc_html( $target_status['last_message'] ); ?>
					<?php endif; ?>
					<?php if ( ! empty( $target_status['last_error'] ) ) : ?>
						<p class="wpgd-activity-error"><?php echo esc_html( $target_status['last_error'] ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_target_card( $type, $settings, $target_status ) {
		$is_plugin        = 'plugin' === $type;
		$target           = self::target_settings( $settings, $type );
		$label            = $is_plugin ? __( 'Plugin', 'wp-git-deployer' ) : __( 'Theme', 'wp-git-deployer' );
		$target_lower     = $is_plugin ? __( 'plugin', 'wp-git-deployer' ) : __( 'theme', 'wp-git-deployer' );
		$post_prefix      = $is_plugin ? 'wpgd_plugin_' : 'wpgd_';
		$enabled_name     = $is_plugin ? 'wpgd_plugin_enabled' : 'wpgd_auto_enabled';
		$enabled_id       = $is_plugin ? 'wpgd_plugin_enabled' : 'wpgd_theme_enabled';
		$activate_name    = $is_plugin ? 'wpgd_plugin_auto_activate' : 'wpgd_auto_activate';
		$activate_id      = $is_plugin ? 'wpgd_plugin_auto_activate' : 'wpgd_theme_auto_activate';
		$url_name         = $post_prefix . 'repo_url';
		$branch_name      = $post_prefix . 'branch';
		$subdir_name      = $post_prefix . 'repo_subdir';
		$slug_name        = $is_plugin ? 'wpgd_plugin_slug' : 'wpgd_theme_slug';
		$token_name       = $post_prefix . 'github_token';
		$clear_token_name = $post_prefix . 'clear_token';
		$active           = ! empty( $target['enabled'] ) && self::target_is_configured( $target );
		$configured       = ! empty( $target['repo_url'] );
		$target_state     = $active ? __( 'Auto-deploy on', 'wp-git-deployer' ) : ( $configured ? __( 'Paused', 'wp-git-deployer' ) : __( 'Not configured', 'wp-git-deployer' ) );
		$auth_label       = self::token_source_label( $target );
		$auth_configured  = '' !== self::github_token( $target );
		?>
		<section class="wpgd-card wpgd-target-card wpgd-target-<?php echo esc_attr( $type ); ?>">
			<div class="wpgd-section-heading">
				<span class="wpgd-step-number"><?php echo $is_plugin ? '2' : '1'; ?></span>
				<div class="wpgd-target-heading-copy"><h2><?php echo esc_html( sprintf( __( 'Deploy a WordPress %s', 'wp-git-deployer' ), $target_lower ) ); ?></h2><p><?php echo $is_plugin ? esc_html__( 'Use a plugin repo and destination folder under wp-content/plugins.', 'wp-git-deployer' ) : esc_html__( 'Use a theme repo and destination folder under wp-content/themes.', 'wp-git-deployer' ); ?></p></div>
				<span class="wpgd-target-pill <?php echo $active ? 'is-on' : 'is-off'; ?>"><?php echo esc_html( $target_state ); ?></span>
			</div>

			<label class="wpgd-auto-row">
				<input type="checkbox" id="<?php echo esc_attr( $enabled_id ); ?>" name="<?php echo esc_attr( $enabled_name ); ?>" value="1" <?php checked( ! empty( $target['enabled'] ) ); ?> />
				<span><strong><?php echo esc_html( sprintf( __( 'Automatically deploy this %s', 'wp-git-deployer' ), $target_lower ) ); ?></strong><span><?php esc_html_e( 'Turn this off to pause this target without deleting its settings.', 'wp-git-deployer' ); ?></span></span>
			</label>

			<label class="wpgd-auto-row">
				<input type="checkbox" id="<?php echo esc_attr( $activate_id ); ?>" name="<?php echo esc_attr( $activate_name ); ?>" value="1" <?php checked( ! empty( $target['auto_activate'] ) ); ?> />
				<span><strong><?php echo esc_html( sprintf( __( 'Automatically activate this %s after deployment', 'wp-git-deployer' ), $target_lower ) ); ?></strong><span><?php echo $is_plugin ? esc_html__( 'Activates the plugin right after its files are installed. Only enable for repositories you trust.', 'wp-git-deployer' ) : esc_html__( 'Switches the site to this theme right after its files are installed. Only enable for repositories you trust.', 'wp-git-deployer' ); ?></span></span>
			</label>

			<div class="wpgd-field-grid">
				<div class="wpgd-field">
					<label class="wpgd-label" for="<?php echo esc_attr( $url_name ); ?>"><?php esc_html_e( 'GitHub repository URL', 'wp-git-deployer' ); ?><span class="wpgd-required"><?php esc_html_e( 'Required when enabled', 'wp-git-deployer' ); ?></span></label>
					<input class="wpgd-control" name="<?php echo esc_attr( $url_name ); ?>" id="<?php echo esc_attr( $url_name ); ?>" type="url" data-wpgd-required="<?php echo esc_attr( $type ); ?>" placeholder="https://github.com/owner/repository" value="<?php echo esc_attr( $target['repo_url'] ); ?>" />
					<p class="wpgd-help"><?php esc_html_e( 'Paste the repository page URL. Public repos need no token.', 'wp-git-deployer' ); ?></p>
				</div>
				<div class="wpgd-field">
					<label class="wpgd-label" for="<?php echo esc_attr( $branch_name ); ?>"><?php esc_html_e( 'Branch', 'wp-git-deployer' ); ?><span class="wpgd-required"><?php esc_html_e( 'Required when enabled', 'wp-git-deployer' ); ?></span></label>
					<input class="wpgd-control" name="<?php echo esc_attr( $branch_name ); ?>" id="<?php echo esc_attr( $branch_name ); ?>" type="text" data-wpgd-required="<?php echo esc_attr( $type ); ?>" placeholder="main" value="<?php echo esc_attr( $target['branch'] ); ?>" />
					<p class="wpgd-help"><?php esc_html_e( 'Use the exact branch name from GitHub.', 'wp-git-deployer' ); ?></p>
				</div>
			</div>

			<div class="wpgd-field">
				<label class="wpgd-label" for="<?php echo esc_attr( $token_name ); ?>"><?php esc_html_e( 'GitHub access token', 'wp-git-deployer' ); ?><span class="wpgd-optional"><?php esc_html_e( 'Only needed for a private repo', 'wp-git-deployer' ); ?></span></label>
				<div class="wpgd-token-control">
					<input class="wpgd-control" name="<?php echo esc_attr( $token_name ); ?>" id="<?php echo esc_attr( $token_name ); ?>" type="password" value="" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Paste a fine-grained personal access token', 'wp-git-deployer' ); ?>" />
					<button class="button wpgd-token-toggle" type="button" data-wpgd-toggle-token="<?php echo esc_attr( $token_name ); ?>" aria-controls="<?php echo esc_attr( $token_name ); ?>" aria-pressed="false"><?php esc_html_e( 'Show', 'wp-git-deployer' ); ?></button>
				</div>
				<p class="wpgd-help"><?php esc_html_e( 'Use a fine-grained token limited to this repo with Contents: Read-only permission. Leave blank to keep the saved token.', 'wp-git-deployer' ); ?></p>
				<span class="wpgd-auth-state <?php echo $auth_configured ? 'has-token' : ''; ?>"><?php echo esc_html( $auth_label ); ?></span>
				<?php if ( ! empty( $target['github_token'] ) ) : ?>
					<label class="wpgd-clear-token"><input type="checkbox" name="<?php echo esc_attr( $clear_token_name ); ?>" value="1" /> <?php esc_html_e( 'Remove this saved token', 'wp-git-deployer' ); ?></label>
				<?php endif; ?>
				<div class="wpgd-private-help">
					<strong><?php esc_html_e( 'Token storage', 'wp-git-deployer' ); ?></strong>
					<p><?php esc_html_e( 'A token entered here is saved in the WordPress database and never shown again. For stronger protection, define the matching constant in wp-config.php; it takes priority over a saved token.', 'wp-git-deployer' ); ?></p>
					<details><summary><?php esc_html_e( 'Show secure wp-config.php example', 'wp-git-deployer' ); ?></summary>
						<p><?php esc_html_e( 'Use the theme constant for the theme repo and the plugin constant for the plugin repo. Do not commit either token to GitHub.', 'wp-git-deployer' ); ?></p>
						<code><?php echo $is_plugin ? "define( 'WP_GIT_DEPLOYER_PLUGIN_GITHUB_TOKEN', 'your_token_here' );" : "define( 'WP_GIT_DEPLOYER_GITHUB_TOKEN', 'your_token_here' );"; ?></code>
					</details>
				</div>
			</div>

			<div class="wpgd-field-grid">
				<div class="wpgd-field">
					<label class="wpgd-label" for="<?php echo esc_attr( $subdir_name ); ?>"><?php esc_html_e( 'Source folder inside the repo', 'wp-git-deployer' ); ?><span class="wpgd-optional"><?php esc_html_e( 'Optional', 'wp-git-deployer' ); ?></span></label>
					<input class="wpgd-control" name="<?php echo esc_attr( $subdir_name ); ?>" id="<?php echo esc_attr( $subdir_name ); ?>" type="text" value="<?php echo esc_attr( $target['repo_subdir'] ); ?>" placeholder="Leave blank if at repo root" />
					<p class="wpgd-help"><?php esc_html_e( 'For a monorepo, enter a relative folder path.', 'wp-git-deployer' ); ?></p>
				</div>
				<div class="wpgd-field">
					<label class="wpgd-label" for="<?php echo esc_attr( $slug_name ); ?>"><?php esc_html_e( 'Destination folder name', 'wp-git-deployer' ); ?><span class="wpgd-optional"><?php esc_html_e( 'Optional', 'wp-git-deployer' ); ?></span></label>
					<input class="wpgd-control" name="<?php echo esc_attr( $slug_name ); ?>" id="<?php echo esc_attr( $slug_name ); ?>" type="text" value="<?php echo esc_attr( $target['slug'] ); ?>" placeholder="Defaults to repository name" />
					<p class="wpgd-help"><?php echo $is_plugin ? esc_html__( 'This folder under wp-content/plugins will be replaced. The auto-deployer cannot replace its own folder.', 'wp-git-deployer' ) : esc_html__( 'This folder under wp-content/themes will be replaced. Use the existing theme folder name to update it.', 'wp-git-deployer' ); ?></p>
				</div>
			</div>
			<p class="wpgd-help"><?php echo $is_plugin ? esc_html__( 'The selected folder must contain a top-level PHP file with a WordPress Plugin Name header.', 'wp-git-deployer' ) : esc_html__( 'The selected folder must contain style.css and index.php or templates/index.html.', 'wp-git-deployer' ); ?></p>

			<div class="wpgd-target-result">
				<strong><?php echo esc_html( sprintf( __( 'Latest %s activity', 'wp-git-deployer' ), $target_lower ) ); ?>:</strong> <?php echo esc_html( $target_status['last_message'] ); ?>
				<?php if ( ! empty( $target_status['last_error'] ) ) : ?><p class="wpgd-activity-error"><strong><?php esc_html_e( 'Needs attention:', 'wp-git-deployer' ); ?></strong> <?php echo esc_html( $target_status['last_error'] ); ?></p><?php endif; ?>
			</div>
		</section>
		<?php
	}

	private static function github_token( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::target_settings( self::settings(), 'theme' );
		}
		foreach ( array( 'token_constant', 'legacy_token_constant' ) as $key ) {
			if ( empty( $settings[ $key ] ) ) {
				continue;
			}
			$constant_name = $settings[ $key ];
			if ( defined( $constant_name ) ) {
				$constant_token = constant( $constant_name );
				if ( is_string( $constant_token ) && '' !== trim( $constant_token ) ) {
					return trim( $constant_token );
				}
			}
		}
		return isset( $settings['github_token'] ) && is_string( $settings['github_token'] ) ? trim( $settings['github_token'] ) : '';
	}

	private static function token_source_label( $settings ) {
		foreach ( array( 'token_constant', 'legacy_token_constant' ) as $key ) {
			if ( empty( $settings[ $key ] ) ) {
				continue;
			}
			$constant_name = $settings[ $key ];
			if ( defined( $constant_name ) ) {
				$constant_token = constant( $constant_name );
				if ( is_string( $constant_token ) && '' !== trim( $constant_token ) ) {
					return __( 'Using wp-config.php constant', 'wp-git-deployer' );
				}
			}
		}
		if ( ! empty( $settings['github_token'] ) ) {
			return __( 'Using saved plugin token', 'wp-git-deployer' );
		}
		return __( 'No token — public repositories only', 'wp-git-deployer' );
	}

	private static function format_time( $timestamp ) {
		$timestamp = (int) $timestamp;
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'wp-git-deployer' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	private static function webhook_secret() {
		$settings = self::settings();
		if ( ! empty( $settings['webhook_secret'] ) && is_string( $settings['webhook_secret'] ) ) {
			return $settings['webhook_secret'];
		}
		$secret = wp_generate_password( 32, false, false );
		$settings['webhook_secret'] = $secret;
		update_option( self::SETTINGS_KEY, $settings, false );
		return $secret;
	}

	public static function register_webhook_route() {
		register_rest_route(
			'wp-git-deployer/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle_webhook( WP_REST_Request $request ) {
		$secret    = self::webhook_secret();
		$signature = $request->get_header( 'x-hub-signature-256' );
		if ( ! is_string( $signature ) || 0 !== strpos( $signature, 'sha256=' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Missing signature.' ), 403 );
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', (string) $request->get_body(), $secret );
		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Invalid signature.' ), 403 );
		}
		$event = $request->get_header( 'x-github-event' );
		if ( 'ping' === $event ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => 'Webhook ping received.' ), 200 );
		}
		self::run_automatic_check();
		return new WP_REST_Response( array( 'ok' => true, 'message' => 'Deployment check triggered.' ), 200 );
	}

	public static function run_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to run deployments.', 'wp-git-deployer' ) );
		}
		check_admin_referer( 'wp_git_deployer_run_now' );
		self::run_automatic_check();
		self::redirect_with_notice( 'ran_now' );
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wp-git-deployer' ) );
		}
		check_admin_referer( 'wp_git_deployer_save_settings' );

		$old_settings = self::settings();
		$theme_input  = self::read_target_submission( 'theme', $old_settings );
		if ( is_wp_error( $theme_input ) ) {
			self::redirect_with_notice( $theme_input->get_error_code() );
		}
		$plugin_input = self::read_target_submission( 'plugin', $old_settings );
		if ( is_wp_error( $plugin_input ) ) {
			self::redirect_with_notice( $plugin_input->get_error_code() );
		}
		$interval = absint( self::posted_text( 'wpgd_interval_seconds' ) );
		if ( ! $interval ) {
			// Fall back to the legacy minutes field from older forms.
			$legacy_minutes = absint( self::posted_text( 'wpgd_interval_minutes' ) );
			if ( $legacy_minutes ) {
				$interval = $legacy_minutes * MINUTE_IN_SECONDS;
			}
		}
		if ( ! in_array( $interval, self::allowed_intervals(), true ) ) {
			self::redirect_with_notice( 'bad_interval' );
		}

		$new_settings = $old_settings;
		$new_settings['repo_url']            = $theme_input['repo_url'];
		$new_settings['github_token']        = $theme_input['github_token'];
		$new_settings['branch']              = $theme_input['branch'];
		$new_settings['repo_subdir']         = $theme_input['repo_subdir'];
		$new_settings['theme_slug']          = $theme_input['slug'];
		$new_settings['auto_enabled']        = $theme_input['enabled'] ? 1 : 0;
		$new_settings['auto_activate']       = ! empty( $theme_input['auto_activate'] ) ? 1 : 0;
		$new_settings['auto_clear_cache']    = ! empty( $_POST['wpgd_auto_clear_cache'] ) ? 1 : 0;
		$new_settings['plugin_repo_url']     = $plugin_input['repo_url'];
		$new_settings['plugin_github_token'] = $plugin_input['github_token'];
		$new_settings['plugin_branch']       = $plugin_input['branch'];
		$new_settings['plugin_repo_subdir']  = $plugin_input['repo_subdir'];
		$new_settings['plugin_slug']         = $plugin_input['slug'];
		$new_settings['plugin_enabled']      = $plugin_input['enabled'] ? 1 : 0;
		$new_settings['plugin_auto_activate'] = ! empty( $plugin_input['auto_activate'] ) ? 1 : 0;

		$extra_plugins = array();
		if ( ! empty( $_POST['wpgd_extra_plugins'] ) && is_array( $_POST['wpgd_extra_plugins'] ) ) {
			$old_extras = isset( $old_settings['extra_plugins'] ) && is_array( $old_settings['extra_plugins'] ) ? $old_settings['extra_plugins'] : array();
			foreach ( wp_unslash( $_POST['wpgd_extra_plugins'] ) as $raw_id => $raw_item ) {
				if ( ! is_array( $raw_item ) ) {
					continue;
				}
				$extra_id = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $raw_id );
				if ( '' === $extra_id ) {
					continue;
				}
				$repo_url = isset( $raw_item['repo_url'] ) ? esc_url_raw( trim( (string) $raw_item['repo_url'] ) ) : '';
				$branch   = isset( $raw_item['branch'] ) ? sanitize_text_field( trim( (string) $raw_item['branch'] ) ) : 'main';
				if ( '' === $branch ) {
					$branch = 'main';
				}
				$slug        = isset( $raw_item['slug'] ) ? sanitize_title( trim( (string) $raw_item['slug'] ) ) : '';
				$repo_subdir = isset( $raw_item['repo_subdir'] ) ? trim( sanitize_text_field( (string) $raw_item['repo_subdir'] ), "/ \t\n\r\0\x0B" ) : '';
				$token_input = isset( $raw_item['github_token'] ) ? trim( (string) $raw_item['github_token'] ) : '';
				$prev_token  = isset( $old_extras[ $extra_id ]['github_token'] ) ? $old_extras[ $extra_id ]['github_token'] : '';
				$token       = '' !== $token_input ? sanitize_text_field( $token_input ) : $prev_token;

				if ( '' === $repo_url && empty( $raw_item['enabled'] ) ) {
					continue;
				}
				$extra_plugins[ $extra_id ] = array(
					'repo_url'      => $repo_url,
					'branch'        => $branch,
					'slug'          => $slug,
					'repo_subdir'   => $repo_subdir,
					'github_token'  => $token,
					'enabled'       => ! empty( $raw_item['enabled'] ) ? 1 : 0,
					'auto_activate' => ! empty( $raw_item['auto_activate'] ) ? 1 : 0,
				);
			}
		}
		$new_settings['extra_plugins'] = $extra_plugins;
		$new_settings['interval_seconds']    = $interval;
		// Keep the legacy minutes key in sync for older versions / downgrades.
		$new_settings['interval_minutes']    = $interval >= MINUTE_IN_SECONDS ? (int) ( $interval / MINUTE_IN_SECONDS ) : 1;

		$status = self::status();
		foreach ( array( 'theme', 'plugin' ) as $type ) {
			$old_target = self::target_settings( $old_settings, $type );
			$new_target = 'theme' === $type ? $theme_input : $plugin_input;
			if ( (string) $old_target['repo_url'] !== (string) $new_target['repo_url'] || (string) $old_target['branch'] !== (string) $new_target['branch'] || (string) $old_target['repo_subdir'] !== (string) $new_target['repo_subdir'] || (string) $old_target['slug'] !== (string) $new_target['slug'] ) {
				$status[ $type ] = self::default_target_status();
				$status[ $type ]['last_message'] = __( 'Settings saved. Waiting for the next automatic check.', 'wp-git-deployer' );
			}
		}

		update_option( self::SETTINGS_KEY, $new_settings, false );
		update_option( self::STATUS_KEY, $status, false );
		self::sync_schedule();
		self::redirect_with_notice( self::any_target_enabled( $new_settings ) ? 'saved' : 'paused' );
	}

	private static function posted_text( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		return trim( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) );
	}

	private static function posted_checkbox( $key ) {
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) && '1' === (string) wp_unslash( $_POST[ $key ] );
	}

	private static function read_target_submission( $type, $old_settings ) {
		$is_plugin = 'plugin' === $type;
		$prefix    = $is_plugin ? 'wpgd_plugin_' : 'wpgd_';
		$repo_key  = $prefix . 'repo_url';
		$branch_key = $prefix . 'branch';
		$subdir_key = $prefix . 'repo_subdir';
		$slug_key  = $is_plugin ? 'wpgd_plugin_slug' : 'wpgd_theme_slug';
		$token_key = $prefix . 'github_token';
		$clear_key = $prefix . 'clear_token';
		$enabled_key = $is_plugin ? 'wpgd_plugin_enabled' : 'wpgd_auto_enabled';
		$activate_key = $is_plugin ? 'wpgd_plugin_auto_activate' : 'wpgd_auto_activate';
		$kind = $is_plugin ? 'plugin' : 'theme';

		$repo_input = self::posted_text( $repo_key );
		$repo = '' === $repo_input ? false : self::parse_github_repo( $repo_input );
		$enabled = self::posted_checkbox( $enabled_key );
		$auto_activate = self::posted_checkbox( $activate_key );
		$branch_input = self::posted_text( $branch_key );
		$branch = '' === $branch_input ? 'main' : $branch_input;
		$subdir = self::normalize_repo_subdir( self::posted_text( $subdir_key ) );
		$slug_input = self::posted_text( $slug_key );
		$slug = '' === $slug_input && $repo ? sanitize_title( $repo['repo'] ) : sanitize_title( $slug_input );
		$token_input = self::posted_text( $token_key );

		if ( false === $subdir ) {
			return new WP_Error( 'bad_' . $kind . '_subdir', 'Unsafe source folder path.' );
		}
		if ( '' !== $repo_input && ! $repo ) {
			return new WP_Error( 'invalid_' . $kind, 'Invalid GitHub repository URL.' );
		}
		if ( '' !== $token_input && ! preg_match( '/^[A-Za-z0-9_]{20,255}$/', $token_input ) ) {
			return new WP_Error( 'bad_token', 'Invalid GitHub token format.' );
		}
		if ( ( $enabled || $repo ) && ( ! $repo || ! self::valid_branch( $branch ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,49}$/', $slug ) ) ) {
			return new WP_Error( 'invalid_' . $kind, 'Repository, branch, and destination folder are required.' );
		}
		if ( ! $repo && ! $enabled ) {
			$branch = 'main';
			if ( '' !== $slug_input && ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,49}$/', $slug ) ) {
				return new WP_Error( 'invalid_' . $kind, 'Invalid destination folder.' );
			}
		}
		if ( $is_plugin && $enabled && $slug === basename( dirname( __FILE__ ) ) ) {
			return new WP_Error( 'controller_target', 'The auto-deployer cannot replace its own plugin folder.' );
		}

		if ( '' !== $token_input ) {
			$stored_token = $token_input;
		} elseif ( self::posted_checkbox( $clear_key ) ) {
			$stored_token = '';
		} else {
			$stored_token = $is_plugin ? (string) $old_settings['plugin_github_token'] : (string) $old_settings['github_token'];
		}

		return array(
			'repo_url'    => $repo ? $repo['canonical'] : '',
			'github_token'=> $stored_token,
			'branch'      => $branch,
			'repo_subdir' => $subdir,
			'slug'        => $slug,
			'enabled'     => $enabled,
			'auto_activate' => $auto_activate,
		);
	}

	private static function redirect_with_notice( $notice ) {
		$url = add_query_arg(
			array(
				'page'        => self::ADMIN_PAGE,
				'wp_git_deployer_notice' => $notice,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private static function sync_schedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		self::ensure_schedule();
	}

	public static function ensure_schedule() {
		$settings = self::settings();
		if ( ! self::any_target_enabled( $settings ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		$interval = self::interval_seconds( $settings );
		wp_schedule_event( time() + min( MINUTE_IN_SECONDS, $interval ), self::schedule_key( $interval ), self::CRON_HOOK );
	}

	private static function parse_github_repo( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) || 'github.com' !== strtolower( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$segments = explode( '/', trim( isset( $parts['path'] ) ? $parts['path'] : '', '/' ) );
		if ( 2 !== count( $segments ) ) {
			return false;
		}
		$owner = $segments[0];
		$repo  = preg_replace( '/\.git$/i', '', $segments[1] );
		if ( ! preg_match( '/^(?!-)[A-Za-z0-9-]{1,39}(?<!-)$/', $owner ) || ! preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $repo ) || '.' === $repo || '..' === $repo ) {
			return false;
		}
		return array(
			'owner'     => $owner,
			'repo'      => $repo,
			'canonical' => 'https://github.com/' . $owner . '/' . $repo,
		);
	}

	private static function valid_branch( $branch ) {
		if ( ! is_string( $branch ) || '' === $branch || strlen( $branch ) > 200 ) {
			return false;
		}
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $branch ) ) {
			return false;
		}
		if ( false !== strpos( $branch, '..' ) || false !== strpos( $branch, '//' ) || false !== strpos( $branch, '@{' ) || '/' === substr( $branch, -1 ) || '.' === substr( $branch, -1 ) ) {
			return false;
		}
		return true;
	}

	private static function normalize_repo_subdir( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '';
		}
		$path = str_replace( '\\', '/', $path );
		if ( '/' === substr( $path, 0, 1 ) || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || preg_match( '/[<>:"|?*\x00-\x1F]/', $segment ) ) {
				return false;
			}
		}
		return implode( '/', $segments );
	}

	public static function run_automatic_check() {
		$settings = self::settings();
		if ( ! self::any_target_enabled( $settings ) || ! self::acquire_lock() ) {
			return;
		}

		// download_url(), unzip_file(), copy_dir() and activate_plugin() live in
		// wp-admin/includes/*, which WordPress does not load during WP-Cron runs.
		// Load them once here so every scheduled check can use them.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		try {
			foreach ( array( 'theme', 'plugin' ) as $type ) {
				$target = self::target_settings( $settings, $type );
				if ( ! empty( $target['enabled'] ) && self::target_is_configured( $target ) ) {
					try {
						self::run_target_check( $type, $target );
					} catch ( Throwable $error ) {
						self::record_target_error( $type, 'Deployment check failed unexpectedly: ' . $error->getMessage() );
					}
				}
			}
			if ( ! empty( $settings['extra_plugins'] ) && is_array( $settings['extra_plugins'] ) ) {
				foreach ( $settings['extra_plugins'] as $extra_id => $extra_target ) {
					if ( ! empty( $extra_target['enabled'] ) && self::target_is_configured( $extra_target ) ) {
						try {
							self::run_target_check( 'plugin', $extra_target, (string) $extra_id );
						} catch ( Throwable $error ) {
							self::record_target_error( 'plugin', 'Deployment check failed unexpectedly: ' . $error->getMessage(), (string) $extra_id );
						}
					}
				}
			}
		} finally {
			delete_option( self::LOCK_KEY );
		}
	}

	private static function run_target_check( $type, $target, $extra_id = '' ) {
		$all_status = self::status();
		if ( '' !== $extra_id ) {
			$target_status = isset( $all_status['extra_plugins'][ $extra_id ] ) && is_array( $all_status['extra_plugins'][ $extra_id ] ) ? $all_status['extra_plugins'][ $extra_id ] : self::default_target_status();
		} else {
			$target_status = $all_status[ $type ];
		}
		$target_status['last_checked'] = time();
		self::store_target_status( $type, $target_status, $extra_id );

		$repo = self::parse_github_repo( $target['repo_url'] );
		if ( ! $repo || ! self::valid_branch( $target['branch'] ) ) {
			self::record_target_error( $type, __( 'The saved repository URL or branch is invalid.', 'wp-git-deployer' ) );
			return;
		}

		$token = self::github_token( $target );
		$sha   = self::fetch_latest_commit( $repo, $target['branch'], $token );
		if ( is_wp_error( $sha ) ) {
			self::record_target_error( $type, $sha->get_error_message() );
			return;
		}

		// Keep the original v1 theme hash inputs so upgrades do not trigger a needless redeploy.
		$config_hash = hash( 'sha256', implode( '|', array( $repo['canonical'], $target['branch'], $target['repo_subdir'], $target['slug'] ) ) );
		$target_status = self::status()[ $type ];
		if ( hash_equals( (string) $target_status['last_config_hash'], $config_hash ) && hash_equals( (string) $target_status['last_deployed_sha'], $sha ) ) {
			$target_status['last_error']   = '';
			$target_status['last_message'] = sprintf( __( 'No new commits on %s.', 'wp-git-deployer' ), $target['branch'] );
			self::store_target_status( $type, $target_status, $extra_id );
			return;
		}

		$result = self::deploy_commit( $type, $target, $repo, $sha );
		if ( is_wp_error( $result ) ) {
			self::record_target_error( $type, $result->get_error_message(), $extra_id );
			return;
		}

		$target_status['last_deploy_time']  = time();
		$target_status['last_deployed_sha'] = $sha;
		$target_status['last_config_hash']  = $config_hash;
		$target_status['last_error']        = '';
		$target_status['last_message']      = sprintf( __( 'Automatically deployed commit %s.', 'wp-git-deployer' ), substr( $sha, 0, 12 ) );
		if ( ! empty( $result['cleanup_warning'] ) ) {
			$target_status['last_message'] .= ' ' . __( 'The previous hidden backup could not be removed.', 'wp-git-deployer' );
		}
		if ( ! empty( $target['auto_activate'] ) ) {
			$activation = self::activate_target( $type, $target['slug'] );
			if ( is_wp_error( $activation ) ) {
				// Files are deployed; only activation failed. Keep the new SHA so
				// the next check does not redeploy in a loop.
				$target_status['last_error'] = $activation->get_error_message();
				$target_status['last_message'] .= ' ' . sprintf( __( 'Activation failed: %s', 'wp-git-deployer' ), $activation->get_error_message() );
			} else {
				$target_status['last_message'] .= ' ' . $activation;
			}
		}
		$settings = self::settings();
		if ( ! empty( $settings['auto_clear_cache'] ) ) {
			self::clear_caches();
			$target_status['last_message'] .= ' ' . __( 'Caches cleared.', 'wp-git-deployer' );
		}
		self::store_target_status( $type, $target_status, $extra_id );
	}

	/**
	 * Clear WordPress object cache, rewrite rules, and popular page/asset caches
	 * after a deployment so visitors immediately see the updated theme or plugin.
	 */
	private static function clear_caches() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
		// WP Super Cache.
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		// W3 Total Cache.
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		// WP Rocket.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		// LiteSpeed Cache.
		if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
			LiteSpeed_Cache_API::purge_all();
		} elseif ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		// WP Fastest Cache.
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true );
		}
		// Autoptimize.
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
		}
		// SiteGround Optimizer.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		// Breeze (Cloudways).
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			do_action( 'breeze_clear_all_cache' );
		}
		// Elementor CSS cache.
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		/**
		 * Fires after WP Git Deployer clears caches following a deployment.
		 */
		do_action( 'wp_git_deployer_caches_cleared' );
	}

	/**
	 * Activate the just-deployed theme or plugin. Returns a short success note
	 * or a WP_Error when activation fails.
	 */
	private static function activate_target( $type, $slug ) {
		if ( 'plugin' === $type ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$root = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : trailingslashit( WP_CONTENT_DIR ) . 'plugins';
			$folder = trailingslashit( $root ) . $slug;
			$main_file = self::find_plugin_main_file( $folder );
			if ( ! $main_file ) {
				return new WP_Error( 'wpgd_activate_main_file', 'Could not find the plugin main file to activate.' );
			}
			$plugin_file = $slug . '/' . $main_file;
			if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ) {
				return __( 'The plugin was already active.', 'wp-git-deployer' );
			}
			if ( ! function_exists( 'activate_plugin' ) ) {
				return new WP_Error( 'wpgd_activate_unavailable', 'The plugin activation function is unavailable.' );
			}
			$activated = activate_plugin( $plugin_file, '', false, false );
			if ( is_wp_error( $activated ) ) {
				return new WP_Error( 'wpgd_activate_plugin', 'Could not activate the plugin: ' . $activated->get_error_message() );
			}
			return __( 'The plugin was activated.', 'wp-git-deployer' );
		}

		if ( function_exists( 'get_stylesheet' ) && get_stylesheet() === $slug ) {
			return __( 'The theme was already active.', 'wp-git-deployer' );
		}
		if ( ! function_exists( 'switch_theme' ) ) {
			return new WP_Error( 'wpgd_activate_unavailable', 'The theme activation function is unavailable.' );
		}
		switch_theme( $slug );
		if ( function_exists( 'get_stylesheet' ) && get_stylesheet() !== $slug ) {
			return new WP_Error( 'wpgd_activate_theme', 'Could not activate the theme.' );
		}
		return __( 'The theme was activated.', 'wp-git-deployer' );
	}

	/**
	 * Return the basename of the top-level PHP file with a Plugin Name header,
	 * or false when the folder has none.
	 */
	private static function find_plugin_main_file( $folder ) {
		$entries = @scandir( $folder );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$file = trailingslashit( $folder ) . $entry;
			if ( ! is_file( $file ) || is_link( $file ) || 'php' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
				continue;
			}
			$header = @file_get_contents( $file, false, null, 0, 65536 );
			if ( is_string( $header ) && preg_match( '/^[ \t\/*#@]*Plugin Name\s*:/mi', $header ) ) {
				return $entry;
			}
		}
		return false;
	}

	private static function acquire_lock() {
		$now = time();
		if ( add_option( self::LOCK_KEY, $now, '', false ) ) {
			return true;
		}
		$started = (int) get_option( self::LOCK_KEY, 0 );
		if ( $started > 0 && ( $now - $started ) > 15 * MINUTE_IN_SECONDS ) {
			delete_option( self::LOCK_KEY );
			return add_option( self::LOCK_KEY, $now, '', false );
		}
		return false;
	}

	private static function record_target_error( $type, $message, $extra_id = '' ) {
		$all_status = self::status();
		if ( '' !== $extra_id ) {
			$status = isset( $all_status['extra_plugins'][ $extra_id ] ) && is_array( $all_status['extra_plugins'][ $extra_id ] ) ? $all_status['extra_plugins'][ $extra_id ] : self::default_target_status();
		} else {
			$status = $all_status[ $type ];
		}
		$status['last_error']   = substr( wp_strip_all_tags( (string) $message ), 0, 600 );
		$status['last_message'] = __( 'Automatic deployment did not complete.', 'wp-git-deployer' );
		self::store_target_status( $type, $status, $extra_id );
	}

	private static function fetch_latest_commit( $repo, $branch, $token = '' ) {
		$api_url = 'https://api.github.com/repos/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/commits';
		$api_url = add_query_arg( array( 'sha' => $branch, 'per_page' => 1 ), $api_url );
		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'User-Agent'           => 'WP-Git-Deployer/' . self::VERSION,
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$response = wp_remote_get(
			$api_url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'headers'     => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpgd_github_request', 'GitHub API request failed: ' . $response->get_error_message() );
		}
		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $http_code ) {
			return new WP_Error( 'wpgd_github_http', sprintf( 'GitHub returned HTTP %d. Check the repository URL, branch, token permissions, and GitHub API rate limit.', $http_code ) );
		}
		$commits = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $commits ) || empty( $commits[0]['sha'] ) || ! preg_match( '/^[a-f0-9]{40}$/i', $commits[0]['sha'] ) ) {
			return new WP_Error( 'wpgd_github_response', 'GitHub did not return a valid commit for the selected branch.' );
		}
		return strtolower( $commits[0]['sha'] );
	}

	private static function download_github_archive( $repo, $sha, $token = '' ) {
		// download_url() lives in wp-admin/includes/file.php, which is not loaded
		// during WP-Cron runs. Load it here so scheduled checks can download.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! function_exists( 'download_url' ) ) {
			return new WP_Error( 'wpgd_download_unavailable', 'The download function is unavailable. Update WordPress or check that wp-admin/includes/file.php can be loaded.' );
		}
		if ( '' === $token ) {
			$zip_url = 'https://codeload.github.com/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/zip/' . rawurlencode( $sha );
			return download_url( $zip_url, 120 );
		}

		$api_url = 'https://api.github.com/repos/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/zipball/' . rawurlencode( $sha );
		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'Authorization'        => 'Bearer ' . $token,
			'User-Agent'           => 'WP-Git-Deployer/' . self::VERSION,
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		$response = wp_remote_get(
			$api_url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => 1024,
				'headers'             => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpgd_private_archive', 'GitHub could not prepare the private repository archive: ' . $response->get_error_message() );
		}
		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $http_code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return new WP_Error( 'wpgd_private_archive', sprintf( 'GitHub returned HTTP %d for the archive. Verify the token has access to this repository and Contents: Read-only permission.', $http_code ) );
		}
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( ! is_string( $location ) || '' === $location ) {
			return new WP_Error( 'wpgd_private_archive', 'GitHub did not provide a repository archive download location.' );
		}
		$location_parts = wp_parse_url( $location );
		if ( ! is_array( $location_parts ) || empty( $location_parts['scheme'] ) || 'https' !== strtolower( $location_parts['scheme'] ) || empty( $location_parts['host'] ) || 'codeload.github.com' !== strtolower( $location_parts['host'] ) || isset( $location_parts['user'] ) || isset( $location_parts['pass'] ) || isset( $location_parts['port'] ) || isset( $location_parts['fragment'] ) ) {
			return new WP_Error( 'wpgd_private_archive', 'GitHub returned an unexpected archive host; the download was blocked.' );
		}
		return download_url( $location, 120 );
	}

	private static function deploy_commit( $type, $settings, $repo, $sha ) {
		$token    = self::github_token( $settings );
		$zip_file = self::download_github_archive( $repo, $sha, $token );
		if ( is_wp_error( $zip_file ) ) {
			return new WP_Error( 'wpgd_download', 'Could not download the GitHub source archive: ' . $zip_file->get_error_message() );
		}

		$zip_size = @filesize( $zip_file );
		if ( false === $zip_size || $zip_size <= 0 || $zip_size > self::MAX_ZIP_BYTES ) {
			@unlink( $zip_file );
			return new WP_Error( 'wpgd_zip_size', 'The GitHub archive is empty or exceeds the 100 MB download limit.' );
		}

		$temp_file = wp_tempnam( 'wpgd-theme-deploy' );
		if ( ! $temp_file ) {
			@unlink( $zip_file );
			return new WP_Error( 'wpgd_temp', 'Could not create a temporary working directory.' );
		}
		@unlink( $temp_file );
		$work_dir = $temp_file . '-work';
		if ( ! wp_mkdir_p( $work_dir ) ) {
			@unlink( $zip_file );
			return new WP_Error( 'wpgd_temp', 'Could not create a temporary working directory.' );
		}

		try {
			$zip_validation = self::validate_zip_archive( $zip_file );
			if ( is_wp_error( $zip_validation ) ) {
				return $zip_validation;
			}

			$extract_dir = trailingslashit( $work_dir ) . 'extract';
			if ( ! wp_mkdir_p( $extract_dir ) ) {
				return new WP_Error( 'wpgd_extract', 'Could not create the archive extraction directory.' );
			}
			$unzip_result = self::extract_zip_archive( $zip_file, $extract_dir );
			if ( is_wp_error( $unzip_result ) ) {
				return new WP_Error( 'wpgd_unzip', 'Could not unpack the GitHub archive: ' . $unzip_result->get_error_message() );
			}

			$archive_root = self::find_archive_root( $extract_dir );
			if ( is_wp_error( $archive_root ) ) {
				return $archive_root;
			}
			$source = self::resolve_source_folder( $archive_root, $settings['repo_subdir'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}

			$tree_check = self::inspect_source_tree( $source );
			if ( is_wp_error( $tree_check ) ) {
				return $tree_check;
			}
			$target_check = self::validate_target_folder( $source, $type );
			if ( is_wp_error( $target_check ) ) {
				return $target_check;
			}

			return self::install_target_folder( $source, $type, $settings['slug'] );
		} finally {
			self::remove_path( $work_dir );
			@unlink( $zip_file );
		}
	}

	/**
	 * Extract a validated ZIP archive. Uses ZipArchive directly so scheduled
	 * checks do not depend on WP_Filesystem (which cannot prompt for FTP
	 * credentials during WP-Cron and fails with "Could not access filesystem").
	 * Falls back to WordPress' unzip_file() when ZipArchive is unavailable.
	 * Callers must run validate_zip_archive() first.
	 */
	private static function extract_zip_archive( $zip_file, $extract_dir ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			$opened = $zip->open( $zip_file );
			if ( true !== $opened ) {
				return new WP_Error( 'wpgd_unzip', 'The downloaded GitHub archive is not a valid ZIP file.' );
			}
			$extracted = $zip->extractTo( $extract_dir );
			$zip->close();
			if ( ! $extracted ) {
				return new WP_Error( 'wpgd_unzip', 'Could not extract the GitHub archive.' );
			}
			return true;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return unzip_file( $zip_file, $extract_dir );
	}

	private static function validate_zip_archive( $zip_file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			// WordPress may use its bundled PclZip fallback. unzip_file() still handles extraction.
			return true;
		}
		$zip = new ZipArchive();
		$opened = $zip->open( $zip_file );
		if ( true !== $opened ) {
			return new WP_Error( 'wpgd_invalid_zip', 'The downloaded GitHub archive is not a valid ZIP file.' );
		}
		if ( $zip->numFiles > self::MAX_TREE_FILES ) {
			$zip->close();
			return new WP_Error( 'wpgd_zip_entries', 'The archive contains too many files.' );
		}
		$total_size = 0;
		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$name = $zip->getNameIndex( $index );
			if ( ! is_string( $name ) || '' === $name ) {
				$zip->close();
				return new WP_Error( 'wpgd_zip_path', 'The archive contains an invalid file path.' );
			}
			$name = str_replace( '\\', '/', $name );
			if ( '/' === substr( $name, 0, 1 ) || preg_match( '/^[A-Za-z]:/', $name ) || preg_match( '/[\x00-\x1F]/', $name ) ) {
				$zip->close();
				return new WP_Error( 'wpgd_zip_path', 'The archive contains an unsafe file path.' );
			}
			foreach ( explode( '/', rtrim( $name, '/' ) ) as $component ) {
				if ( '..' === $component || '.' === $component ) {
					$zip->close();
					return new WP_Error( 'wpgd_zip_path', 'The archive contains a path traversal entry.' );
				}
			}
			$stats = $zip->statIndex( $index );
			if ( is_array( $stats ) && isset( $stats['size'] ) ) {
				$total_size += (int) $stats['size'];
				if ( $total_size > self::MAX_TREE_BYTES ) {
					$zip->close();
					return new WP_Error( 'wpgd_zip_expansion', 'The expanded archive exceeds the 250 MB limit.' );
				}
			}
			if ( method_exists( $zip, 'getExternalAttributesIndex' ) ) {
				$operating_system = 0;
				$attributes       = 0;
				if ( $zip->getExternalAttributesIndex( $index, $operating_system, $attributes ) && defined( 'ZipArchive::OPSYS_UNIX' ) && ZipArchive::OPSYS_UNIX === $operating_system ) {
					$mode = ( $attributes >> 16 ) & 0170000;
					if ( 0120000 === $mode ) {
						$zip->close();
						return new WP_Error( 'wpgd_zip_symlink', 'The archive contains a symbolic link, which is not allowed.' );
					}
				}
			}
		}
		$zip->close();
		return true;
	}

	private static function find_archive_root( $extract_dir ) {
		$entries = @scandir( $extract_dir );
		if ( ! is_array( $entries ) ) {
			return new WP_Error( 'wpgd_archive_root', 'Could not read the extracted GitHub archive.' );
		}
		$directories = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = trailingslashit( $extract_dir ) . $entry;
			if ( is_link( $path ) ) {
				return new WP_Error( 'wpgd_archive_root', 'The archive contains an unexpected symbolic link.' );
			}
			if ( is_dir( $path ) ) {
				$directories[] = $path;
			} else {
				return new WP_Error( 'wpgd_archive_root', 'The archive does not have the expected GitHub folder structure.' );
			}
		}
		if ( 1 !== count( $directories ) ) {
			return new WP_Error( 'wpgd_archive_root', 'The archive does not contain exactly one repository folder.' );
		}
		return $directories[0];
	}

	private static function resolve_source_folder( $archive_root, $subdir ) {
		$root_real = realpath( $archive_root );
		if ( false === $root_real ) {
			return new WP_Error( 'wpgd_source', 'Could not locate the repository folder in the archive.' );
		}
		$current = $root_real;
		if ( '' !== $subdir ) {
			foreach ( explode( '/', $subdir ) as $component ) {
				$current = trailingslashit( $current ) . $component;
				if ( is_link( $current ) ) {
					return new WP_Error( 'wpgd_source_link', 'The selected source folder contains a symbolic link.' );
				}
				if ( ! is_dir( $current ) ) {
					return new WP_Error( 'wpgd_source_missing', 'The configured source subdirectory was not found in the selected branch.' );
				}
			}
		}
		$source_real = realpath( $current );
		if ( false === $source_real ) {
			return new WP_Error( 'wpgd_source', 'Could not resolve the selected source folder.' );
		}
		$normalized_root   = trailingslashit( wp_normalize_path( $root_real ) );
		$normalized_source = wp_normalize_path( $source_real );
		if ( $normalized_source !== rtrim( $normalized_root, '/' ) && 0 !== strpos( $normalized_source, $normalized_root ) ) {
			return new WP_Error( 'wpgd_source_escape', 'The selected source folder resolves outside the repository archive.' );
		}
		return $source_real;
	}

	private static function inspect_source_tree( $source ) {
		$count = 0;
		$bytes = 0;
		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $item ) {
				$count++;
				if ( $count > self::MAX_TREE_FILES ) {
					return new WP_Error( 'wpgd_tree_entries', 'The selected source folder contains too many files.' );
				}
				if ( $item->isLink() ) {
					return new WP_Error( 'wpgd_tree_symlink', 'The selected source contains a symbolic link, which is not allowed.' );
				}
				if ( ! $item->isDir() ) {
					if ( ! $item->isFile() ) {
						return new WP_Error( 'wpgd_tree_type', 'The selected source contains an unsupported file type.' );
					}
					$bytes += (int) $item->getSize();
					if ( $bytes > self::MAX_TREE_BYTES ) {
						return new WP_Error( 'wpgd_tree_size', 'The selected source folder expands beyond the 250 MB limit.' );
					}
				}
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpgd_tree_scan', 'Could not safely inspect the selected source folder.' );
		}
		return true;
	}

	private static function validate_target_folder( $folder, $type ) {
		return 'plugin' === $type ? self::validate_plugin_folder( $folder ) : self::validate_theme_folder( $folder );
	}

	private static function validate_theme_folder( $folder ) {
		$style = trailingslashit( $folder ) . 'style.css';
		if ( ! is_file( $style ) || is_link( $style ) || @filesize( $style ) > 1048576 ) {
			return new WP_Error( 'wpgd_not_theme', 'The selected folder is not a valid WordPress theme: style.css is missing or too large.' );
		}
		$header = @file_get_contents( $style, false, null, 0, 65536 );
		if ( ! is_string( $header ) || ! preg_match( '/^[ \t\/*#@]*Theme Name\s*:/mi', $header ) ) {
			return new WP_Error( 'wpgd_theme_header', 'The theme style.css must include a WordPress Theme Name header.' );
		}
		$classic_index = trailingslashit( $folder ) . 'index.php';
		$block_index   = trailingslashit( $folder ) . 'templates/index.html';
		if ( ( ! is_file( $classic_index ) || is_link( $classic_index ) ) && ( ! is_file( $block_index ) || is_link( $block_index ) ) ) {
			return new WP_Error( 'wpgd_theme_index', 'The theme must contain index.php or templates/index.html.' );
		}
		return true;
	}

	private static function validate_plugin_folder( $folder ) {
		$entries = @scandir( $folder );
		if ( ! is_array( $entries ) ) {
			return new WP_Error( 'wpgd_plugin_folder', 'Could not read the selected plugin folder.' );
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$file = trailingslashit( $folder ) . $entry;
			if ( ! is_file( $file ) || is_link( $file ) || 'php' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
				continue;
			}
			$header = @file_get_contents( $file, false, null, 0, 65536 );
			if ( is_string( $header ) && preg_match( '/^[ \t\/*#@]*Plugin Name\s*:/mi', $header ) ) {
				return true;
			}
		}
		return new WP_Error( 'wpgd_plugin_header', 'The plugin folder must contain a top-level PHP file with a WordPress Plugin Name header.' );
	}

	private static function install_target_folder( $source, $type, $slug ) {
		if ( ! in_array( $type, array( 'theme', 'plugin' ), true ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,49}$/', $slug ) ) {
			return new WP_Error( 'wpgd_slug', 'The destination folder name is invalid.' );
		}
		$target_label = 'plugin' === $type ? 'plugin' : 'theme';
		if ( 'theme' === $type ) {
			$root = get_theme_root();
		} else {
			$root = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : trailingslashit( WP_CONTENT_DIR ) . 'plugins';
		}
		if ( ! is_string( $root ) || '' === $root || ! is_dir( $root ) ) {
			return new WP_Error( 'wpgd_target_root', 'The WordPress ' . $target_label . ' directory could not be found.' );
		}
		$root = realpath( $root );
		if ( false === $root || ! is_writable( $root ) ) {
			return new WP_Error( 'wpgd_target_permissions', 'The WordPress ' . $target_label . ' directory is not writable by PHP. Unattended deployment requires direct write permission.' );
		}

		$target = trailingslashit( $root ) . $slug;
		if ( 'plugin' === $type ) {
			$controller_dir = realpath( dirname( __FILE__ ) );
			if ( false !== $controller_dir && wp_normalize_path( $controller_dir ) === wp_normalize_path( $target ) ) {
				return new WP_Error( 'wpgd_controller_target', 'The auto-deployer cannot replace its own plugin folder.' );
			}
		}
		$backup = trailingslashit( $root ) . '.wpgd-' . $type . '-' . $slug . '-backup';
		$stage  = trailingslashit( $root ) . '.wpgd-' . $type . '-' . $slug . '-stage-' . wp_generate_password( 10, false, false );

		if ( is_link( $target ) ) {
			return new WP_Error( 'wpgd_target_link', 'The destination folder is a symbolic link; deployment stopped for safety.' );
		}
		if ( ( file_exists( $target ) && ! is_dir( $target ) ) || is_link( $backup ) ) {
			return new WP_Error( 'wpgd_target_type', 'The destination or backup path is not a normal directory.' );
		}

		// Recover a previous interrupted replacement before starting another deployment.
		if ( ! file_exists( $target ) && is_dir( $backup ) ) {
			if ( ! @rename( $backup, $target ) ) {
				return new WP_Error( 'wpgd_recovery', 'A previous hidden backup could not be restored. Check write permissions for the destination directory.' );
			}
		}
		if ( file_exists( $backup ) && ! self::remove_path( $backup ) ) {
			return new WP_Error( 'wpgd_backup_cleanup', 'Could not clear a previous hidden deployment backup.' );
		}
		if ( file_exists( $stage ) || is_link( $stage ) ) {
			if ( ! self::remove_path( $stage ) ) {
				return new WP_Error( 'wpgd_stage_cleanup', 'Could not clear a temporary deployment folder.' );
			}
		}

		$copy_result = self::copy_directory( $source, $stage );
		if ( is_wp_error( $copy_result ) ) {
			self::remove_path( $stage );
			return new WP_Error( 'wpgd_stage_copy', 'Could not copy the ' . $target_label . ' into staging: ' . $copy_result->get_error_message() );
		}
		$stage_check = self::validate_target_folder( $stage, $type );
		if ( is_wp_error( $stage_check ) ) {
			self::remove_path( $stage );
			return $stage_check;
		}

		$had_target = file_exists( $target );
		if ( $had_target && ! @rename( $target, $backup ) ) {
			self::remove_path( $stage );
			return new WP_Error( 'wpgd_target_backup', 'Could not move the existing ' . $target_label . ' aside. Check write permissions and ownership.' );
		}
		if ( ! @rename( $stage, $target ) ) {
			if ( $had_target ) {
				@rename( $backup, $target );
			}
			self::remove_path( $stage );
			return new WP_Error( 'wpgd_target_install', 'Could not move the staged ' . $target_label . ' into place. The previous version was restored where possible.' );
		}

		if ( 'theme' === $type && function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( true );
		} elseif ( 'plugin' === $type ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			if ( function_exists( 'wp_clean_plugins_cache' ) ) {
				wp_clean_plugins_cache( true );
			}
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $target, FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $iterator as $item ) {
					if ( $item->isFile() && 'php' === strtolower( pathinfo( $item->getFilename(), PATHINFO_EXTENSION ) ) ) {
						wp_opcache_invalidate( $item->getPathname(), true );
					}
				}
			} catch ( Throwable $error ) {
				// Cache invalidation is best-effort; the target files are already installed.
			}
		}

		$cleanup_warning = false;
		if ( $had_target && ! self::remove_path( $backup ) ) {
			$cleanup_warning = true;
		}
		return array( 'cleanup_warning' => $cleanup_warning );
	}

	/**
	 * Recursively copy a directory without relying on WP_Filesystem so
	 * scheduled (cron) deployments work regardless of FS_METHOD.
	 */
	private static function copy_directory( $source, $destination ) {
		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'wpgd_copy_source', 'Source directory does not exist.' );
		}
		if ( ! wp_mkdir_p( $destination ) ) {
			return new WP_Error( 'wpgd_copy_mkdir', 'Could not create staging directory.' );
		}
		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			$source_prefix = trailingslashit( $source );
			foreach ( $iterator as $item ) {
				$relative = substr( $item->getPathname(), strlen( $source_prefix ) );
				$target   = trailingslashit( $destination ) . $relative;
				if ( $item->isLink() ) {
					return new WP_Error( 'wpgd_copy_symlink', 'Symbolic links are not permitted in deployed packages.' );
				}
				if ( $item->isDir() ) {
					if ( ! wp_mkdir_p( $target ) ) {
						return new WP_Error( 'wpgd_copy_mkdir', 'Could not create directory: ' . $relative );
					}
				} elseif ( ! @copy( $item->getPathname(), $target ) ) {
					return new WP_Error( 'wpgd_copy_file', 'Could not copy file: ' . $relative );
				}
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'wpgd_copy_exception', $e->getMessage() );
		}
		return true;
	}

	private static function remove_path( $path ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			return @unlink( $path );
		}
		if ( ! is_dir( $path ) ) {
			return ! file_exists( $path );
		}
		$items = @scandir( $path );
		if ( ! is_array( $items ) ) {
			return false;
		}
		$success = true;
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			if ( ! self::remove_path( trailingslashit( $path ) . $item ) ) {
				$success = false;
			}
		}
		return $success && @rmdir( $path );
	}
}

WP_Git_Deployer::init();
register_activation_hook( __FILE__, array( 'WP_Git_Deployer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WP_Git_Deployer', 'deactivate' ) );
