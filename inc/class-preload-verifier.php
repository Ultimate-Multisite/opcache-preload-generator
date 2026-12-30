<?php
/**
 * Preload Verifier class.
 *
 * @package OPcache_Preload_Generator
 */

namespace OPcache_Preload_Generator;

// Exit if accessed directly.
if (! defined('ABSPATH')) {
	exit;
}

/**
 * Tests a preload file in separate PHP processes, before the web server uses it.
 *
 * A fatal error in a preload file stops PHP-FPM from starting, which takes down
 * every site it serves. Needs the PHP command line binary, so use it from WP-CLI.
 */
class Preload_Verifier {

	/**
	 * How many times to drop failing files and try again.
	 *
	 * @var int
	 */
	private const MAX_ATTEMPTS = 50;

	/**
	 * Preload generator.
	 *
	 * @var Preload_Generator
	 */
	private Preload_Generator $generator;

	/**
	 * Constructor.
	 *
	 * @param Preload_Generator $generator Preload generator.
	 */
	public function __construct(Preload_Generator $generator) {

		$this->generator = $generator;
	}

	/**
	 * Drop the files that PHP can't preload.
	 *
	 * @param array<string>        $files   File paths.
	 * @param array<string, mixed> $options Generator options.
	 * @return array{files: array<string>, removed: array<string, string>, error: string} Removed files are path => PHP message.
	 */
	public function prune(array $files, array $options): array {

		$removed = [];
		$trace   = (string) tempnam(sys_get_temp_dir(), 'opcache-preload-trace');
		$probe   = $trace . '.php';
		$error   = '';

		$options['trace_file']  = $trace;
		$options['output_path'] = $probe;

		for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
			$written = $this->generator->write_file($files, $probe, $options);

			if (true !== $written) {
				$error = $written;
				break;
			}

			file_put_contents($trace, ''); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$result = $this->test_startup($probe);
			$bad    = [];

			if (! $result['ok']) {
				// The file being compiled when PHP stopped.
				$last         = (string) file_get_contents($trace); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$bad[ $last ] = $result['output'];
			} elseif (preg_match_all("~(Can't preload .+?) in (/.+?|[A-Z]:.+?) on line \d+~", $result['output'], $matches, PREG_SET_ORDER)) {
				// Not fatal, but PHP would log it at every start and skip the class.
				foreach ($matches as $match) {
					$bad[ $match[2] ] = $match[1];
				}
			}

			$bad   = array_intersect_key($bad, array_flip($files));
			$error = $result['ok'] ? '' : $result['output'];

			if (empty($bad)) {
				break;
			}

			$removed += $bad;
			$files    = array_values(array_diff($files, array_keys($bad)));
			$error    = 'PHP still reported problems after ' . self::MAX_ATTEMPTS . ' attempts.';
		}

		foreach ([$trace, $probe] as $temp) {
			if (file_exists($temp)) {
				unlink($temp); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}

		return [
			'files'   => $files,
			'removed' => $removed,
			'error'   => $error,
		];
	}

	/**
	 * Start PHP with a preload file.
	 *
	 * @param string $preload_file Preload file.
	 * @return array{ok: bool, scripts: int, output: string}
	 */
	public function test_startup(string $preload_file): array {

		$result = $this->run_php(
			$preload_file,
			['-r', 'echo "preloaded:", count(opcache_get_status()["preload_statistics"]["scripts"] ?? []);']
		);

		$ok = 0 === $result['code'] && preg_match('/preloaded:(\d+)/', $result['output'], $match);

		return [
			'ok'      => (bool) $ok,
			'scripts' => $ok ? (int) $match[1] : 0,
			'output'  => $result['output'],
		];
	}

	/**
	 * Get the files that a page includes, in order.
	 *
	 * @param string $url Page URL.
	 * @return array<string>
	 */
	public function get_load_order(string $url): array {

		return $this->load_page('', $url)['files'];
	}

	/**
	 * Load a page with and without the preload file and compare the results.
	 *
	 * @param string $preload_file Preload file.
	 * @param string $url          Page URL.
	 * @return string|null Empty if both are the same, a description of the difference,
	 *                     or null if the page already fails without the preload file.
	 */
	public function compare_page(string $preload_file, string $url): ?string {

		$expected = $this->load_page('', $url);

		if ('' !== $expected['error']) {
			return null;
		}

		$actual = $this->load_page($preload_file, $url);

		if ($this->is_same($expected, $actual)) {
			return '';
		}

		if ('' !== $actual['error']) {
			return $actual['error'];
		}

		if ($expected['status'] !== $actual['status']) {
			return sprintf('HTTP status %d instead of %d', $actual['status'], $expected['status']);
		}

		// Some pages differ on every load. Only report pages that are otherwise stable.
		if (! $this->is_same($expected, $this->load_page('', $url)) || $this->is_same($expected, $this->load_page($preload_file, $url))) {
			return '';
		}

		return sprintf('different HTML (%d tags instead of %d)', array_sum($actual['tags']), array_sum($expected['tags']));
	}

	/**
	 * Check whether two page loads had the same result.
	 *
	 * The included files are different with preloading, because PHP doesn't need
	 * the autoloader for preloaded classes.
	 *
	 * @param array<string, mixed> $first  Result of load_page().
	 * @param array<string, mixed> $second Result of load_page().
	 * @return bool
	 */
	private function is_same(array $first, array $second): bool {

		unset($first['files'], $second['files']);

		return $first === $second;
	}

	/**
	 * Load a page in a separate PHP process.
	 *
	 * @param string $preload_file Preload file, or an empty string for none.
	 * @param string $url          Page URL.
	 * @return array{status: int, tags: array<string, int>, files: array<string>, error: string}
	 */
	private function load_page(string $preload_file, string $url): array {

		$report = (string) tempnam(sys_get_temp_dir(), 'opcache-preload-page');
		$result = $this->run_php($preload_file, [__DIR__ . '/verify-page.php', ABSPATH, $url, $report]);
		$data   = json_decode((string) file_get_contents($report), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		unlink($report); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		if (! is_array($data)) {
			return [
				'status' => 0,
				'tags'   => [],
				'files'  => [],
				'error'  => 'PHP stopped: ' . $result['output'],
			];
		}

		return $data;
	}

	/**
	 * Run PHP on the command line, with OPcache.
	 *
	 * @param string        $preload_file Preload file, or an empty string for none.
	 * @param array<string> $arguments    PHP arguments.
	 * @return array{code: int, output: string}
	 */
	private function run_php(string $preload_file, array $arguments): array {

		$settings = [
			'opcache.enable'                  => '1',
			'opcache.enable_cli'              => '1',
			'opcache.jit'                     => '0',
			'opcache.memory_consumption'      => '512',
			'opcache.interned_strings_buffer' => '64',
			'opcache.max_accelerated_files'   => '100000',
			'opcache.preload'                 => $preload_file,
			'memory_limit'                    => '1G',
			// PHP doesn't display warnings about preloading. It only logs them, here to stderr.
			'display_errors'                  => '0',
			'log_errors'                      => '1',
			'error_log'                       => '',
			'error_reporting'                 => (string) E_ALL,
		];

		// PHP refuses to preload as root, so use the owner of the WordPress files.
		if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
			$owner                            = posix_getpwuid((int) fileowner(ABSPATH . 'wp-load.php'));
			$settings['opcache.preload_user'] = $owner['name'] ?? 'www-data';
		}

		/**
		 * Filters the PHP command line binary used to test preload files.
		 *
		 * @param string $binary Path to the binary.
		 */
		$command = [apply_filters('opcache_preload_php_binary', PHP_BINARY)];
		$ini     = php_ini_loaded_file();

		// PHP doesn't pass on its own -c option.
		if ($ini) {
			array_push($command, '-c', $ini);
		}

		foreach ($settings as $name => $value) {
			array_push($command, '-d', $name . '=' . $value);
		}

		// Send all output to one file: pages can write more than a pipe holds.
		$log     = tmpfile();
		$process = proc_open(array_merge($command, $arguments), [['file', '/dev/null', 'r'], $log, $log], $pipes); // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found

		if (! is_resource($process)) {
			return [
				'code'   => -1,
				'output' => 'Could not start PHP.',
			];
		}

		$code = proc_close($process);
		rewind($log);

		return [
			'code'   => $code,
			'output' => trim((string) stream_get_contents($log)),
		];
	}
}
