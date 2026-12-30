=== OPcache Preload Generator ===
Contributors: superdav42
Tags: opcache, preload, performance, optimization, php
Requires at least: 5.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Generate OPcache preload files based on runtime statistics with safety analysis.

== Description ==

OPcache Preload Generator helps you create optimized preload files for PHP's OPcache preloading feature (PHP 7.4+). The plugin analyzes your site's OPcache statistics to identify which files are most frequently accessed and would benefit most from preloading.

= Features =

* **OPcache Statistics Analysis** - View which files are cached and their hit counts
* **Smart File Suggestions** - Automatically suggests the most beneficial files for preloading
* **Safety Analysis** - Leaves out files that would change how the site behaves if they are preloaded
* **Testing Before Use** - WP-CLI starts PHP with the new file and compares pages before saving it
* **Preload File Generation** - Creates a ready-to-use preload.php file
* **Educational Content** - Learn how preloading works and best practices

= Requirements =

* PHP 7.4 or higher
* OPcache extension enabled
* Server access to configure php.ini

= How It Works =

1. The plugin monitors which PHP files are loaded and cached by OPcache
2. It ranks files by their hit count (how often they're used)
3. Files are analyzed for safety issues before being added to the preload list
4. A preload.php file is generated that can be configured in php.ini

= Safety Analysis =

A preloaded class or function exists on every request and every site, before any WordPress code runs. The plugin leaves out files where that makes a difference:

* **Existence checks** - Other code checks for the class or function, for example with class_exists()
* **Copies** - Another plugin has its own version of the same class
* **Classes with other code** - The file declares a class and also runs code, which would be skipped
* **Missing parents** - The class extends or uses something that is not preloaded
* **Known unsafe files** - A list of WordPress core files and paths

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/opcache-preload-generator/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to Settings > OPcache Preload to configure

== Configuration ==

After generating your preload.php file, add this to your php.ini:

`opcache.preload=/path/to/wordpress/preload.php`
`opcache.preload_user=www-data`

Test the file first with `wp opcache-preload verify`. An error in it stops PHP from starting.

Replace `/path/to/wordpress/` with your actual WordPress root path and `www-data` with your web server user.

== Frequently Asked Questions ==

= What is OPcache preloading? =

OPcache preloading is a PHP 7.4+ feature that loads specified PHP files into memory when PHP starts, making them instantly available for all requests without needing to compile them.

= Is preloading right for my site? =

Preloading works best on sites with stable code that doesn't change frequently. It's ideal for production environments. Changes to preloaded files require a PHP-FPM restart to take effect.

If each deploy goes to a new directory, restart PHP-FPM at the same moment as you switch to it. Requests in between fail with a "Cannot redeclare" error.

= Why are some files left out? =

Preloading them would change how your site behaves. Run `wp opcache-preload debug-file <file>` to see the reason for a file.

= Can I preload plugin files? =

Yes. Files are only compiled, not run, so they can use WordPress functions. On multisite, preloaded plugin classes also exist on sites where the plugin is not active, so the plugin leaves out every class that other code checks for.

== Changelog ==

= Unreleased =
* New: WP-CLI tests a preload file in separate PHP processes before saving it, and `wp opcache-preload verify` tests an existing one
* New: Supports Bedrock and other sites with plugins or Composer packages outside of the WordPress directory
* New: `--root`, `--output`, `--exclude` and `--urls` options for `wp opcache-preload generate`
* Changed: Files are compiled and never executed, so the order of files no longer matters
* Fixed: Files are left out if other code checks whether their classes or functions exist, or has its own copy of them. Preloading them could make pages slower or break them
* Fixed: Generating a new file while preloading is active no longer drops files that are already preloaded
* Fixed: A failed write no longer leaves an incomplete preload file
* Fixed: The WP-CLI access token is deleted after each request

= 1.1.1 =
Version 1.1.1 - Released on 2026-08-19
- Improved: WordPress compatibility metadata now reflects testing through WordPress 7.1.

= 1.1.0 =
* New: Automatic optimization — the plugin now analyzes your site's OPcache usage and suggests the best files to preload, no manual configuration needed
* New: Dependency resolution — preloaded files are now ordered correctly so classes that depend on other classes load in the right sequence, preventing errors
* New: Threshold slider in the admin UI — easily adjust how aggressively the optimizer selects files for preloading
* Improved: Completely redesigned admin interface — cleaner layout, easier to understand at a glance
* Improved: Parent directory now shown in optimization logs so you can tell apart files with the same name from different plugins
* Fixed: Files with WordPress security checks (ABSPATH) are now correctly identified and handled during preloading
* Fixed: Safety analyzer now properly catches WordPress core constant definitions that could cause conflicts
* Fixed: Resolved race conditions in the auto-optimizer that could generate incomplete preload files
* Fixed: Property type declarations in PHP 7.4+ are now correctly analyzed for dependencies

= 1.0.0 =
* Initial release
* OPcache status analysis
* File safety analyzer
* Preload file generator
* Admin interface with file management

== Upgrade Notice ==

= 1.1.0 =
Major update with automatic optimization, dependency resolution, and a redesigned admin interface. Recommended for all users.

= 1.0.0 =
Initial release of OPcache Preload Generator.
