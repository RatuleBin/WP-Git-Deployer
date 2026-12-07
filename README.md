# WP Git Deployer for WordPress

One plugin can automatically deploy **one WordPress theme and one WordPress plugin** from GitHub. Configure separate repositories, branches, source folders, destination folders, and private-repo tokens for each target. You can enable the theme, the plugin, or both at the same time.

The plugin polls GitHub on a WordPress scheduled task. When a branch commit changes, it downloads and validates that target, stages the files, and replaces the configured destination folder. There is no manual deploy click after setup.

## Install and configure

1. In WordPress, open **Plugins → Add New Plugin → Upload Plugin** and upload `wp-git-deployer.zip`.
2. Activate or replace the earlier version of the plugin.
3. Open **Tools → WP Git Deployer**, or use the **Configure** link beside the plugin in the Plugins list.
4. Fill in the Theme and/or Plugin card. Each target has its own GitHub URL, branch, optional source subfolder, destination folder, and token.
5. Check **Automatically deploy this theme/plugin** for each target you want enabled. Optionally also check **Automatically activate this theme/plugin after deployment** to switch to the theme or activate the plugin right after its files are installed.
6. Choose the shared check interval and save once.

A theme can live at the repository root or in a subfolder. A plugin source folder must contain a top-level PHP file with a WordPress `Plugin Name:` header. Leaving a destination folder blank uses the repository name.

## Private repositories

Create a **fine-grained personal access token** restricted to the specific repository with **Contents: Read-only** permission. No write permission is needed. Each target can have its own token.

For stronger protection, define the matching constant in `wp-config.php`:

```php
define( 'WP_GIT_DEPLOYER_GITHUB_TOKEN', 'token_for_the_theme_repo' );
define( 'WP_GIT_DEPLOYER_PLUGIN_GITHUB_TOKEN', 'token_for_the_plugin_repo' );
```

Or enter a token in that target's password field. Tokens entered in the plugin are stored in the WordPress options database and are never shown again; the `wp-config.php` constant takes precedence. Leave a token field blank to keep its saved token, or use **Remove this saved token** to clear it. Never put a token in a repository URL or commit it to GitHub.

## Requirements and behavior

- WordPress 6.0+ and PHP 7.4+.
- For themes, the selected source folder must include `style.css` with a `Theme Name:` header and either `index.php` or `templates/index.html`.
- For plugins, the selected source folder must include a top-level PHP file with a `Plugin Name:` header.
- PHP must be able to write directly to `wp-content/themes` and/or `wp-content/plugins` for the targets you enable. Unattended cron deployments cannot prompt for FTP credentials.
- Each destination folder is mirrored from GitHub. Destination-only files and local edits are removed when that target is replaced.
- The auto-deployer refuses to replace its own plugin folder.
- Downloaded archives are limited to 100 MB compressed, 250 MB expanded, and 20,000 entries.
- Polling uses WordPress-Cron. On a quiet site a check may run late. For reliable timing, configure a server cron to call `wp-cron.php` at least as often as the selected interval. A real cron is required if `DISABLE_WP_CRON` is enabled.
- The shared interval can be every 5 seconds, 30 seconds, 1 minute, or 5, 10, 15, 30, or 60 minutes. A true every-5-seconds check needs a server cron calling `wp-cron.php` every 5 seconds (WordPress-Cron only runs on site visits). GitHub API rate limits apply (higher when authenticated), so frequent checks use quota quickly.

## Security

Themes and plugins can execute PHP with the privileges of your site. Only configure repositories and branches you trust. Tokens should be limited to one repository and read-only contents permission. A token saved in plugin settings is stored in the WordPress database; `wp-config.php` constants are preferable. The plugin only accepts `https://github.com/owner/repository` URLs, validates GitHub archive redirects, rejects unsafe archive paths and symbolic links, validates each target type, and confines installation to the selected themes/plugins folder.

## Files

- `wp-git-deployer.php` — plugin implementation and admin screen.
- `assets/admin.css` and `assets/admin.js` — responsive admin styling, token visibility control, and required-field behavior.
- `uninstall.php` — removes settings and scheduled checks when uninstalled; deployed themes/plugins are intentionally left intact.
- `readme.txt` — WordPress plugin directory-style readme.
