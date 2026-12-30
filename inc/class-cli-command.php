<?php
/**
 * WP-CLI Command class.
 *
 * Provides a WP-CLI command to run the auto-optimizer from the command line.
 * Since WP-CLI runs in the CLI SAPI (which has a separate OPcache from FPM),
 * this command uses HTTP requests to the site's REST API to:
 * - Fetch OPcache stats from the web server
 *
 * Preload files are tested in separate command line PHP processes.
 *
 * @package OPcache_Preload_Generator
 */

namespace OPcache_Preload_Generator;

// Exit if accessed directly.
if (! defined('ABSPATH')) {
	exit;
}

/**
 * Generate OPcache preload files from runtime statistics.
 *
 * ## EXAMPLES
 *
 *     # Generate preload.php from high-hit OPcache files
 *     wp opcache-preload generate
 *
 *     # Show current status
 *     wp opcache-preload status
 *
 *     # List candidate files from OPcache
 *     wp opcache-preload candidates
 *
 *     # Test the preload file before PHP-FPM uses it
 *     wp opcache-preload verify
 */
class CLI_Command extends \WP_CLI_Command {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 */
	public function __construct() {

		$this->plugin = Plugin::get_instance();
	}

	/**
	 * Generate preload.php from high-hit OPcache files.
	 *
	 * Fetches OPcache stats from the web server, identifies high-hit files, and
	 * leaves out the files that would change how the site behaves. The result is
	 * tested in separate PHP processes: PHP must start with it, and pages must be
	 * the same as without it. An existing preload file is only replaced if the
	 * new one passes.
	 *
	 * With --max=auto (default), uses a reference WordPress core file to
	 * determine a hit threshold. Only files with hits above the threshold
	 * are included. The --threshold option controls how aggressive this is:
	 * 0.7 (default) = files with 70% of the reference file's hits,
	 * 0.1 = files with 10% (more files), 0.01 = nearly everything.
	 *
	 * ## OPTIONS
	 *
	 * [--max=<number>]
	 * : Maximum number of files to include. Use 'auto' for automatic
	 *   detection based on hit distribution. Use 'auto' while preloading is
	 *   active, because PHP doesn't count hits for preloaded classes.
	 * ---
	 * default: auto
	 * ---
	 *
	 * [--threshold=<ratio>]
	 * : Hit threshold ratio for auto mode (0.01-1.0). Files with hits above
	 *   this percentage of the reference file's hits are included. Lower values
	 *   include more files. Ignored when --max is a number.
	 * ---
	 * default: 0.7
	 * ---
	 *
	 * [--output=<path>]
	 * : Where to save the preload file. Defaults to the path in the settings.
	 *
	 * [--root=<path>]
	 * : Path to write in the file for the root directory of the site. Use this if
	 *   deploys switch a symlink to a new release and the preload file is saved
	 *   outside of the release, e.g. --root=/srv/www/example.com/current
	 *
	 * [--exclude=<patterns>]
	 * : Comma-separated glob patterns of files to leave out.
	 *
	 * [--urls=<urls>]
	 * : Comma-separated page URLs to test. Defaults to the home page, or on
	 *   multisite the home pages of up to 20 sites.
	 *
	 * [--skip-verify]
	 * : Save the file without testing it.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     # Auto-detect with default 70% threshold
	 *     wp opcache-preload generate
	 *
	 *     # Lower threshold to include more files
	 *     wp opcache-preload generate --threshold=0.1
	 *
	 *     # Fixed number of top files by hits
	 *     wp opcache-preload generate --max=200
	 *
	 *     # Site with release directories
	 *     wp opcache-preload generate --output=/srv/www/example.com/shared/preload.php --root=/srv/www/example.com/current
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function generate(array $args, array $assoc_args): void {

		$max_files = $assoc_args['max'] ?? 'auto';
		$threshold = (float) ($assoc_args['threshold'] ?? 0.7);
		$settings  = $this->plugin->get_settings();
		$output    = $assoc_args['output'] ?? $settings['output_path'];
		$verify    = ! \WP_CLI\Utils\get_flag_value($assoc_args, 'skip-verify', false);
		$options   = [
			'site_root' => $this->plugin->opcache_analyzer->get_site_root(),
			'root'      => $assoc_args['root'] ?? '',
		];

		if ('' !== $options['root'] && realpath($options['root']) !== $options['site_root']) {
			\WP_CLI::error(sprintf('--root must point to %s', $options['site_root']));
		}

		\WP_CLI::log('Fetching OPcache stats from web server...');

		$response = $this->api_get(
			'candidates',
			[
				'mode'        => 'auto' === $max_files ? 'auto' : 'all',
				'max'         => is_numeric($max_files) ? (int) $max_files : 10000,
				'threshold'   => $threshold,
				'skip_safety' => 1, // The preload selector below does the analysis.
			]
		);

		if (! $response['success']) {
			\WP_CLI::debug('Response body: ' . substr($response['body'] ?? '', 0, 200));
			\WP_CLI::error('Failed to fetch candidates: ' . ($response['error'] ?? 'Unknown error') . "\nMake sure the site is accessible via HTTP. Try: curl -sk " . rest_url(Rest_API::NAMESPACE . '/candidates'));
		}

		$files = array_column($response['candidates'], 'file');

		if (empty($files)) {
			\WP_CLI::error('No candidate files found. Make sure OPcache has cached some files and the site has been visited.');
		}

		\WP_CLI::log(sprintf('Found %d candidate files.', count($files)));

		if (! empty($response['meta']['reference_file'])) {
			\WP_CLI::log(
				sprintf(
					'Reference file: %s (%d hits), cutoff: %d hits',
					$response['meta']['reference_file'],
					$response['meta']['reference_hits'] ?? 0,
					$response['meta']['cutoff_hits'] ?? 0
				)
			);
		}

		foreach (array_filter(explode(',', $assoc_args['exclude'] ?? '')) as $pattern) {
			$files = array_filter(
				$files,
				static function ($file) use ($pattern) {
					return ! fnmatch($pattern, $file);
				}
			);
		}

		\WP_CLI::log('Checking which files are safe to preload...');

		$urls        = $this->get_test_urls($assoc_args);
		$load_orders = array_filter(array_map([$this->get_verifier(), 'get_load_order'], $urls));

		if (count($load_orders) < count($urls)) {
			\WP_CLI::warning(sprintf('%d of %d test pages could not be loaded on the command line. Fewer WordPress core files can be selected without them.', count($urls) - count($load_orders), count($urls)));
		}

		$selection = $this->plugin->preload_selector->select($files, $options['site_root'], $load_orders);
		$files     = $selection['files'];

		foreach ($selection['excluded'] as $file => $reason) {
			\WP_CLI::debug($this->get_relative_path($file) . ': ' . $reason, 'opcache-preload');
		}

		\WP_CLI::log(sprintf('%d files selected, %d left out (use --debug=opcache-preload to see why).', count($files), count($selection['excluded'])));

		if ($verify) {
			$this->require_opcache();
			\WP_CLI::log('Testing that PHP starts...');

			$pruned = $this->get_verifier()->prune($files, $options);
			$files  = $pruned['files'];

			foreach ($pruned['removed'] as $file => $message) {
				\WP_CLI::log(sprintf('Left out %s: %s', $this->get_relative_path($file), $this->first_error($message)));
			}

			if ('' !== $pruned['error']) {
				\WP_CLI::error('PHP does not start with this preload file: ' . $this->first_error($pruned['error']));
			}
		}

		if (empty($files)) {
			\WP_CLI::error('No files are left to preload.');
		}

		if (! isset($assoc_args['yes'])) {
			\WP_CLI::confirm(sprintf('Generate preload file with %d files?', count($files)));
		}

		// Test under a temporary name in the same directory, because the paths in the file can be relative.
		$target = $verify ? $output . '.new.php' : $output;
		$result = $this->plugin->preload_generator->write_file($files, $target, ['output_path' => $output] + $options);

		if (true !== $result) {
			\WP_CLI::error('Failed to generate preload file: ' . $result);
		}

		if ($verify) {
			$problems = $this->find_problems($target, $urls);

			if ($problems || ! rename($target, $output)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				unlink($target); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				\WP_CLI::error(sprintf('The new preload file was not saved, and %s was not changed. Find the cause above and leave it out with --exclude.', $output));
			}
		}

		\WP_CLI::success(sprintf('Preload file generated: %s (%d files)', $output, count($files)));
		\WP_CLI::log('');
		\WP_CLI::log('To activate preloading, add to your php.ini:');
		\WP_CLI::log($this->plugin->preload_generator->get_php_ini_config($output));
	}

	/**
	 * Test a preload file without using it on the web server.
	 *
	 * Starts PHP on the command line with the preload file, then loads pages with
	 * and without it and compares them. Run this again after every update.
	 *
	 * The command line PHP should be the same version as the web server's.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Preload file. Defaults to the path in the settings.
	 *
	 * [--urls=<urls>]
	 * : Comma-separated page URLs to test. Defaults to the home page, or on
	 *   multisite the home pages of up to 20 sites.
	 *
	 * ## EXAMPLES
	 *
	 *     wp opcache-preload verify
	 *     wp opcache-preload verify --urls=https://example.com/,https://example.com/shop/
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function verify(array $args, array $assoc_args): void {

		$file = $args[0] ?? $this->plugin->get_settings()['output_path'];

		if (! is_readable($file)) {
			\WP_CLI::error(sprintf('Preload file not found: %s', $file));
		}

		$this->require_opcache();

		if ($this->find_problems((string) realpath($file), $this->get_test_urls($assoc_args))) {
			\WP_CLI::error('Do not use this preload file.');
		}

		\WP_CLI::success('PHP starts with this preload file, and the tested pages are the same as without it.');
	}

	/**
	 * Test a preload file and log every problem.
	 *
	 * @param string        $file Preload file.
	 * @param array<string> $urls Page URLs.
	 * @return bool Whether there are problems.
	 */
	private function find_problems(string $file, array $urls): bool {

		$verifier = $this->get_verifier();
		$startup  = $verifier->test_startup($file);

		if (! $startup['ok']) {
			\WP_CLI::warning('PHP does not start: ' . $this->first_error($startup['output']));

			return true;
		}

		// The preload file itself counts as one script.
		if ($startup['scripts'] < 2) {
			\WP_CLI::warning('PHP starts, but nothing was preloaded. ' . $this->first_error($startup['output']));

			return true;
		}

		\WP_CLI::log(sprintf('PHP starts with %d preloaded files. Comparing %d pages...', $startup['scripts'] - 1, count($urls)));

		$problems = false;
		$tested   = 0;

		foreach ($urls as $url) {
			$difference = $verifier->compare_page($file, $url);

			if (null === $difference) {
				\WP_CLI::warning($url . ': not tested, because this page also fails without the preload file.');
				continue;
			}

			++$tested;

			if ('' !== $difference) {
				$problems = true;
				\WP_CLI::warning($url . ': ' . $this->first_error($difference));
			}
		}

		if (0 === $tested) {
			\WP_CLI::warning('No page could be tested. Choose other pages with --urls.');
		}

		return $problems || 0 === $tested;
	}

	/**
	 * Get the page URLs to test.
	 *
	 * @param array $assoc_args Associative arguments.
	 * @return array<string>
	 */
	private function get_test_urls(array $assoc_args): array {

		if (! empty($assoc_args['urls'])) {
			return array_map('trim', explode(',', $assoc_args['urls']));
		}

		if (! is_multisite()) {
			return [home_url('/')];
		}

		$sites = get_sites(
			[
				'number'   => 20,
				'archived' => 0,
				'deleted'  => 0,
				'spam'     => 0,
				'fields'   => 'ids',
			]
		);

		return array_map(
			static function ($site_id) {
				return get_home_url($site_id, '/');
			},
			$sites
		);
	}

	/**
	 * Get the verifier.
	 *
	 * @return Preload_Verifier
	 */
	private function get_verifier(): Preload_Verifier {

		return new Preload_Verifier($this->plugin->preload_generator);
	}

	/**
	 * Stop if the command line PHP can't test preload files.
	 *
	 * @return void
	 */
	private function require_opcache(): void {

		if (! extension_loaded('Zend OPcache')) {
			\WP_CLI::error('The command line PHP does not have the OPcache extension, so the preload file can\'t be tested.');
		}
	}

	/**
	 * Get the most useful line of PHP output.
	 *
	 * @param string $output PHP output.
	 * @return string
	 */
	private function first_error(string $output): string {

		$lines = array_filter(array_map('trim', explode("\n", $output)));
		$fatal = preg_grep('/fatal error|parse error|uncaught|OPcache Preload:/i', $lines);

		return (string) (reset($fatal) ?: reset($lines) ?: 'no output');
	}

	/**
	 * Show current preload status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp opcache-preload status
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function status(array $args, array $assoc_args): void {

		$settings = $this->plugin->get_settings();

		\WP_CLI::log('OPcache Preload Status');
		\WP_CLI::log('======================');
		\WP_CLI::log('');
		\WP_CLI::log(sprintf('Output path:     %s', $settings['output_path']));
		\WP_CLI::log(sprintf('File exists:     %s', file_exists($settings['output_path']) ? 'Yes' : 'No'));
		\WP_CLI::log('');

		// Try to get OPcache info from web server.
		$opcache_response = $this->api_get('opcache-status');

		if ($opcache_response['success']) {
			$preloading = $opcache_response['preloading'] ?? [];
			\WP_CLI::log('OPcache (Web Server)');
			\WP_CLI::log('--------------------');
			\WP_CLI::log(sprintf('Preloading enabled: %s', ($preloading['enabled'] ?? false) ? 'Yes' : 'No'));

			if (! empty($preloading['file'])) {
				\WP_CLI::log(sprintf('Preload file:       %s', $preloading['file']));
			}

			if (! empty($preloading['user'])) {
				\WP_CLI::log(sprintf('Preload user:       %s', $preloading['user']));
			}

			$memory = $opcache_response['memory'] ?? [];
			if (! empty($memory)) {
				\WP_CLI::log(sprintf('Memory used:        %.1f%%', $memory['used_pct'] ?? 0));
			}

			$cache = $opcache_response['cache'] ?? [];
			if (! empty($cache)) {
				\WP_CLI::log(sprintf('Cached scripts:     %d', $cache['num_cached_scripts'] ?? 0));
				\WP_CLI::log(sprintf('Hit rate:           %.1f%%', $cache['hit_rate'] ?? 0));
			}
		} else {
			\WP_CLI::warning('Could not fetch OPcache status from web server. REST API may not be accessible.');
		}
	}

	/**
	 * List candidate files from OPcache.
	 *
	 * ## OPTIONS
	 *
	 * [--mode=<mode>]
	 * : Detection mode. 'auto' uses hit threshold, 'all' returns top N by hits.
	 * ---
	 * default: auto
	 * options:
	 *   - auto
	 *   - all
	 * ---
	 *
	 * [--max=<number>]
	 * : Maximum number of candidates.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--threshold=<ratio>]
	 * : Hit threshold ratio for auto mode (0.01-1.0). Lower = more files.
	 * ---
	 * default: 0.7
	 * ---
	 *
	 * [--skip-safety]
	 * : Skip static safety analysis (faster for large result sets).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp opcache-preload candidates
	 *     wp opcache-preload candidates --threshold=0.1
	 *     wp opcache-preload candidates --mode=all --max=500 --format=json
	 *     wp opcache-preload candidates --mode=all --max=10000 --skip-safety
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function candidates(array $args, array $assoc_args): void {

		$mode        = $assoc_args['mode'] ?? 'auto';
		$max         = (int) ($assoc_args['max'] ?? 100);
		$threshold   = (float) ($assoc_args['threshold'] ?? 0.7);
		$format      = $assoc_args['format'] ?? 'table';
		$skip_safety = isset($assoc_args['skip-safety']);

		$response = $this->api_get(
			'candidates',
			[
				'mode'        => $mode,
				'max'         => $max,
				'threshold'   => $threshold,
				'skip_safety' => $skip_safety ? 1 : 0,
			]
		);

		if (! $response['success']) {
			$error = $response['error'] ?? 'Unknown error';
			\WP_CLI::error('Failed to fetch candidates: ' . $error . "\nMake sure the site is accessible via HTTP.");
		}

		$candidates = $response['candidates'];

		if (empty($candidates)) {
			\WP_CLI::warning('No candidate files found.');
			return;
		}

		// Format for display.
		$items = [];
		foreach ($candidates as $candidate) {
			$items[] = [
				'file'     => $this->get_relative_path($candidate['file']),
				'hits'     => $candidate['hits'],
				'memory'   => $this->format_bytes($candidate['memory']),
				'warnings' => count($candidate['warnings'] ?? []),
			];
		}

		\WP_CLI\Utils\format_items($format, $items, ['file', 'hits', 'memory', 'warnings']);

		if (! empty($response['meta'])) {
			$meta = $response['meta'];
			\WP_CLI::log('');
			\WP_CLI::log(sprintf('Total candidates: %d', count($candidates)));
			if (! empty($meta['reference_file'])) {
				\WP_CLI::log(sprintf('Reference: %s (%d hits), cutoff: %d hits', $meta['reference_file'], $meta['reference_hits'] ?? 0, $meta['cutoff_hits'] ?? 0));
			}
		}
	}

	/**
	 * Make a GET request to the plugin's REST API.
	 *
	 * Uses wp_remote_get to hit the site's own REST API, which runs in the
	 * web server's SAPI and has access to the real OPcache.
	 *
	 * @param string               $endpoint REST endpoint path (after namespace).
	 * @param array<string, mixed> $params   Query parameters.
	 * @return array Response data.
	 */
	private function api_get(string $endpoint, array $params = []): array {

		$url = rest_url(Rest_API::NAMESPACE . '/' . $endpoint);

		if (! empty($params)) {
			$url = add_query_arg($params, $url);
		}

		// Use a shared-secret token stored as a transient for cross-process auth.
		// Cookie+nonce auth doesn't work from WP-CLI because the nonce is tied
		// to the CLI process session and is invalid in the web server process.
		$response = wp_remote_get(
			$url,
			[
				'timeout'   => 120,
				'sslverify' => false,
				'headers'   => $this->get_auth_headers(),
			]
		);

		// The token gives access without logging in, so don't leave it behind.
		$this->delete_auth_token();

		if (is_wp_error($response)) {
			return [
				'success' => false,
				'error'   => $response->get_error_message(),
			];
		}

		$body = wp_remote_retrieve_body($response);
		$data = json_decode($body, true);

		if (null === $data) {
			return [
				'success' => false,
				'error'   => 'Invalid JSON response',
				'body'    => substr($body, 0, 500),
			];
		}

		return $data;
	}

	/**
	 * Get authentication headers for REST API requests.
	 *
	 * Uses a shared-secret token stored as a WordPress transient. Both WP-CLI
	 * and the web server share the same database, so the token created here
	 * can be verified by the REST API endpoint in the web process.
	 *
	 * @return array<string, string>
	 */
	private function get_auth_headers(): array {

		$token = $this->get_or_create_auth_token();

		return [
			'X-OPcache-Preload-Token' => $token,
		];
	}

	/**
	 * Get or create a short-lived auth token for CLI-to-REST communication.
	 *
	 * The token is stored in a file with a 5-minute TTL. Using a file instead
	 * of transients avoids issues with object caching plugins (e.g., Docket Cache)
	 * that don't share cache between CLI and web contexts.
	 *
	 * @return string The auth token.
	 */
	private function get_or_create_auth_token(): string {

		$token_file = Rest_API::AUTH_TOKEN_FILE;

		// Check for existing valid token.
		if (file_exists($token_file)) {
			$data = @file_get_contents($token_file);
			if (false !== $data) {
				$data = @json_decode($data, true);
				if (is_array($data) && isset($data['token'], $data['expires']) && $data['expires'] > time()) {
					return $data['token'];
				}
			}
		}

		// Generate a cryptographically secure random token.
		$token = wp_generate_password(64, false);

		// Store with 5-minute TTL.
		$data = [
			'token'   => $token,
			'expires' => time() + (5 * MINUTE_IN_SECONDS),
		];

		// Write to file with restricted permissions.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents($token_file, json_encode($data));
		@chmod($token_file, 0600);

		return $token;
	}

	/**
	 * Clean up the auth token after the CLI session is done.
	 *
	 * @return void
	 */
	private function delete_auth_token(): void {

		$token_file = Rest_API::AUTH_TOKEN_FILE;

		if (file_exists($token_file)) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($token_file);
		}
	}

	/**
	 * Get relative path from the site root.
	 *
	 * @param string $path Full file path.
	 * @return string
	 */
	private function get_relative_path(string $path): string {

		$root     = $this->plugin->opcache_analyzer->get_site_root() . '/';
		$realpath = realpath($path) ?: $path;

		return 0 === strpos($realpath, $root) ? substr($realpath, strlen($root)) : $path;
	}

	/**
	 * Format bytes to human-readable string.
	 *
	 * @param int $bytes Byte count.
	 * @return string
	 */
	private function format_bytes(int $bytes): string {

		if ($bytes >= 1048576) {
			return round($bytes / 1048576, 1) . ' MB';
		}

		if ($bytes >= 1024) {
			return round($bytes / 1024, 1) . ' KB';
		}

		return $bytes . ' B';
	}

	/**
	 * Show whether a file can be preloaded, and why not.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the PHP file to analyze.
	 *
	 * ## EXAMPLES
	 *
	 *     wp opcache-preload debug-file /path/to/file.php
	 *
	 * @subcommand debug-file
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function debug_file(array $args, array $assoc_args): void {

		$file = realpath($args[0]) ?: realpath(ABSPATH . ltrim($args[0], '/'));

		if (! $file || ! is_readable($file)) {
			\WP_CLI::error(sprintf('File not found or not readable: %s', $args[0]));
		}

		$selector = $this->plugin->preload_selector;
		$selector->index($this->plugin->opcache_analyzer->get_site_root(), [$file]);
		$selector->read_load_orders(array_map([$this->get_verifier(), 'get_load_order'], $this->get_test_urls([])));

		$data   = $selector->inspect($file);
		$reason = $this->plugin->safety_analyzer->is_blacklisted($file) ? 'on the list of known unsafe files' : $selector->get_exclusion_reason($file);

		\WP_CLI::log('File:     ' . $this->get_relative_path($file));
		\WP_CLI::log('Declares: ' . (implode(', ', $data['names']) ?: '(nothing)'));
		\WP_CLI::log('Needs:    ' . (implode(', ', $data['parents']) ?: '(nothing)'));

		if (null === $reason) {
			\WP_CLI::success('This file can be preloaded, if the classes it needs are preloaded too.');
		} else {
			\WP_CLI::log('Not preloaded: ' . $reason);
		}
	}
}
