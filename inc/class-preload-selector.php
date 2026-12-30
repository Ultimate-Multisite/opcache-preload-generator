<?php
/**
 * Preload Selector class.
 *
 * @package OPcache_Preload_Generator
 */

namespace OPcache_Preload_Generator;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

// Exit if accessed directly.
if (! defined('ABSPATH')) {
	exit;
}

/**
 * Decides which files can be preloaded without changing how the site behaves.
 *
 * A preloaded class or function exists on every request, on every site of a
 * network, before any WordPress code runs. That changes the result of code such
 * as `if (! class_exists('WooCommerce'))`, and it stops an autoloader from ever
 * including the file. This class leaves out the files where that matters.
 */
class Preload_Selector {

	/**
	 * Directory names that never hold code the site runs, besides hidden directories.
	 *
	 * @var array<string>
	 */
	private const SKIPPED_DIRECTORIES = ['node_modules', 'tests'];

	/**
	 * Matches a class, function, etc. name inside an existence check.
	 *
	 * @var string
	 */
	private const GUARD_PATTERN = '~\b(?:(?:class|interface|trait|enum|function)_exists|is_callable)\s*\(\s*(?:[\'"]([\w\\\\]+)[\'"]|([\w\\\\]+)::class)~i';

	/**
	 * PHP parser.
	 *
	 * @var \PhpParser\Parser|null
	 */
	private $parser;

	/**
	 * Inspection results by path.
	 *
	 * @var array<string, array{valid: bool, names: array<string>, parents: array<string>, has_class: bool, side_effects: bool}>
	 */
	private array $inspected = [];

	/**
	 * Files that test for a name, by lowercase name.
	 *
	 * The value is true if the check stops the script, like
	 * `if (! function_exists('add_action')) { exit; }`.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $guarded = [];

	/**
	 * Code that can run before a core file is loaded, by core file.
	 *
	 * Only has the core files that every request loads.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $runs_before = [];

	/**
	 * Every PHP file of the site by its lowercase basename.
	 *
	 * @var array<string, array<string>>
	 */
	private array $by_basename = [];

	/**
	 * Select the files that are safe to preload.
	 *
	 * @param array<string>        $files       Candidate file paths.
	 * @param string               $site_root   Directory that holds all code of the site.
	 * @param array<array<string>> $load_orders Files that pages include, in order. Without this,
	 *                                          fewer core files can be selected.
	 * @return array{files: array<string>, excluded: array<string, string>} Excluded files are path => reason.
	 */
	public function select(array $files, string $site_root, array $load_orders = []): array {

		$this->index($site_root, $files);
		$this->read_load_orders($load_orders);

		$selected = [];
		$excluded = [];

		foreach (array_unique($files) as $file) {
			$reason = $this->get_exclusion_reason($file);

			if (null === $reason) {
				$selected[ $file ] = $this->inspect($file);
			} else {
				$excluded[ $file ] = $reason;
			}
		}

		// PHP can't preload a class without its parent, so drop those files too.
		// Repeat, because each dropped file can be the parent of another one.
		do {
			$available = [];
			foreach ($selected as $data) {
				$available += array_flip($data['names']);
			}

			$dropped = false;
			foreach ($selected as $file => $data) {
				foreach ($data['parents'] as $parent) {
					if (! isset($available[ strtolower($parent) ]) && ! $this->is_internal($parent)) {
						$excluded[ $file ] = sprintf('needs %s, which is not preloaded', $parent);
						$dropped           = true;
						unset($selected[ $file ]);
						break;
					}
				}
			}
		} while ($dropped);

		return [
			'files'    => array_keys($selected),
			'excluded' => $excluded,
		];
	}

	/**
	 * Get the reason a file can't be preloaded, ignoring its parent classes.
	 *
	 * Call select() or index() first, or only the file itself is considered.
	 *
	 * @param string $file File path.
	 * @return string|null Reason, or null if the file is fine.
	 */
	public function get_exclusion_reason(string $file): ?string {

		$data = $this->inspect($file);

		if (! $data['valid']) {
			return 'could not be parsed';
		}

		if (empty($data['names'])) {
			return 'declares no class or function';
		}

		// The autoloader never includes the file of a preloaded class, so any other
		// code in that file (class_alias(), add_action(), const) would not run.
		if ($data['has_class'] && $data['side_effects']) {
			return 'declares a class and also runs code';
		}

		foreach ($data['names'] as $name) {
			if ($this->is_guarded($file, $name)) {
				return sprintf('other code checks whether %s exists', $name);
			}
		}

		// A core file that every request loads always wins from a copy in a plugin.
		$copy = isset($this->runs_before[ $file ]) ? null : $this->find_other_copy($file, $data['names']);

		return null === $copy ? null : sprintf('also declared in %s', $copy);
	}

	/**
	 * Check whether preloading a file can change the result of an existence check.
	 *
	 * @param string $file File path.
	 * @param string $name Name the file declares.
	 * @return bool
	 */
	private function is_guarded(string $file, string $name): bool {

		$checks = $this->guarded[ $name ] ?? [];

		if (! isset($this->runs_before[ $file ])) {
			return ! empty($checks);
		}

		// Every request loads this core file. The result can only change for code
		// that runs before that, or for scripts that are opened directly.
		foreach ($checks as $path => $stops_script) {
			if ($stops_script || isset($this->runs_before[ $file ][ $this->get_code_unit($path) ])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find the core files that every request loads, and the code that runs before each.
	 *
	 * @param array<array<string>> $load_orders Files that pages include, in order.
	 * @return void
	 */
	public function read_load_orders(array $load_orders): void {

		$this->runs_before = [];

		$core  = realpath(ABSPATH) . '/wp-includes/';
		$first = true;

		foreach ($load_orders as $files) {
			// WordPress always loads this file after the plugins. Without it, the
			// request ended early, for example with a redirect.
			if (! in_array($core . 'pluggable.php', $files, true)) {
				continue;
			}

			$units  = [];
			$before = [];

			foreach ($files as $file) {
				if ($file === $core . 'pluggable.php') {
					break;
				}

				if (0 === strpos($file, $core)) {
					$before[ $file ] = $units;
				}

				$units[ $this->get_code_unit($file) ] = true;
			}

			$this->runs_before = $first ? $before : array_intersect_key($this->runs_before, $before);
			$first             = false;

			foreach ($this->runs_before as $file => $known) {
				$this->runs_before[ $file ] = $known + $before[ $file ];
			}
		}
	}

	/**
	 * Get the plugin or theme directory of a file, or the file itself.
	 *
	 * If one file of a plugin runs early, any other file of it might too.
	 *
	 * @param string $file File path.
	 * @return string
	 */
	private function get_code_unit(string $file): string {

		$content = realpath(WP_CONTENT_DIR) . '/';

		if (0 !== strpos($file, $content)) {
			return $file;
		}

		return $content . implode('/', array_slice(explode('/', substr($file, strlen($content))), 0, 2));
	}

	/**
	 * Read the whole site for existence checks and duplicate file names.
	 *
	 * This includes files that OPcache has not cached, such as wp-admin code and
	 * plugins that are only active on some sites.
	 *
	 * @param string        $site_root Directory that holds all code of the site.
	 * @param array<string> $files     Extra files to read, e.g. from symlinked plugins.
	 * @return void
	 */
	public function index(string $site_root, array $files = []): void {

		$this->guarded     = [];
		$this->by_basename = [];

		$unused      = $this->get_unused_packages($site_root);
		$directories = new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator($site_root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
			static function ($path, $key, $iterator) use ($unused) {

				if (! $iterator->hasChildren()) {
					return '.php' === substr($path, -4);
				}

				$name = basename($path);

				return is_readable($path)
					&& '.' !== $name[0]
					&& ! in_array($name, self::SKIPPED_DIRECTORIES, true)
					&& ! isset($unused[ $path ])
					&& ! self::is_data_directory($path);
			}
		);

		$seen = [];
		foreach (new \RecursiveIteratorIterator($directories) as $path) {
			$seen[ $path ] = true;
		}

		foreach ($files as $path) {
			$seen[ $path ] = true;
		}

		foreach (array_keys($seen) as $path) {
			$this->by_basename[ strtolower(basename($path)) ][] = $path;

			$content = is_readable($path) ? (string) file_get_contents($path) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if (false === stripos($content, '_exists') && false === stripos($content, 'is_callable')) {
				continue;
			}

			preg_match_all(self::GUARD_PATTERN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

			foreach ($matches as $match) {
				$name  = isset($match[2]) ? $this->resolve_class_name($match[2][0], $content) : str_replace('\\\\', '\\', $match[1][0]);
				$name  = strtolower(ltrim($name, '\\'));
				$after = substr($content, $match[0][1] + strlen($match[0][0]), 200);

				$this->guarded[ $name ][ $path ] = ! empty($this->guarded[ $name ][ $path ]) || preg_match('/^[^}]*\b(?:exit|die)\b/i', $after);
			}
		}
	}

	/**
	 * Get the full name of a class as written in a file.
	 *
	 * Uses text search, because parsing every file of a site takes too long.
	 *
	 * @param string $name    Name as written.
	 * @param string $content File content.
	 * @return string
	 */
	private function resolve_class_name(string $name, string $content): string {

		if ('\\' === $name[0]) {
			return $name;
		}

		$parts = explode('\\', $name, 2);
		$rest  = isset($parts[1]) ? '\\' . $parts[1] : '';
		$alias = preg_quote($parts[0], '~');

		// use Some\Name; or use Some\Other as Name;
		if (preg_match('~^\s*use\s+(?:([\w\\\\]+)\s+as\s+' . $alias . '|((?:[\w\\\\]+\\\\)?' . $alias . '))\s*;~mi', $content, $match)) {
			return ($match[2] ?? $match[1]) . $rest;
		}

		// use Some\{Name, Other};
		if (preg_match('~^\s*use\s+([\w\\\\]+\\\\)\{[^}]*\b' . $alias . '\b~mi', $content, $match)) {
			return $match[1] . $name;
		}

		return preg_match('~^\s*namespace\s+([\w\\\\]+)~mi', $content, $match) ? $match[1] . '\\' . $name : $name;
	}

	/**
	 * Get the directories in the Composer vendor directory that requests never load.
	 *
	 * Composer can install a package elsewhere, such as a plugin in wp-content, and
	 * leave an old copy behind. Composer plugins only run inside Composer itself.
	 *
	 * @param string $site_root Directory that holds all code of the site.
	 * @return array<string, bool> Directory paths as keys.
	 */
	private function get_unused_packages(string $site_root): array {

		$vendor    = $site_root . '/vendor';
		$installed = $vendor . '/composer/installed.json';
		$data      = is_readable($installed) ? json_decode((string) file_get_contents($installed), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$used      = [];

		foreach ($data['packages'] ?? [] as $package) {
			if (! empty($package['install-path']) && 'composer-plugin' !== ($package['type'] ?? '')) {
				$used[ (string) realpath($vendor . '/composer/' . $package['install-path']) ] = true;
			}
		}

		$unused = [];

		foreach ($used ? (glob($vendor . '/*/*', GLOB_ONLYDIR) ?: []) : [] as $directory) {
			if (! isset($used[ (string) realpath($directory) ])) {
				$unused[ $directory ] = true;
			}
		}

		return $unused;
	}

	/**
	 * Check for the uploads and cache directories, which can be very large.
	 *
	 * @param string $path Directory path.
	 * @return bool
	 */
	private static function is_data_directory(string $path): bool {

		return in_array(basename($path), ['uploads', 'cache'], true) && realpath(dirname($path)) === realpath(WP_CONTENT_DIR);
	}

	/**
	 * Find another file that declares one of the same names.
	 *
	 * Plugins often bundle their own version of the same library. Preloading one
	 * copy would force it on the sites that use another.
	 *
	 * @param string        $file  File path.
	 * @param array<string> $names Names the file declares.
	 * @return string|null Path of the other file.
	 */
	private function find_other_copy(string $file, array $names): ?string {

		$real = realpath($file);

		foreach ($this->by_basename[ strtolower(basename($file)) ] ?? [] as $other) {
			if ($other === $file || realpath($other) === $real) {
				continue;
			}

			// A plain text search is much cheaper than parsing every file with this name.
			$content = (string) file_get_contents($other); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			foreach ($names as $name) {
				if (false !== stripos($content, $this->short_name($name)) && in_array($name, $this->inspect($other)['names'], true)) {
					return $other;
				}
			}
		}

		return null;
	}

	/**
	 * Parse a file and describe its top-level code.
	 *
	 * Only top-level declarations count, because opcache_compile_file() doesn't
	 * make conditional ones available.
	 *
	 * @param string $file File path.
	 * @return array{valid: bool, names: array<string>, parents: array<string>, has_class: bool, side_effects: bool} Names are lowercase.
	 */
	public function inspect(string $file): array {

		if (isset($this->inspected[ $file ])) {
			return $this->inspected[ $file ];
		}

		$data = [
			'valid'        => false,
			'names'        => [],
			'parents'      => [],
			'has_class'    => false,
			'side_effects' => false,
		];

		if (is_readable($file)) {
			try {
				$this->parser = $this->parser ?? (new ParserFactory())->create(ParserFactory::PREFER_PHP7);

				$traverser = new NodeTraverser();
				$traverser->addVisitor(new NameResolver());

				$statements    = $this->parser->parse((string) file_get_contents($file)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$data['valid'] = true;
				$this->read_statements($traverser->traverse($statements ?? []), $data);
			} catch (\PhpParser\Error $e) {
				$data['valid'] = false;
			}
		}

		$this->inspected[ $file ] = $data;

		return $data;
	}

	/**
	 * Collect declarations and side effects from top-level statements.
	 *
	 * @param array<Node>          $statements Statements.
	 * @param array<string, mixed> $data       Inspection result, changed in place.
	 * @return void
	 */
	private function read_statements(array $statements, array &$data): void {

		foreach ($statements as $statement) {
			if ($statement instanceof Node\Stmt\Namespace_) {
				$this->read_statements($statement->stmts, $data);
			} elseif ($statement instanceof Node\Stmt\ClassLike) {
				$data['has_class'] = true;
				$data['names'][]   = strtolower($statement->namespacedName->toString()); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$data['parents']   = array_merge($data['parents'], $this->get_parents($statement));
			} elseif ($statement instanceof Node\Stmt\Function_) {
				$data['names'][] = strtolower($statement->namespacedName->toString()); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			} elseif (! $this->is_inert($statement)) {
				$data['side_effects'] = true;
			}
		}
	}

	/**
	 * Get the parent class, interfaces and traits of a class.
	 *
	 * @param Node\Stmt\ClassLike $node Class node.
	 * @return array<string>
	 */
	private function get_parents(Node\Stmt\ClassLike $node): array {

		$parents = array_merge(
			$node instanceof Node\Stmt\Class_ && $node->extends ? [$node->extends] : [],
			$node instanceof Node\Stmt\Interface_ ? $node->extends : [],
			$node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Enum_ ? $node->implements : []
		);

		foreach ($node->getTraitUses() as $use) {
			$parents = array_merge($parents, $use->traits);
		}

		return array_map(
			static function ($name) {
				return $name->toString();
			},
			$parents
		);
	}

	/**
	 * Check for a statement with no effect, or an `ABSPATH`-style guard.
	 *
	 * @param Node $statement Statement.
	 * @return bool
	 */
	private function is_inert(Node $statement): bool {

		if ($statement instanceof Node\Stmt\Use_
			|| $statement instanceof Node\Stmt\GroupUse
			|| $statement instanceof Node\Stmt\Declare_
			|| $statement instanceof Node\Stmt\Nop
			|| ($statement instanceof Node\Stmt\InlineHTML && '' === trim($statement->value))) {
			return true;
		}

		// if (! defined('ABSPATH')) { exit; }
		if ($statement instanceof Node\Stmt\If_) {
			return $this->is_not_defined_check($statement->cond)
				&& empty($statement->elseifs)
				&& null === $statement->else
				&& 1 === count($statement->stmts)
				&& ($statement->stmts[0] instanceof Node\Stmt\Return_ || $this->is_exit($statement->stmts[0]));
		}

		// defined('ABSPATH') || exit;
		return $statement instanceof Node\Stmt\Expression
			&& ($statement->expr instanceof Node\Expr\BinaryOp\BooleanOr || $statement->expr instanceof Node\Expr\BinaryOp\LogicalOr)
			&& $this->is_defined_call($statement->expr->left)
			&& $statement->expr->right instanceof Node\Expr\Exit_;
	}

	/**
	 * Check for `! defined(...)`.
	 *
	 * @param Node $node Expression.
	 * @return bool
	 */
	private function is_not_defined_check(Node $node): bool {

		return $node instanceof Node\Expr\BooleanNot && $this->is_defined_call($node->expr);
	}

	/**
	 * Check for `defined(...)`.
	 *
	 * @param Node $node Expression.
	 * @return bool
	 */
	private function is_defined_call(Node $node): bool {

		return $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && 'defined' === strtolower($node->name->getLast());
	}

	/**
	 * Check for an exit or die statement.
	 *
	 * @param Node $node Statement.
	 * @return bool
	 */
	private function is_exit(Node $node): bool {

		return $node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Exit_;
	}

	/**
	 * Check whether PHP or an extension provides a class.
	 *
	 * @param string $name Class, interface or trait name.
	 * @return bool
	 */
	private function is_internal(string $name): bool {

		return (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false))
			&& (new \ReflectionClass($name))->isInternal();
	}

	/**
	 * Get the lowercase name without its namespace.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function short_name(string $name): string {

		$parts = explode('\\', strtolower($name));

		return (string) end($parts);
	}
}
