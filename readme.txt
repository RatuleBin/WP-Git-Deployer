=== WP Git Deployer ===
Contributors: siteadministrator
Tags: github, deployment, theme, plugin, cron
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically deploy one WordPress theme and one plugin from GitHub. Configure either target or both, independently.

== Description ==

Configure a GitHub repository and branch for a theme, a plugin, or both. Each target has its own source, destination, and optional private-repository token. The plugin checks enabled branches on a shared schedule and deploys changed commits without a manual deploy click.

== Installation ==

1. Upload wp-git-deployer.zip through Plugins > Add New Plugin > Upload Plugin.
2. Activate or replace the previous version.
3. Open Tools > WP Git Deployer, or click Configure beside the plugin.
4. Set up the Theme target, Plugin target, or both. Enable the target(s), optionally enable auto-activation, choose an interval, and save.

== Private repositories ==

Create a fine-grained personal access token limited to the repository with Contents: Read-only permission. Set `WP_GIT_DEPLOYER_GITHUB_TOKEN` in wp-config.php for the theme repository and/or `WP_GIT_DEPLOYER_PLUGIN_GITHUB_TOKEN` for the plugin repository. Tokens may also be entered in their respective password fields; saved tokens are stored in the WordPress options database and are not displayed again. A wp-config.php constant takes precedence.

== Validation ==

* Theme source: style.css with a Theme Name header, plus index.php or templates/index.html.
* Plugin source: a top-level PHP file with a Plugin Name header.

== Important ==

* Each destination folder is replaced by the GitHub source. Local-only files and edits are removed.
* PHP must be able to write directly to the relevant wp-content/themes and/or wp-content/plugins directory for unattended deployments.
* The auto-deployer refuses to replace its own plugin folder.
* Themes and plugins can execute PHP. Only use repositories and branches you trust.
* WordPress-Cron may run late on quiet sites. Configure a real server cron to call wp-cron.php at the selected interval for reliable timing (every 5 seconds if you choose the 5-second check).

== Changelog ==

= 2.0.0 =
* Added a separate plugin deployment target alongside the existing theme target.
* Added independent repository, branch, source path, destination, and token settings for each target.
* Preserved existing theme settings when upgrading from 1.x.
* Added per-target deployment status and a shared automatic schedule.

= 1.2.0 =
* Improved the admin setup screen.

= 1.1.0 =
* Added fine-grained token support for private GitHub repositories.

= 1.0.0 =
* Initial release.
