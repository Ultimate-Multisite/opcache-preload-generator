<?php
/**
 * Loads one front-end page on the command line and reports what happened.
 *
 * Run by Preload_Verifier: php verify-page.php <abspath> <url> <report file>
 *
 * WordPress must load in the global scope, so this can't be a function.
 *
 * @package OPcache_Preload_Generator
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride

if ('cli' !== PHP_SAPI || 4 !== count($argv)) {
	exit;
}

(static function (string $url, string $report) {

	$parts = parse_url($url);
	$https = 'https' === ($parts['scheme'] ?? '');
	$query = $parts['query'] ?? '';
	$port  = isset($parts['port']) ? ':' . $parts['port'] : '';

	$_SERVER = array_merge(
		$_SERVER,
		[
			'HTTP_HOST'       => $parts['host'] . $port,
			'SERVER_NAME'     => $parts['host'],
			'SERVER_PORT'     => (string) ($parts['port'] ?? ($https ? 443 : 80)),
			'SERVER_PROTOCOL' => 'HTTP/1.1',
			'REQUEST_METHOD'  => 'GET',
			'REQUEST_URI'     => ($parts['path'] ?? '/') . ('' === $query ? '' : '?' . $query),
			'QUERY_STRING'    => $query,
			'REMOTE_ADDR'     => '127.0.0.1',
			'HTTP_USER_AGENT' => 'OPcache Preload Generator',
			'SCRIPT_NAME'     => '/index.php',
			'PHP_SELF'        => '/index.php',
		],
		$https ? ['HTTPS' => 'on'] : []
	);
	parse_str($query, $_GET);
	$_REQUEST = $_GET;

	$body = '';
	ob_start(
		static function (string $buffer) use (&$body): string {
			$body .= $buffer;

			return '';
		}
	);

	register_shutdown_function(
		static function () use (&$body, $report) {

			// Registered during shutdown, so this runs after the shutdown code of WordPress.
			register_shutdown_function(
				static function () use (&$body, $report) {

					while (ob_get_level() > 0 && @ob_end_flush()) { // phpcs:ignore
						continue;
					}

					$error = error_get_last();
					$fatal = $error && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR));

					preg_match_all('/<([a-z][a-z0-9-]*)/i', $body, $matches);
					$tags = array_count_values(array_map('strtolower', $matches[1]));
					ksort($tags);

					file_put_contents(
						$report,
						json_encode(
							[
								'status' => http_response_code() ?: 200,
								'tags'   => $tags,
								'files'  => get_included_files(),
								'error'  => $fatal ? strtok($error['message'], "\n") . ' in ' . $error['file'] . ':' . $error['line'] : '',
							],
							JSON_INVALID_UTF8_SUBSTITUTE
						)
					);
				}
			);
		}
	);
})($argv[2], $argv[3]);

define('WP_USE_THEMES', true);
require $argv[1] . 'wp-blog-header.php';
