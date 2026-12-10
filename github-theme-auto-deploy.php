<?php
/**
 * Plugin Name: GitHub Theme & Plugin Auto Deploy
 * Description: Automatically deploys a WordPress theme and plugin from public or private GitHub repository branches using scheduled checks.
 * Version: 2.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Site Administrator
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: github-theme-auto-deploy
 */

defined( 'ABSPATH' ) || exit;

final class GHAD_GitHub_Theme_Auto_Deploy {
	const VERSION       = '2.0.0';
	const SETTINGS_KEY  = 'ghad_settings';
	const STATUS_KEY    = 'ghad_status';
	const LOCK_KEY      = 'ghad_deploy_lock';
	const CRON_HOOK     = 'ghad_check_github_theme';
	const ADMIN_PAGE    = 'ghad-github-theme-auto-deploy';
	const MAX_ZIP_BYTES = 104857600; // 100 MB.
	const MAX_TREE_BYTES = 262144000; // 250 MB uncompressed.
	const MAX_TREE_FILES = 20000;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedules' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'add_plugin_action_links' ) );
		add_action( 'admin_post_ghad_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_automatic_check' ) );
	}

	public static function activate() {
		add_option( self::SETTINGS_KEY, self::default_settings(), '', false );
		add_option( self::STATUS_KEY, self::default_status(), '', false );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_option( self::LOCK_KEY );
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
			'interval_minutes'     => 5,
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
		$saved = get_option( self::SETTINGS_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	private static function status() {
		$saved    = get_option( self::STATUS_KEY, array() );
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
				'token_constant' => 'GHAD_PLUGIN_GITHUB_TOKEN',
			);
		}
		return array(
			'repo_url'    => $settings['repo_url'],
			'github_token'=> $settings['github_token'],
			'branch'      => $settings['branch'],
			'repo_subdir' => $settings['repo_subdir'],
			'slug'           => $settings['theme_slug'],
			'enabled'       => $settings['auto_enabled'],
			'token_constant' => 'GHAD_GITHUB_TOKEN',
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
		return false;
	}

	private static function store_target_status( $type, $target_status ) {
		$status = self::status();
		$status[ $type ] = $target_status;
		update_option( self::STATUS_KEY, $status, false );
	}

	public static function add_cron_schedules( $schedules ) {
		foreach ( array( 5, 10, 15, 30, 60 ) as $minutes ) {
			$key                = 'ghad_' . $minutes . '_minutes';
			$schedules[ $key ] = array(
				'interval' => $minutes * MINUTE_IN_SECONDS,
				'display'  => sprintf( 'Every %d minutes', $minutes ),
			);
		}
		return $schedules;
	}

	public static function add_admin_page() {
		add_management_page(
			__( 'GitHub Auto Deploy', 'github-theme-auto-deploy' ),
			__( 'GitHub Auto Deploy', 'github-theme-auto-deploy' ),
			'manage_options',
			self::ADMIN_PAGE,
			array( __CLASS__, 'render_admin_page' )
		);
	}

	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( 'tools_page_' . self::ADMIN_PAGE !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'ghad-admin', plugins_url( 'assets/admin.css', __FILE__ ), array(), self::VERSION );
		wp_enqueue_script( 'ghad-admin', plugins_url( 'assets/admin.js', __FILE__ ), array(), self::VERSION, true );
	}

	public static function add_plugin_action_links( $links ) {
		$url = add_query_arg( 'page', self::ADMIN_PAGE, admin_url( 'tools.php' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Configure', 'github-theme-auto-deploy' ) . '</a>' );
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
		$notice        = isset( $_GET['ghad_notice'] ) ? sanitize_key( wp_unslash( $_GET['ghad_notice'] ) ) : '';
		$notices       = array(
			'saved'             => array( 'success', __( 'Settings saved. Enabled targets will deploy automatically when their branches change.', 'github-theme-auto-deploy' ) ),
			'paused'            => array( 'success', __( 'Settings saved. Both deployment targets are paused.', 'github-theme-auto-deploy' ) ),
			'invalid_theme'     => array( 'error', __( 'Check the theme repository URL, branch, and destination folder.', 'github-theme-auto-deploy' ) ),
			'invalid_plugin'    => array( 'error', __( 'Check the plugin repository URL, branch, and destination folder.', 'github-theme-auto-deploy' ) ),
			'bad_theme_subdir'  => array( 'error', __( 'The theme source folder must be a safe relative path.', 'github-theme-auto-deploy' ) ),
			'bad_plugin_subdir' => array( 'error', __( 'The plugin source folder must be a safe relative path.', 'github-theme-auto-deploy' ) ),
			'bad_token'         => array( 'error', __( 'The token format is invalid. Use a GitHub personal access token with letters, numbers, and underscores.', 'github-theme-auto-deploy' ) ),
			'bad_interval'      => array( 'error', __( 'Choose one of the available check intervals.', 'github-theme-auto-deploy' ) ),
			'controller_target' => array( 'error', __( 'The auto-deployer cannot replace its own plugin folder. Choose a different plugin destination folder.', 'github-theme-auto-deploy' ) ),
		);
		$badge_class   = $any_active ? 'is-on' : 'is-off';
		if ( $theme_active && $plugin_active ) {
			$badge_text = __( 'Theme and plugin auto-deploy are on', 'github-theme-auto-deploy' );
		} elseif ( $theme_active ) {
			$badge_text = __( 'Theme auto-deploy is on', 'github-theme-auto-deploy' );
		} elseif ( $plugin_active ) {
			$badge_text = __( 'Plugin auto-deploy is on', 'github-theme-auto-deploy' );
		} elseif ( ! empty( $theme_target['repo_url'] ) || ! empty( $plugin_target['repo_url'] ) ) {
			$badge_text = __( 'Deployment is paused', 'github-theme-auto-deploy' );
		} else {
			$badge_text = __( 'Set up a theme, plugin, or both', 'github-theme-auto-deploy' );
		}
		$next_check = wp_next_scheduled( self::CRON_HOOK );
		?>
		<div class="wrap ghad-wrap">
			<div class="ghad-header">
				<div>
					<div class="ghad-kicker"><?php esc_html_e( 'One dashboard. Two deployment targets.', 'github-theme-auto-deploy' ); ?></div>
					<h1><?php esc_html_e( 'GitHub Auto Deploy', 'github-theme-auto-deploy' ); ?></h1>
					<p class="ghad-intro"><?php esc_html_e( 'Connect a theme repository, a plugin repository, or both. WordPress checks each selected branch and deploys new commits automatically.', 'github-theme-auto-deploy' ); ?></p>
				</div>
				<div class="ghad-live-badge <?php echo esc_attr( $badge_class ); ?>"><span class="ghad-status-dot" aria-hidden="true"></span><?php echo esc_html( $badge_text ); ?></div>
			</div>

			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible ghad-notice"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
				<div class="ghad-wpcron-warning"><strong><?php esc_html_e( 'One hosting setting to check:', 'github-theme-auto-deploy' ); ?></strong> <?php esc_html_e( 'WordPress-Cron is disabled. Ask your host to schedule wp-cron.php at least as often as the interval you choose below.', 'github-theme-auto-deploy' ); ?></div>
			<?php endif; ?>

			<div class="ghad-stats" aria-label="<?php esc_attr_e( 'Deployment overview', 'github-theme-auto-deploy' ); ?>">
				<div class="ghad-stat">
					<span class="ghad-stat-label"><?php esc_html_e( 'Theme target', 'github-theme-auto-deploy' ); ?></span>
					<strong><?php echo esc_html( ! empty( $theme_target['repo_url'] ) ? ( $theme_active ? __( 'Automatic deployment on', 'github-theme-auto-deploy' ) : __( 'Configured, but paused', 'github-theme-auto-deploy' ) ) : __( 'Not configured', 'github-theme-auto-deploy' ) ); ?></strong>
					<small><?php echo esc_html( self::format_time( $status['theme']['last_deploy_time'] ) ); ?></small>
				</div>
				<div class="ghad-stat">
					<span class="ghad-stat-label"><?php esc_html_e( 'Plugin target', 'github-theme-auto-deploy' ); ?></span>
					<strong><?php echo esc_html( ! empty( $plugin_target['repo_url'] ) ? ( $plugin_active ? __( 'Automatic deployment on', 'github-theme-auto-deploy' ) : __( 'Configured, but paused', 'github-theme-auto-deploy' ) ) : __( 'Not configured', 'github-theme-auto-deploy' ) ); ?></strong>
					<small><?php echo esc_html( self::format_time( $status['plugin']['last_deploy_time'] ) ); ?></small>
				</div>
				<div class="ghad-stat">
					<span class="ghad-stat-label"><?php esc_html_e( 'Last check', 'github-theme-auto-deploy' ); ?></span>
					<strong><?php echo esc_html( self::format_time( max( (int) $status['theme']['last_checked'], (int) $status['plugin']['last_checked'] ) ) ); ?></strong>
					<small><?php esc_html_e( 'WordPress-Cron checks enabled targets', 'github-theme-auto-deploy' ); ?></small>
				</div>
				<div class="ghad-stat">
					<span class="ghad-stat-label"><?php esc_html_e( 'Next check', 'github-theme-auto-deploy' ); ?></span>
					<strong><?php echo esc_html( self::format_time( $next_check ? $next_check : 0 ) ); ?></strong>
					<small><?php echo esc_html( sprintf( __( 'Every %d minutes', 'github-theme-auto-deploy' ), absint( $settings['interval_minutes'] ) ) ); ?></small>
				</div>
			</div>

			<div class="ghad-main-grid">
				<main>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ghad-form">
						<input type="hidden" name="action" value="ghad_save_settings" />
						<?php wp_nonce_field( 'ghad_save_settings' ); ?>
						<?php self::render_target_card( 'theme', $settings, $status['theme'] ); ?>
						<?php self::render_target_card( 'plugin', $settings, $status['plugin'] ); ?>

						<section class="ghad-card">
							<div class="ghad-section-heading">
								<span class="ghad-step-number">3</span>
								<div><h2><?php esc_html_e( 'Set the shared check schedule', 'github-theme-auto-deploy' ); ?></h2><p><?php esc_html_e( 'This interval applies to both targets. You can enable either one or both.', 'github-theme-auto-deploy' ); ?></p></div>
							</div>
							<div class="ghad-field">
								<label class="ghad-label" for="ghad_interval_minutes"><?php esc_html_e( 'Check GitHub', 'github-theme-auto-deploy' ); ?></label>
								<div class="ghad-schedule-line">
									<select class="ghad-control" name="ghad_interval_minutes" id="ghad_interval_minutes">
										<?php foreach ( array( 5, 10, 15, 30, 60 ) as $minutes ) : ?>
											<option value="<?php echo esc_attr( $minutes ); ?>" <?php selected( (int) $settings['interval_minutes'], $minutes ); ?>><?php echo esc_html( sprintf( _n( 'Every %d minute', 'Every %d minutes', $minutes, 'github-theme-auto-deploy' ), $minutes ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<span><?php esc_html_e( 'and deploy each target if its branch has changed.', 'github-theme-auto-deploy' ); ?></span>
								</div>
								<p class="ghad-cron-note"><?php esc_html_e( 'WordPress-Cron runs when your site receives visits, so a quiet site may check late. For reliable timing, ask your host to call wp-cron.php at this interval.', 'github-theme-auto-deploy' ); ?></p>
							</div>
						</section>

						<div class="ghad-actions">
							<button type="submit" class="button button-primary button-hero ghad-save"><?php esc_html_e( 'Save settings', 'github-theme-auto-deploy' ); ?></button>
							<span class="ghad-save-note"><?php esc_html_e( 'Set up a theme, a plugin, or both. Once saved, new commits deploy without another click.', 'github-theme-auto-deploy' ); ?></span>
						</div>
					</form>
				</main>

				<aside class="ghad-sidebar">
					<div class="ghad-card ghad-side-card">
						<h2><?php esc_html_e( 'How it works', 'github-theme-auto-deploy' ); ?></h2>
						<ol class="ghad-how-list">
							<li><strong><?php esc_html_e( 'Set up either target.', 'github-theme-auto-deploy' ); ?></strong> <?php esc_html_e( 'Use separate repository settings for the theme and plugin.', 'github-theme-auto-deploy' ); ?></li>
							<li><strong><?php esc_html_e( 'Save once.', 'github-theme-auto-deploy' ); ?></strong> <?php esc_html_e( 'The enabled targets are checked on the shared schedule.', 'github-theme-auto-deploy' ); ?></li>
							<li><strong><?php esc_html_e( 'Commits deploy automatically.', 'github-theme-auto-deploy' ); ?></strong> <?php esc_html_e( 'Each target is validated and updated independently.', 'github-theme-auto-deploy' ); ?></li>
						</ol>
					</div>
					<div class="ghad-card ghad-side-card ghad-warning-card">
						<h2><?php esc_html_e( 'Before you start', 'github-theme-auto-deploy' ); ?></h2>
						<ul>
							<li><?php esc_html_e( 'The selected destination folder is mirrored from GitHub. Local-only files and edits are removed.', 'github-theme-auto-deploy' ); ?></li>
							<li><?php esc_html_e( 'PHP must be able to write to both wp-content/themes and wp-content/plugins for the targets you enable.', 'github-theme-auto-deploy' ); ?></li>
							<li><?php esc_html_e( 'Themes and plugins can execute PHP. Only deploy repositories and branches you trust.', 'github-theme-auto-deploy' ); ?></li>
							<li><?php esc_html_e( 'The auto-deployer will not replace its own plugin folder.', 'github-theme-auto-deploy' ); ?></li>
						</ul>
					</div>
				</aside>
			</div>
		</div>
		<?php
	}

	private static function render_target_card( $type, $settings, $target_status ) {
		$is_plugin        = 'plugin' === $type;
		$target           = self::target_settings( $settings, $type );
		$label            = $is_plugin ? __( 'Plugin', 'github-theme-auto-deploy' ) : __( 'Theme', 'github-theme-auto-deploy' );
		$target_lower     = $is_plugin ? __( 'plugin', 'github-theme-auto-deploy' ) : __( 'theme', 'github-theme-auto-deploy' );
		$post_prefix      = $is_plugin ? 'ghad_plugin_' : 'ghad_';
		$enabled_name     = $is_plugin ? 'ghad_plugin_enabled' : 'ghad_auto_enabled';
		$enabled_id       = $is_plugin ? 'ghad_plugin_enabled' : 'ghad_theme_enabled';
		$url_name         = $post_prefix . 'repo_url';
		$branch_name      = $post_prefix . 'branch';
		$subdir_name      = $post_prefix . 'repo_subdir';
		$slug_name        = $is_plugin ? 'ghad_plugin_slug' : 'ghad_theme_slug';
		$token_name       = $post_prefix . 'github_token';
		$clear_token_name = $post_prefix . 'clear_token';
		$active           = ! empty( $target['enabled'] ) && self::target_is_configured( $target );
		$configured       = ! empty( $target['repo_url'] );
		$target_state     = $active ? __( 'Auto-deploy on', 'github-theme-auto-deploy' ) : ( $configured ? __( 'Paused', 'github-theme-auto-deploy' ) : __( 'Not configured', 'github-theme-auto-deploy' ) );
		$auth_label       = self::token_source_label( $target );
		$auth_configured  = '' !== self::github_token( $target );
		?>
		<section class="ghad-card ghad-target-card ghad-target-<?php echo esc_attr( $type ); ?>">
			<div class="ghad-section-heading">
				<span class="ghad-step-number"><?php echo $is_plugin ? '2' : '1'; ?></span>
				<div class="ghad-target-heading-copy"><h2><?php echo esc_html( sprintf( __( 'Deploy a WordPress %s', 'github-theme-auto-deploy' ), $target_lower ) ); ?></h2><p><?php echo $is_plugin ? esc_html__( 'Use a plugin repo and destination folder under wp-content/plugins.', 'github-theme-auto-deploy' ) : esc_html__( 'Use a theme repo and destination folder under wp-content/themes.', 'github-theme-auto-deploy' ); ?></p></div>
				<span class="ghad-target-pill <?php echo $active ? 'is-on' : 'is-off'; ?>"><?php echo esc_html( $target_state ); ?></span>
			</div>

			<label class="ghad-auto-row">
				<input type="checkbox" id="<?php echo esc_attr( $enabled_id ); ?>" name="<?php echo esc_attr( $enabled_name ); ?>" value="1" <?php checked( ! empty( $target['enabled'] ) ); ?> />
				<span><strong><?php echo esc_html( sprintf( __( 'Automatically deploy this %s', 'github-theme-auto-deploy' ), $target_lower ) ); ?></strong><span><?php esc_html_e( 'Turn this off to pause this target without deleting its settings.', 'github-theme-auto-deploy' ); ?></span></span>
			</label>

			<div class="ghad-field-grid">
				<div class="ghad-field">
					<label class="ghad-label" for="<?php echo esc_attr( $url_name ); ?>"><?php esc_html_e( 'GitHub repository URL', 'github-theme-auto-deploy' ); ?><span class="ghad-required"><?php esc_html_e( 'Required when enabled', 'github-theme-auto-deploy' ); ?></span></label>
					<input class="ghad-control" name="<?php echo esc_attr( $url_name ); ?>" id="<?php echo esc_attr( $url_name ); ?>" type="url" data-ghad-required="<?php echo esc_attr( $type ); ?>" placeholder="https://github.com/owner/repository" value="<?php echo esc_attr( $target['repo_url'] ); ?>" />
					<p class="ghad-help"><?php esc_html_e( 'Paste the repository page URL. Public repos need no token.', 'github-theme-auto-deploy' ); ?></p>
				</div>
				<div class="ghad-field">
					<label class="ghad-label" for="<?php echo esc_attr( $branch_name ); ?>"><?php esc_html_e( 'Branch', 'github-theme-auto-deploy' ); ?><span class="ghad-required"><?php esc_html_e( 'Required when enabled', 'github-theme-auto-deploy' ); ?></span></label>
					<input class="ghad-control" name="<?php echo esc_attr( $branch_name ); ?>" id="<?php echo esc_attr( $branch_name ); ?>" type="text" data-ghad-required="<?php echo esc_attr( $type ); ?>" placeholder="main" value="<?php echo esc_attr( $target['branch'] ); ?>" />
					<p class="ghad-help"><?php esc_html_e( 'Use the exact branch name from GitHub.', 'github-theme-auto-deploy' ); ?></p>
				</div>
			</div>

			<div class="ghad-field">
				<label class="ghad-label" for="<?php echo esc_attr( $token_name ); ?>"><?php esc_html_e( 'GitHub access token', 'github-theme-auto-deploy' ); ?><span class="ghad-optional"><?php esc_html_e( 'Only needed for a private repo', 'github-theme-auto-deploy' ); ?></span></label>
				<div class="ghad-token-control">
					<input class="ghad-control" name="<?php echo esc_attr( $token_name ); ?>" id="<?php echo esc_attr( $token_name ); ?>" type="password" value="" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Paste a fine-grained personal access token', 'github-theme-auto-deploy' ); ?>" />
					<button class="button ghad-token-toggle" type="button" data-ghad-toggle-token="<?php echo esc_attr( $token_name ); ?>" aria-controls="<?php echo esc_attr( $token_name ); ?>" aria-pressed="false"><?php esc_html_e( 'Show', 'github-theme-auto-deploy' ); ?></button>
				</div>
				<p class="ghad-help"><?php esc_html_e( 'Use a fine-grained token limited to this repo with Contents: Read-only permission. Leave blank to keep the saved token.', 'github-theme-auto-deploy' ); ?></p>
				<span class="ghad-auth-state <?php echo $auth_configured ? 'has-token' : ''; ?>"><?php echo esc_html( $auth_label ); ?></span>
				<?php if ( ! empty( $target['github_token'] ) ) : ?>
					<label class="ghad-clear-token"><input type="checkbox" name="<?php echo esc_attr( $clear_token_name ); ?>" value="1" /> <?php esc_html_e( 'Remove this saved token', 'github-theme-auto-deploy' ); ?></label>
				<?php endif; ?>
				<div class="ghad-private-help">
					<strong><?php esc_html_e( 'Token storage', 'github-theme-auto-deploy' ); ?></strong>
					<p><?php esc_html_e( 'A token entered here is saved in the WordPress database and never shown again. For stronger protection, define the matching constant in wp-config.php; it takes priority over a saved token.', 'github-theme-auto-deploy' ); ?></p>
					<details><summary><?php esc_html_e( 'Show secure wp-config.php example', 'github-theme-auto-deploy' ); ?></summary>
						<p><?php esc_html_e( 'Use the theme constant for the theme repo and the plugin constant for the plugin repo. Do not commit either token to GitHub.', 'github-theme-auto-deploy' ); ?></p>
						<code><?php echo $is_plugin ? "define( 'GHAD_PLUGIN_GITHUB_TOKEN', 'your_token_here' );" : "define( 'GHAD_GITHUB_TOKEN', 'your_token_here' );"; ?></code>
					</details>
				</div>
			</div>

			<div class="ghad-field-grid">
				<div class="ghad-field">
					<label class="ghad-label" for="<?php echo esc_attr( $subdir_name ); ?>"><?php esc_html_e( 'Source folder inside the repo', 'github-theme-auto-deploy' ); ?><span class="ghad-optional"><?php esc_html_e( 'Optional', 'github-theme-auto-deploy' ); ?></span></label>
					<input class="ghad-control" name="<?php echo esc_attr( $subdir_name ); ?>" id="<?php echo esc_attr( $subdir_name ); ?>" type="text" value="<?php echo esc_attr( $target['repo_subdir'] ); ?>" placeholder="Leave blank if at repo root" />
					<p class="ghad-help"><?php esc_html_e( 'For a monorepo, enter a relative folder path.', 'github-theme-auto-deploy' ); ?></p>
				</div>
				<div class="ghad-field">
					<label class="ghad-label" for="<?php echo esc_attr( $slug_name ); ?>"><?php esc_html_e( 'Destination folder name', 'github-theme-auto-deploy' ); ?><span class="ghad-optional"><?php esc_html_e( 'Optional', 'github-theme-auto-deploy' ); ?></span></label>
					<input class="ghad-control" name="<?php echo esc_attr( $slug_name ); ?>" id="<?php echo esc_attr( $slug_name ); ?>" type="text" value="<?php echo esc_attr( $target['slug'] ); ?>" placeholder="Defaults to repository name" />
					<p class="ghad-help"><?php echo $is_plugin ? esc_html__( 'This folder under wp-content/plugins will be replaced. The auto-deployer cannot replace its own folder.', 'github-theme-auto-deploy' ) : esc_html__( 'This folder under wp-content/themes will be replaced. Use the existing theme folder name to update it.', 'github-theme-auto-deploy' ); ?></p>
				</div>
			</div>
			<p class="ghad-help"><?php echo $is_plugin ? esc_html__( 'The selected folder must contain a top-level PHP file with a WordPress Plugin Name header.', 'github-theme-auto-deploy' ) : esc_html__( 'The selected folder must contain style.css and index.php or templates/index.html.', 'github-theme-auto-deploy' ); ?></p>

			<div class="ghad-target-result">
				<strong><?php echo esc_html( sprintf( __( 'Latest %s activity', 'github-theme-auto-deploy' ), $target_lower ) ); ?>:</strong> <?php echo esc_html( $target_status['last_message'] ); ?>
				<?php if ( ! empty( $target_status['last_error'] ) ) : ?><p class="ghad-activity-error"><strong><?php esc_html_e( 'Needs attention:', 'github-theme-auto-deploy' ); ?></strong> <?php echo esc_html( $target_status['last_error'] ); ?></p><?php endif; ?>
			</div>
		</section>
		<?php
	}

	private static function github_token( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::target_settings( self::settings(), 'theme' );
		}
		$constant_name = ! empty( $settings['token_constant'] ) ? $settings['token_constant'] : 'GHAD_GITHUB_TOKEN';
		if ( defined( $constant_name ) ) {
			$constant_token = constant( $constant_name );
			if ( is_string( $constant_token ) && '' !== trim( $constant_token ) ) {
				return trim( $constant_token );
			}
		}
		return isset( $settings['github_token'] ) && is_string( $settings['github_token'] ) ? trim( $settings['github_token'] ) : '';
	}

	private static function token_source_label( $settings ) {
		$constant_name = ! empty( $settings['token_constant'] ) ? $settings['token_constant'] : 'GHAD_GITHUB_TOKEN';
		if ( defined( $constant_name ) ) {
			$constant_token = constant( $constant_name );
			if ( is_string( $constant_token ) && '' !== trim( $constant_token ) ) {
				return __( 'Using wp-config.php constant', 'github-theme-auto-deploy' );
			}
		}
		if ( ! empty( $settings['github_token'] ) ) {
			return __( 'Using saved plugin token', 'github-theme-auto-deploy' );
		}
		return __( 'No token — public repositories only', 'github-theme-auto-deploy' );
	}

	private static function format_time( $timestamp ) {
		$timestamp = (int) $timestamp;
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'github-theme-auto-deploy' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'github-theme-auto-deploy' ) );
		}
		check_admin_referer( 'ghad_save_settings' );

		$old_settings = self::settings();
		$theme_input  = self::read_target_submission( 'theme', $old_settings );
		if ( is_wp_error( $theme_input ) ) {
			self::redirect_with_notice( $theme_input->get_error_code() );
		}
		$plugin_input = self::read_target_submission( 'plugin', $old_settings );
		if ( is_wp_error( $plugin_input ) ) {
			self::redirect_with_notice( $plugin_input->get_error_code() );
		}
		$interval = absint( self::posted_text( 'ghad_interval_minutes' ) );
		if ( ! in_array( $interval, array( 5, 10, 15, 30, 60 ), true ) ) {
			self::redirect_with_notice( 'bad_interval' );
		}

		$new_settings = $old_settings;
		$new_settings['repo_url']            = $theme_input['repo_url'];
		$new_settings['github_token']        = $theme_input['github_token'];
		$new_settings['branch']              = $theme_input['branch'];
		$new_settings['repo_subdir']         = $theme_input['repo_subdir'];
		$new_settings['theme_slug']          = $theme_input['slug'];
		$new_settings['auto_enabled']        = $theme_input['enabled'] ? 1 : 0;
		$new_settings['plugin_repo_url']     = $plugin_input['repo_url'];
		$new_settings['plugin_github_token'] = $plugin_input['github_token'];
		$new_settings['plugin_branch']       = $plugin_input['branch'];
		$new_settings['plugin_repo_subdir']  = $plugin_input['repo_subdir'];
		$new_settings['plugin_slug']         = $plugin_input['slug'];
		$new_settings['plugin_enabled']      = $plugin_input['enabled'] ? 1 : 0;
		$new_settings['interval_minutes']    = $interval;

		$status = self::status();
		foreach ( array( 'theme', 'plugin' ) as $type ) {
			$old_target = self::target_settings( $old_settings, $type );
			$new_target = 'theme' === $type ? $theme_input : $plugin_input;
			if ( (string) $old_target['repo_url'] !== (string) $new_target['repo_url'] || (string) $old_target['branch'] !== (string) $new_target['branch'] || (string) $old_target['repo_subdir'] !== (string) $new_target['repo_subdir'] || (string) $old_target['slug'] !== (string) $new_target['slug'] ) {
				$status[ $type ] = self::default_target_status();
				$status[ $type ]['last_message'] = __( 'Settings saved. Waiting for the next automatic check.', 'github-theme-auto-deploy' );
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
		$prefix    = $is_plugin ? 'ghad_plugin_' : 'ghad_';
		$repo_key  = $prefix . 'repo_url';
		$branch_key = $prefix . 'branch';
		$subdir_key = $prefix . 'repo_subdir';
		$slug_key  = $is_plugin ? 'ghad_plugin_slug' : 'ghad_theme_slug';
		$token_key = $prefix . 'github_token';
		$clear_key = $prefix . 'clear_token';
		$enabled_key = $is_plugin ? 'ghad_plugin_enabled' : 'ghad_auto_enabled';
		$kind = $is_plugin ? 'plugin' : 'theme';

		$repo_input = self::posted_text( $repo_key );
		$repo = '' === $repo_input ? false : self::parse_github_repo( $repo_input );
		$enabled = self::posted_checkbox( $enabled_key );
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
		);
	}

	private static function redirect_with_notice( $notice ) {
		$url = add_query_arg(
			array(
				'page'        => self::ADMIN_PAGE,
				'ghad_notice' => $notice,
			),
			admin_url( 'tools.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private static function sync_schedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		self::ensure_schedule();
	}

	public static function ensure_schedule() {
		$settings = self::settings();
		if ( ! self::any_target_enabled( $settings ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		$interval = absint( $settings['interval_minutes'] );
		if ( ! in_array( $interval, array( 5, 10, 15, 30, 60 ), true ) ) {
			$interval = 5;
		}
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'ghad_' . $interval . '_minutes', self::CRON_HOOK );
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
		} finally {
			delete_option( self::LOCK_KEY );
		}
	}

	private static function run_target_check( $type, $target ) {
		$target_status                 = self::status()[ $type ];
		$target_status['last_checked'] = time();
		self::store_target_status( $type, $target_status );

		$repo = self::parse_github_repo( $target['repo_url'] );
		if ( ! $repo || ! self::valid_branch( $target['branch'] ) ) {
			self::record_target_error( $type, __( 'The saved repository URL or branch is invalid.', 'github-theme-auto-deploy' ) );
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
			$target_status['last_message'] = sprintf( __( 'No new commits on %s.', 'github-theme-auto-deploy' ), $target['branch'] );
			self::store_target_status( $type, $target_status );
			return;
		}

		$result = self::deploy_commit( $type, $target, $repo, $sha );
		if ( is_wp_error( $result ) ) {
			self::record_target_error( $type, $result->get_error_message() );
			return;
		}

		$target_status['last_deploy_time']  = time();
		$target_status['last_deployed_sha'] = $sha;
		$target_status['last_config_hash']  = $config_hash;
		$target_status['last_error']        = '';
		$target_status['last_message']      = sprintf( __( 'Automatically deployed commit %s.', 'github-theme-auto-deploy' ), substr( $sha, 0, 12 ) );
		if ( ! empty( $result['cleanup_warning'] ) ) {
			$target_status['last_message'] .= ' ' . __( 'The previous hidden backup could not be removed.', 'github-theme-auto-deploy' );
		}
		self::store_target_status( $type, $target_status );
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

	private static function record_target_error( $type, $message ) {
		$status                 = self::status()[ $type ];
		$status['last_error']   = substr( wp_strip_all_tags( (string) $message ), 0, 600 );
		$status['last_message'] = __( 'Automatic deployment did not complete.', 'github-theme-auto-deploy' );
		self::store_target_status( $type, $status );
	}

	private static function fetch_latest_commit( $repo, $branch, $token = '' ) {
		$api_url = 'https://api.github.com/repos/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/commits';
		$api_url = add_query_arg( array( 'sha' => $branch, 'per_page' => 1 ), $api_url );
		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'User-Agent'           => 'WordPress-GitHub-Theme-Auto-Deploy/' . self::VERSION,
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
			return new WP_Error( 'ghad_github_request', 'GitHub API request failed: ' . $response->get_error_message() );
		}
		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $http_code ) {
			return new WP_Error( 'ghad_github_http', sprintf( 'GitHub returned HTTP %d. Check the repository URL, branch, token permissions, and GitHub API rate limit.', $http_code ) );
		}
		$commits = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $commits ) || empty( $commits[0]['sha'] ) || ! preg_match( '/^[a-f0-9]{40}$/i', $commits[0]['sha'] ) ) {
			return new WP_Error( 'ghad_github_response', 'GitHub did not return a valid commit for the selected branch.' );
		}
		return strtolower( $commits[0]['sha'] );
	}

	private static function download_github_archive( $repo, $sha, $token = '' ) {
		if ( '' === $token ) {
			$zip_url = 'https://codeload.github.com/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/zip/' . rawurlencode( $sha );
			return download_url( $zip_url, 120 );
		}

		$api_url = 'https://api.github.com/repos/' . rawurlencode( $repo['owner'] ) . '/' . rawurlencode( $repo['repo'] ) . '/zipball/' . rawurlencode( $sha );
		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'Authorization'        => 'Bearer ' . $token,
			'User-Agent'           => 'WordPress-GitHub-Theme-Auto-Deploy/' . self::VERSION,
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
			return new WP_Error( 'ghad_private_archive', 'GitHub could not prepare the private repository archive: ' . $response->get_error_message() );
		}
		$http_code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $http_code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return new WP_Error( 'ghad_private_archive', sprintf( 'GitHub returned HTTP %d for the archive. Verify the token has access to this repository and Contents: Read-only permission.', $http_code ) );
		}
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( ! is_string( $location ) || '' === $location ) {
			return new WP_Error( 'ghad_private_archive', 'GitHub did not provide a repository archive download location.' );
		}
		$location_parts = wp_parse_url( $location );
		if ( ! is_array( $location_parts ) || empty( $location_parts['scheme'] ) || 'https' !== strtolower( $location_parts['scheme'] ) || empty( $location_parts['host'] ) || 'codeload.github.com' !== strtolower( $location_parts['host'] ) || isset( $location_parts['user'] ) || isset( $location_parts['pass'] ) || isset( $location_parts['port'] ) || isset( $location_parts['fragment'] ) ) {
			return new WP_Error( 'ghad_private_archive', 'GitHub returned an unexpected archive host; the download was blocked.' );
		}
		return download_url( $location, 120 );
	}

	private static function deploy_commit( $type, $settings, $repo, $sha ) {
		$token    = self::github_token( $settings );
		$zip_file = self::download_github_archive( $repo, $sha, $token );
		if ( is_wp_error( $zip_file ) ) {
			return new WP_Error( 'ghad_download', 'Could not download the GitHub source archive: ' . $zip_file->get_error_message() );
		}

		$zip_size = @filesize( $zip_file );
		if ( false === $zip_size || $zip_size <= 0 || $zip_size > self::MAX_ZIP_BYTES ) {
			@unlink( $zip_file );
			return new WP_Error( 'ghad_zip_size', 'The GitHub archive is empty or exceeds the 100 MB download limit.' );
		}

		$temp_file = wp_tempnam( 'ghad-theme-deploy' );
		if ( ! $temp_file ) {
			@unlink( $zip_file );
			return new WP_Error( 'ghad_temp', 'Could not create a temporary working directory.' );
		}
		@unlink( $temp_file );
		$work_dir = $temp_file . '-work';
		if ( ! wp_mkdir_p( $work_dir ) ) {
			@unlink( $zip_file );
			return new WP_Error( 'ghad_temp', 'Could not create a temporary working directory.' );
		}

		try {
			$zip_validation = self::validate_zip_archive( $zip_file );
			if ( is_wp_error( $zip_validation ) ) {
				return $zip_validation;
			}

			$extract_dir = trailingslashit( $work_dir ) . 'extract';
			if ( ! wp_mkdir_p( $extract_dir ) ) {
				return new WP_Error( 'ghad_extract', 'Could not create the archive extraction directory.' );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$unzip_result = unzip_file( $zip_file, $extract_dir );
			if ( is_wp_error( $unzip_result ) ) {
				return new WP_Error( 'ghad_unzip', 'Could not unpack the GitHub archive: ' . $unzip_result->get_error_message() );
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

	private static function validate_zip_archive( $zip_file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			// WordPress may use its bundled PclZip fallback. unzip_file() still handles extraction.
			return true;
		}
		$zip = new ZipArchive();
		$opened = $zip->open( $zip_file );
		if ( true !== $opened ) {
			return new WP_Error( 'ghad_invalid_zip', 'The downloaded GitHub archive is not a valid ZIP file.' );
		}
		if ( $zip->numFiles > self::MAX_TREE_FILES ) {
			$zip->close();
			return new WP_Error( 'ghad_zip_entries', 'The archive contains too many files.' );
		}
		$total_size = 0;
		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$name = $zip->getNameIndex( $index );
			if ( ! is_string( $name ) || '' === $name ) {
				$zip->close();
				return new WP_Error( 'ghad_zip_path', 'The archive contains an invalid file path.' );
			}
			$name = str_replace( '\\', '/', $name );
			if ( '/' === substr( $name, 0, 1 ) || preg_match( '/^[A-Za-z]:/', $name ) || preg_match( '/[\x00-\x1F]/', $name ) ) {
				$zip->close();
				return new WP_Error( 'ghad_zip_path', 'The archive contains an unsafe file path.' );
			}
			foreach ( explode( '/', rtrim( $name, '/' ) ) as $component ) {
				if ( '..' === $component || '.' === $component ) {
					$zip->close();
					return new WP_Error( 'ghad_zip_path', 'The archive contains a path traversal entry.' );
				}
			}
			$stats = $zip->statIndex( $index );
			if ( is_array( $stats ) && isset( $stats['size'] ) ) {
				$total_size += (int) $stats['size'];
				if ( $total_size > self::MAX_TREE_BYTES ) {
					$zip->close();
					return new WP_Error( 'ghad_zip_expansion', 'The expanded archive exceeds the 250 MB limit.' );
				}
			}
			if ( method_exists( $zip, 'getExternalAttributesIndex' ) ) {
				$operating_system = 0;
				$attributes       = 0;
				if ( $zip->getExternalAttributesIndex( $index, $operating_system, $attributes ) && defined( 'ZipArchive::OPSYS_UNIX' ) && ZipArchive::OPSYS_UNIX === $operating_system ) {
					$mode = ( $attributes >> 16 ) & 0170000;
					if ( 0120000 === $mode ) {
						$zip->close();
						return new WP_Error( 'ghad_zip_symlink', 'The archive contains a symbolic link, which is not allowed.' );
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
			return new WP_Error( 'ghad_archive_root', 'Could not read the extracted GitHub archive.' );
		}
		$directories = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = trailingslashit( $extract_dir ) . $entry;
			if ( is_link( $path ) ) {
				return new WP_Error( 'ghad_archive_root', 'The archive contains an unexpected symbolic link.' );
			}
			if ( is_dir( $path ) ) {
				$directories[] = $path;
			} else {
				return new WP_Error( 'ghad_archive_root', 'The archive does not have the expected GitHub folder structure.' );
			}
		}
		if ( 1 !== count( $directories ) ) {
			return new WP_Error( 'ghad_archive_root', 'The archive does not contain exactly one repository folder.' );
		}
		return $directories[0];
	}

	private static function resolve_source_folder( $archive_root, $subdir ) {
		$root_real = realpath( $archive_root );
		if ( false === $root_real ) {
			return new WP_Error( 'ghad_source', 'Could not locate the repository folder in the archive.' );
		}
		$current = $root_real;
		if ( '' !== $subdir ) {
			foreach ( explode( '/', $subdir ) as $component ) {
				$current = trailingslashit( $current ) . $component;
				if ( is_link( $current ) ) {
					return new WP_Error( 'ghad_source_link', 'The selected source folder contains a symbolic link.' );
				}
				if ( ! is_dir( $current ) ) {
					return new WP_Error( 'ghad_source_missing', 'The configured source subdirectory was not found in the selected branch.' );
				}
			}
		}
		$source_real = realpath( $current );
		if ( false === $source_real ) {
			return new WP_Error( 'ghad_source', 'Could not resolve the selected source folder.' );
		}
		$normalized_root   = trailingslashit( wp_normalize_path( $root_real ) );
		$normalized_source = wp_normalize_path( $source_real );
		if ( $normalized_source !== rtrim( $normalized_root, '/' ) && 0 !== strpos( $normalized_source, $normalized_root ) ) {
			return new WP_Error( 'ghad_source_escape', 'The selected source folder resolves outside the repository archive.' );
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
					return new WP_Error( 'ghad_tree_entries', 'The selected source folder contains too many files.' );
				}
				if ( $item->isLink() ) {
					return new WP_Error( 'ghad_tree_symlink', 'The selected source contains a symbolic link, which is not allowed.' );
				}
				if ( ! $item->isDir() ) {
					if ( ! $item->isFile() ) {
						return new WP_Error( 'ghad_tree_type', 'The selected source contains an unsupported file type.' );
					}
					$bytes += (int) $item->getSize();
					if ( $bytes > self::MAX_TREE_BYTES ) {
						return new WP_Error( 'ghad_tree_size', 'The selected source folder expands beyond the 250 MB limit.' );
					}
				}
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'ghad_tree_scan', 'Could not safely inspect the selected source folder.' );
		}
		return true;
	}

	private static function validate_target_folder( $folder, $type ) {
		return 'plugin' === $type ? self::validate_plugin_folder( $folder ) : self::validate_theme_folder( $folder );
	}

	private static function validate_theme_folder( $folder ) {
		$style = trailingslashit( $folder ) . 'style.css';
		if ( ! is_file( $style ) || is_link( $style ) || @filesize( $style ) > 1048576 ) {
			return new WP_Error( 'ghad_not_theme', 'The selected folder is not a valid WordPress theme: style.css is missing or too large.' );
		}
		$header = @file_get_contents( $style, false, null, 0, 65536 );
		if ( ! is_string( $header ) || ! preg_match( '/^[ \t\/*#@]*Theme Name\s*:/mi', $header ) ) {
			return new WP_Error( 'ghad_theme_header', 'The theme style.css must include a WordPress Theme Name header.' );
		}
		$classic_index = trailingslashit( $folder ) . 'index.php';
		$block_index   = trailingslashit( $folder ) . 'templates/index.html';
		if ( ( ! is_file( $classic_index ) || is_link( $classic_index ) ) && ( ! is_file( $block_index ) || is_link( $block_index ) ) ) {
			return new WP_Error( 'ghad_theme_index', 'The theme must contain index.php or templates/index.html.' );
		}
		return true;
	}

	private static function validate_plugin_folder( $folder ) {
		$entries = @scandir( $folder );
		if ( ! is_array( $entries ) ) {
			return new WP_Error( 'ghad_plugin_folder', 'Could not read the selected plugin folder.' );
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
		return new WP_Error( 'ghad_plugin_header', 'The plugin folder must contain a top-level PHP file with a WordPress Plugin Name header.' );
	}

	private static function install_target_folder( $source, $type, $slug ) {
		if ( ! in_array( $type, array( 'theme', 'plugin' ), true ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,49}$/', $slug ) ) {
			return new WP_Error( 'ghad_slug', 'The destination folder name is invalid.' );
		}
		$target_label = 'plugin' === $type ? 'plugin' : 'theme';
		if ( 'theme' === $type ) {
			$root = get_theme_root();
		} else {
			$root = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : trailingslashit( WP_CONTENT_DIR ) . 'plugins';
		}
		if ( ! is_string( $root ) || '' === $root || ! is_dir( $root ) ) {
			return new WP_Error( 'ghad_target_root', 'The WordPress ' . $target_label . ' directory could not be found.' );
		}
		$root = realpath( $root );
		if ( false === $root || ! is_writable( $root ) ) {
			return new WP_Error( 'ghad_target_permissions', 'The WordPress ' . $target_label . ' directory is not writable by PHP. Unattended deployment requires direct write permission.' );
		}

		$target = trailingslashit( $root ) . $slug;
		if ( 'plugin' === $type ) {
			$controller_dir = realpath( dirname( __FILE__ ) );
			if ( false !== $controller_dir && wp_normalize_path( $controller_dir ) === wp_normalize_path( $target ) ) {
				return new WP_Error( 'ghad_controller_target', 'The auto-deployer cannot replace its own plugin folder.' );
			}
		}
		$backup = trailingslashit( $root ) . '.ghad-' . $type . '-' . $slug . '-backup';
		$stage  = trailingslashit( $root ) . '.ghad-' . $type . '-' . $slug . '-stage-' . wp_generate_password( 10, false, false );

		if ( is_link( $target ) ) {
			return new WP_Error( 'ghad_target_link', 'The destination folder is a symbolic link; deployment stopped for safety.' );
		}
		if ( ( file_exists( $target ) && ! is_dir( $target ) ) || is_link( $backup ) ) {
			return new WP_Error( 'ghad_target_type', 'The destination or backup path is not a normal directory.' );
		}

		// Recover a previous interrupted replacement before starting another deployment.
		if ( ! file_exists( $target ) && is_dir( $backup ) ) {
			if ( ! @rename( $backup, $target ) ) {
				return new WP_Error( 'ghad_recovery', 'A previous hidden backup could not be restored. Check write permissions for the destination directory.' );
			}
		}
		if ( file_exists( $backup ) && ! self::remove_path( $backup ) ) {
			return new WP_Error( 'ghad_backup_cleanup', 'Could not clear a previous hidden deployment backup.' );
		}
		if ( file_exists( $stage ) || is_link( $stage ) ) {
			if ( ! self::remove_path( $stage ) ) {
				return new WP_Error( 'ghad_stage_cleanup', 'Could not clear a temporary deployment folder.' );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$copy_result = copy_dir( $source, $stage );
		if ( is_wp_error( $copy_result ) ) {
			self::remove_path( $stage );
			return new WP_Error( 'ghad_stage_copy', 'Could not copy the ' . $target_label . ' into staging: ' . $copy_result->get_error_message() );
		}
		if ( false === $copy_result ) {
			self::remove_path( $stage );
			return new WP_Error( 'ghad_stage_copy', 'Could not copy the ' . $target_label . ' into a staging folder.' );
		}
		$stage_check = self::validate_target_folder( $stage, $type );
		if ( is_wp_error( $stage_check ) ) {
			self::remove_path( $stage );
			return $stage_check;
		}

		$had_target = file_exists( $target );
		if ( $had_target && ! @rename( $target, $backup ) ) {
			self::remove_path( $stage );
			return new WP_Error( 'ghad_target_backup', 'Could not move the existing ' . $target_label . ' aside. Check write permissions and ownership.' );
		}
		if ( ! @rename( $stage, $target ) ) {
			if ( $had_target ) {
				@rename( $backup, $target );
			}
			self::remove_path( $stage );
			return new WP_Error( 'ghad_target_install', 'Could not move the staged ' . $target_label . ' into place. The previous version was restored where possible.' );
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

GHAD_GitHub_Theme_Auto_Deploy::init();
register_activation_hook( __FILE__, array( 'GHAD_GitHub_Theme_Auto_Deploy', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'GHAD_GitHub_Theme_Auto_Deploy', 'deactivate' ) );
