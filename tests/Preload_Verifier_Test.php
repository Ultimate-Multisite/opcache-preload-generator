<?php
/**
 * Tests for the Preload_Verifier class.
 *
 * @package OPcache_Preload_Generator
 */

namespace OPcache_Preload_Generator\Tests;

use OPcache_Preload_Generator\Preload_Generator;
use OPcache_Preload_Generator\Preload_Verifier;
use WP_UnitTestCase;

/**
 * Preload_Verifier test case.
 *
 * @requires extension Zend OPcache
 */
class Preload_Verifier_Test extends WP_UnitTestCase {

	/**
	 * Test that files PHP can't preload are dropped and the rest works.
	 */
	public function test_prune_and_startup(): void {

		$root = realpath(sys_get_temp_dir()) . '/opcache-verifier-test-' . uniqid();
		mkdir($root);
		file_put_contents("$root/good.php", '<?php function opg_good() {}');
		file_put_contents("$root/again.php", '<?php function opg_good() {}');
		file_put_contents("$root/orphan.php", '<?php class Opg_Orphan extends Opg_Not_There {}');

		$generator = new Preload_Generator();
		$verifier  = new Preload_Verifier($generator);
		$options   = ['site_root' => $root];
		$result    = $verifier->prune(["$root/good.php", "$root/again.php", "$root/orphan.php"], $options);

		$this->assertSame('', $result['error']);
		$this->assertSame(["$root/good.php"], $result['files']);

		$this->assertTrue($generator->write_file($result['files'], "$root/preload.php", $options));
		$startup = $verifier->test_startup("$root/preload.php");
		$this->assertTrue($startup['ok'], $startup['output']);
		$this->assertSame(2, $startup['scripts']);

		$this->rmdir($root);
		$this->delete_folders($root);
	}
}
