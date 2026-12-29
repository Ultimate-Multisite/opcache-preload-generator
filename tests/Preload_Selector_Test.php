<?php
/**
 * Tests for the Preload_Selector class.
 *
 * @package OPcache_Preload_Generator
 */

namespace OPcache_Preload_Generator\Tests;

use OPcache_Preload_Generator\Preload_Selector;
use WP_UnitTestCase;

/**
 * Preload_Selector test case.
 */
class Preload_Selector_Test extends WP_UnitTestCase {

	/**
	 * Directory that stands in for a site.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Set up test fixtures.
	 */
	public function set_up(): void {

		parent::set_up();
		$this->root = realpath(sys_get_temp_dir()) . '/opcache-selector-test-' . uniqid();
		mkdir($this->root);
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tear_down(): void {

		$this->rmdir($this->root);
		$this->delete_folders($this->root);
		parent::tear_down();
	}

	/**
	 * Create a PHP file in the test site.
	 *
	 * @param string $name File name.
	 * @param string $code PHP code without the opening tag.
	 * @return string Full path.
	 */
	private function put(string $name, string $code): string {

		$path = $this->root . '/' . $name;
		wp_mkdir_p(dirname($path));
		file_put_contents($path, "<?php\n" . $code);

		return $path;
	}

	/**
	 * Select from the given files.
	 *
	 * @param array<string>        $files       File paths.
	 * @param array<array<string>> $load_orders Load orders.
	 * @return array<string>
	 */
	private function select(array $files, array $load_orders = []): array {

		return (new Preload_Selector())->select($files, $this->root, $load_orders)['files'];
	}

	/**
	 * Test that plain declarations are selected, with or without an ABSPATH check.
	 */
	public function test_selects_declarations(): void {

		$files = [
			$this->put('a.php', "namespace A;\ndefined('ABSPATH') || exit;\nclass One extends \\ArrayObject {}"),
			$this->put('b.php', "if (! defined('ABSPATH')) { exit; }\nfunction opg_two() {}"),
		];

		$this->assertSame($files, $this->select($files));
	}

	/**
	 * Test files that preloading would break or not help.
	 *
	 * @dataProvider data_unsafe_code
	 *
	 * @param string $code PHP code.
	 */
	public function test_leaves_out_unsafe_code(string $code): void {

		$this->assertSame([], $this->select([$this->put('a.php', $code)]));
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array<string>>
	 */
	public function data_unsafe_code(): array {

		return [
			'syntax error'         => ['class {'],
			'no declarations'      => ["return ['a' => 1];"],
			'class with code'      => ["class Opg_A {}\nclass_alias('Opg_A', 'Opg_B');"],
			'conditional function' => ["if (! function_exists('opg_a')) { function opg_a() {} }"],
			'missing parent'       => ['class Opg_A extends Opg_Not_There {}'],
		];
	}

	/**
	 * Test that a file is left out if its parent is.
	 */
	public function test_leaves_out_children_of_excluded_files(): void {

		$parent = $this->put('parent.php', 'class Opg_Parent {}');
		$child  = $this->put('child.php', 'class Opg_Child extends Opg_Parent {}');
		$last   = $this->put('last.php', 'class Opg_Last extends Opg_Child {}');

		$this->assertSame([$last, $child, $parent], $this->select([$last, $child, $parent]));

		$this->put('other/check.php', "class_exists('Opg_Parent');");
		$this->assertSame([], $this->select([$last, $child, $parent]));
	}

	/**
	 * Test the ways to write an existence check.
	 *
	 * @dataProvider data_existence_checks
	 *
	 * @param string $check   Code that contains a check.
	 * @param bool   $matches Whether it checks for Lib\Tool.
	 */
	public function test_existence_checks(string $check, bool $matches): void {

		$file = $this->put('tool.php', "namespace Lib;\nclass Tool {}");
		$this->put('check.php', $check);

		$this->assertSame($matches ? [] : [$file], $this->select([$file]));
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function data_existence_checks(): array {

		return [
			'string'          => ["class_exists('Lib\\Tool');", true],
			'escaped string'  => ["class_exists('\\\\Lib\\\\Tool', false);", true],
			'full name'       => ['class_exists(\Lib\Tool::class);', true],
			'import'          => ["use Lib\\Tool;\nclass_exists(Tool::class);", true],
			'alias'           => ["use Lib\\Tool as T;\nclass_exists(T::class);", true],
			'group import'    => ["use Lib\\{Other, Tool};\nclass_exists(Tool::class);", true],
			'same namespace'  => ["namespace Lib;\nclass_exists(Tool::class);", true],
			'other namespace' => ["namespace Other;\nclass_exists(Tool::class);", false],
			'other class'     => ["class_exists('Other\\Tool');", false],
		];
	}

	/**
	 * Test that a class with a second copy elsewhere in the site is left out.
	 */
	public function test_leaves_out_duplicates(): void {

		$file = $this->put('one/lib.php', 'class Opg_Lib {}');
		$this->put('two/lib.php', 'class Opg_Lib { const VERSION = 2; }');

		$this->assertSame([], $this->select([$file]));
	}

	/**
	 * Test that packages Composer installed elsewhere don't count as duplicates.
	 */
	public function test_ignores_unused_composer_packages(): void {

		$file = $this->put('app/plugins/tool/lib.php', 'class Opg_Lib {}');
		$this->put('vendor/acme/tool/lib.php', 'class Opg_Lib {}');
		file_put_contents($this->put('vendor/composer/installed.json', ''), '{"packages": [{"name": "acme/tool", "type": "wordpress-plugin", "install-path": "../../app/plugins/tool"}]}');

		$this->assertSame([$file], $this->select([$file]));
	}

	/**
	 * Test that a check for a core function only matters if it can run before core loads it.
	 */
	public function test_load_order_of_core_files(): void {

		$core  = realpath(ABSPATH) . '/wp-includes/';
		$file  = $core . 'capabilities.php';
		$check = $this->put('check.php', "if (function_exists('current_user_can')) { echo 1; }");
		$late  = [$core . 'load.php', $file, $check, $core . 'pluggable.php'];
		$early = [$core . 'load.php', $check, $file, $core . 'pluggable.php'];

		$this->assertSame([], $this->select([$file]), 'Unknown load order');
		$this->assertSame([$file], $this->select([$file], [$late]));
		$this->assertSame([], $this->select([$file], [$late, $early]));
		$this->assertSame([$file], $this->select([$file], [$late, [$check]]), 'Request that ended early');

		$this->put('direct.php', "if (! function_exists('current_user_can')) { exit; }");
		$this->assertSame([], $this->select([$file], [$late]));
	}
}
