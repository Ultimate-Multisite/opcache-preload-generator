# OPcache Preload Generator

[![Download Plugin Now](https://img.shields.io/github/v/release/Ultimate-Multisite/opcache-preload-generator?style=for-the-badge&label=Download+Plugin+Now&color=0073aa)](https://github.com/Ultimate-Multisite/opcache-preload-generator/releases/latest/download/opcache-preload-generator.zip) &nbsp; Upload the zip to WordPress like any other plugin

> ⚠️ **Advanced Users Only** - This plugin is intended for system administrators and developers. It requires server-level access to modify `php.ini` and restart PHP processes.
>
> 🚫 **Not for Shared Hosting** - OPcache preloading requires dedicated server access. This will **NOT work** on shared hosting environments where you don't have control over the PHP configuration.

A WordPress plugin that generates OPcache preload files based on runtime statistics with safety analysis.

## Description

OPcache Preload Generator analyzes your WordPress site's OPcache usage patterns and creates optimized preload files for PHP's OPcache preloading feature (PHP 7.4+).

The plugin automatically identifies which PHP files are most frequently accessed and would benefit most from preloading, while filtering out files that could cause issues.

**You should use this plugin if:**
- You manage your own server (VPS, dedicated, or cloud instance)
- You have SSH/root access to modify `php.ini`
- You can restart PHP-FPM or your web server
- You understand the implications of PHP preloading

**Do NOT use this plugin if:**
- You're on shared hosting (SiteGround, Bluehost, GoDaddy, etc.)
- You cannot access or modify `php.ini`
- You cannot restart your web server
- You're not comfortable with server administration

## Features

- **Automatic File Detection** - Uses OPcache statistics to identify hot files
- **Smart Reference Algorithm** - Uses WordPress core files as reference points for threshold calculation
- **Safety Analysis** - Leaves out files that would change how the site behaves if they are preloaded
- **Testing Before Use** - WP-CLI starts PHP with the new file and compares pages before saving it
- **Bedrock and Release Directories** - Covers plugins and Composer packages outside of the WordPress directory
- **Interactive Threshold Slider** - Visual control over how many files to include
- **Context-Aware UI** - Different workflows for new users, file generated, and active states
- **File Preview** - See which files will be included before generating

## Requirements

- PHP 7.4 or higher
- WordPress 5.3 or higher
- OPcache extension enabled
- Server access to configure php.ini

## Installation

1. Upload the plugin files to `/wp-content/plugins/opcache-preload-generator/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **Settings → OPcache Preload** (Network Admin for multisite)

## Usage

### For New Users (No Preload File)

1. Click **"Advanced Options"** to expand settings
2. Adjust the **Hit Threshold** slider:
   - Lower % = more files, higher cutoff
   - Higher % = fewer files, lower cutoff
3. Review the **Candidate Files Preview**
4. Click **"Generate Preload File"**

### After Generating

1. Copy the PHP configuration shown
2. Add to your `php.ini`:
   ```ini
   opcache.preload=/path/to/wordpress/preload.php
   opcache.preload_user=www-data
   ```
3. Restart PHP-FPM or your web server

### With WP-CLI (Recommended)

```bash
wp opcache-preload generate                   # select, test and save
wp opcache-preload generate --threshold=0.01  # include nearly every cached file
wp opcache-preload verify                     # test the saved file again
wp opcache-preload debug-file <file>          # show why a file is left out
```

`generate` and `verify` start separate PHP processes with the preload file. They check that PHP starts and that pages have the same status and HTML tags as without it. If not, `generate` keeps the old file. The admin page can't run these tests, so run `verify` after you generate a file there.

By default they test the home page, or the home pages of up to 20 sites on multisite. Use `--urls` to test the pages that matter to you. Each test loads the page for real, with the live database.

### Deploying New Code

Preloaded code stays in memory until PHP restarts. If other code loads a second copy of the same functions, PHP stops with a "Cannot redeclare" error. So **restart PHP-FPM at the same moment as you change the code**, not some time later.

If each deploy goes to a new directory and then switches a symlink, requests between the switch and the restart fail. Stop PHP-FPM before the switch, or start a new pool for the new release. Use `--root` with the symlink so that the preload file follows it:

```bash
wp opcache-preload generate --output=/srv/www/example.com/shared/preload.php --root=/srv/www/example.com/current
```

Files that no longer exist are skipped, but run `verify` for every release before it goes live.

### Regenerating

Use **"Regenerate Preload File"** to update the preload file with current OPcache statistics. Recommended periodically or after major updates.

## How It Works

1. **Reference File Detection**: Finds a WordPress core file (l10n.php, option.php, etc.) that's loaded on every request
2. **Threshold Calculation**: `reference_hits × threshold_percentage = cutoff_hits`
3. **File Selection**: Includes all files with `hits >= cutoff_hits`
4. **Safety Filtering**: Leaves out files that are not safe to preload (see [Safety Analysis](#safety-analysis))
5. **Preload Generation**: Creates a `preload.php` file that compiles the files with `opcache_compile_file()`, without running them
6. **Testing** (WP-CLI): Starts PHP with the file and compares pages

## Project Structure

```
opcache-preload-generator/
├── opcache-preload-generator.php    # Plugin entry point
├── inc/
│   ├── class-plugin.php           # Main plugin class
│   ├── class-opcache-analyzer.php # OPcache statistics analysis
│   ├── class-preload-generator.php # Preload file generation
│   ├── class-file-safety-analyzer.php  # List of known unsafe files
│   ├── class-preload-selector.php # Decides which files are safe
│   ├── class-preload-verifier.php # Tests a preload file in separate PHP processes
│   ├── class-admin-page.php       # Admin UI
│   ├── class-ajax-handler.php     # AJAX endpoints
│   └── ...
├── views/                         # Admin templates
├── assets/                        # CSS and JS
└── tests/                         # PHPUnit tests
```

## Development

### Setup

```bash
composer install
npm install
```

### Running Tests

```bash
vendor/bin/phpunit
```

### Code Standards

```bash
vendor/bin/phpcs
vendor/bin/phpcbf  # Auto-fix
```

## Safety Analysis

A preloaded class or function exists on every request and every site, before any WordPress code runs. The plugin leaves out files where that makes a difference:

- **Existence checks** - Some code on the site checks for the class or function with `class_exists()`, `function_exists()` or similar. Preloading would change the answer. Core files that are loaded before every such check can still be preloaded.
- **Copies** - Another plugin has its own version of the same class.
- **Classes with other code** - The file declares a class and also runs code. PHP never includes the file of a preloaded class, so that code would not run.
- **Missing parents** - The class extends or uses something that is not preloaded.
- **Known unsafe files** - A list of WordPress core files and paths.

The plugin reads all PHP files of the site for this, so it can take a few minutes on a large network. It can't see checks with a name that is built at runtime, such as `class_exists($name)`. Leave out files with `--exclude` if you find such a case.

## FAQ

**Why don't I see more files when lowering the threshold?**

If all your cached files have high hit counts, lowering the threshold won't show more files. The cutoff is relative to the reference file's hit count.

**Why does the reference file hit count keep increasing?**

The reference file's hit count grows as the OPcache warms up. This is normal and expected.

**How much faster is it?**

Expect a few percent less CPU time per request, not more, because OPcache already does most of the work. Measure it on your own site. It uses more OPcache memory and makes PHP start a few seconds later.

**Is preloading right for my site?**

Best for production sites with stable code. Changes to preloaded files require a PHP-FPM restart.

## License

GPLv3 or later. See [LICENSE](https://www.gnu.org/licenses/gpl-3.0.html).

## Credits

Created by [David Stone](https://multisiteultimate.com) - Multisite Ultimate
