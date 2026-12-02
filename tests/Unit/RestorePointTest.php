<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Update\RestorePoint;
use PHPUnit\Framework\TestCase;

/** A table made beside the site's under a working name: its name, and its named constraints', replaced. */
final class RestorePointTest extends TestCase {

	public function test_foreign_keys_and_checks_get_working_names_and_keep_their_own(): void {
		$create = "CREATE TABLE `wp_child` (\n  `id` int NOT NULL,\n  `p` int DEFAULT NULL,\n  `j` json,\n  PRIMARY KEY (`id`),\n  KEY `p` (`p`),\n"
			. "  CONSTRAINT `wp_child_ibfk_1` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`) ON DELETE CASCADE,\n"
			. "  CONSTRAINT `fk,odd` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`),\n"
			. "  CONSTRAINT `wp_child_chk_1` CHECK ((`p` > 0))\n) ENGINE=InnoDB";
		[ $sql, $own ] = RestorePoint::beside( $create, 'wp_child', 'wp_mw_restoring_ab_0', 'mwrab_0' );
		$this->assertStringStartsWith( 'CREATE TABLE `wp_mw_restoring_ab_0` (', $sql );
		$this->assertSame( array(
			'mwrab_0_1' => 'CONSTRAINT `wp_child_ibfk_1` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`) ON DELETE CASCADE',
			'mwrab_0_2' => 'CONSTRAINT `fk,odd` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`)',
			'mwrab_0_3' => 'CONSTRAINT `wp_child_chk_1` CHECK ((`p` > 0))',
		), $own );
		$this->assertStringContainsString( "  CONSTRAINT `mwrab_0_1` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`) ON DELETE CASCADE,\n", $sql );
		$this->assertStringContainsString( "  CONSTRAINT `mwrab_0_2` FOREIGN KEY (`p`) REFERENCES `wp_parent` (`id`),\n", $sql );
		$this->assertStringContainsString( "  CONSTRAINT `mwrab_0_3` CHECK ((`p` > 0))\n) ENGINE=InnoDB", $sql );
		$this->assertStringNotContainsString( 'wp_child_ibfk_1', $sql );
		$this->assertStringNotContainsString( 'wp_child_chk_1', $sql );
	}
}
