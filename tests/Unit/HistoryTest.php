<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\History\Entity;
use ManagedWord\Plugin\History\Entry;
use ManagedWord\Plugin\History\Queries;
use PHPUnit\Framework\TestCase;

/** The history's own logic, without WordPress: coalescing, what things are called, which queries write which table. */
final class HistoryTest extends TestCase {

	private static function e( string $at, array $parts, string $action = 'update', int $more = 0 ): array {
		return array( 'first_at' => $at, 'at' => $at, 'count' => 1, 'parts' => $parts, 'more' => $more, 'action' => $action );
	}

	public function test_writes_merge_into_one_entry_their_parts_a_set_their_count_and_times_spanning_them(): void {
		$a = self::e( '2026-12-02 15:00:00.000001', array( 'post_title', 'meta:_price' ), 'insert' );
		$b = self::e( '2026-12-02 15:04:00.500000', array( 'meta:_price', 'meta:_sku' ) );
		$m = Entry::merge( $a, $b );
		$this->assertSame( array( 'post_title', 'meta:_price', 'meta:_sku' ), $m['parts'] );
		$this->assertSame( 2, $m['count'] );
		$this->assertSame( '2026-12-02 15:00:00.000001', $m['first_at'] );
		$this->assertSame( '2026-12-02 15:04:00.500000', $m['at'] );
		$this->assertSame( 'insert', $m['action'], 'an update after an insert stays insert' );
	}

	public function test_the_last_action_wins_but_an_update_never_hides_an_insert(): void {
		$this->assertSame( 'insert', Entry::action( 'insert', 'update' ) );
		$this->assertSame( 'delete', Entry::action( 'insert', 'delete' ) );
		$this->assertSame( 'insert', Entry::action( 'delete', 'insert' ) );
		$this->assertSame( 'update', Entry::action( 'update', 'update' ) );
		$this->assertSame( 'deactivate', Entry::action( 'activate', 'deactivate' ) );
	}

	public function test_who_is_behind_a_change_made_through_managed_word(): void {
		$this->assertSame( array( 'person', 'person_01JDX4A9R2T6Y8B3N5C7D1E0FG' ), Entry::ours( 'person_01JDX4A9R2T6Y8B3N5C7D1E0FG' ) );
		$this->assertSame( array( 'agent', 'run_01JDX9C4M4N6P8Q0R2S4T6V8WX' ), Entry::ours( 'run_01JDX9C4M4N6P8Q0R2S4T6V8WX' ) );
		$this->assertSame( array( 'managedword', '' ), Entry::ours( null ), 'a scheduled update: no one, and never the agent' );
		$this->assertContains( 'managedword', Entry::ACTORS );
	}

	public function test_parts_are_kept_to_fifty_names_then_counted(): void {
		$names = array_map( static fn( $i ) => "meta:field_{$i}", range( 1, 60 ) );
		[ $parts, $more ] = Entry::parts( array(), 0, $names );
		$this->assertCount( Entry::MAX_PARTS, $parts );
		$this->assertSame( 10, $more );
		[ $parts, $more ] = Entry::parts( $parts, $more, array( 'meta:field_1', 'meta:field_99' ) );
		$this->assertCount( Entry::MAX_PARTS, $parts );
		$this->assertSame( 11, $more, 'a name already kept costs nothing; a new one is counted' );
		[ $parts ] = Entry::parts( array(), 0, array( str_repeat( 'x', 400 ), '' ) );
		$this->assertSame( array( str_repeat( 'x', Entry::PART_LENGTH ) ), $parts, 'names are cut to their column, and an empty one is none' );
	}

	public function test_a_write_joins_an_entry_only_within_ten_minutes_of_its_first(): void {
		$this->assertTrue( Entry::joins( '2026-12-02 15:00:00.000000', '2026-12-02 15:10:00.000000' ) );
		$this->assertFalse( Entry::joins( '2026-12-02 15:00:00.000000', '2026-12-02 15:10:00.000001' ) );
	}

	public function test_times_are_stored_to_the_microsecond_in_utc_and_read_back(): void {
		$at = Entry::now( 1764688361.204511 );
		$this->assertSame( '2025-12-02 15:12:41.204511', $at );
		$this->assertSame( '2025-12-02T15:12:41.204511Z', Entry::iso( $at ) );
		$this->assertSame( '2025-12-02 15:12:41.204511', Entry::stored( '2025-12-02T16:12:41.204511+01:00' ) );
		$this->assertEqualsWithDelta( 1764688361.204511, Entry::seconds( $at ), 0.000001 );
		$this->assertNull( Entry::stored( 'not a time' ) );
	}

	public function test_rows_are_named_for_the_object_they_belong_to(): void {
		$this->assertSame( array( 'post:812', 'columns' ), Entity::row( 'posts', '812', null ) );
		$this->assertSame( array( 'post:812', 'meta:_price' ), Entity::row( 'postmeta', '4455', array( 'meta_id' => '4455', 'post_id' => '812', 'meta_key' => '_price' ) ) );
		$this->assertNull( Entity::row( 'postmeta', '4455', null ), "a meta row's object can't be told from its key" );
		$this->assertSame( array( 'user:5', 'meta:nickname' ), Entity::row( 'usermeta', '9', array( 'user_id' => '5', 'meta_key' => 'nickname' ) ) );
		$this->assertSame( array( 'option:blogname', null ), Entity::row( 'options', '3', array( 'option_name' => 'blogname' ) ) );
		$this->assertSame( array( 'term:7', 'columns' ), Entity::row( 'term_taxonomy', '9', array( 'term_id' => '7' ) ) );
		$this->assertSame( array( 'post:812', 'terms:' ), Entity::row( 'term_relationships', '[812,9]', null ) );
		$this->assertSame( array( 'table:wc_orders', null ), Entity::row( 'wc_orders', '1', array() ) );
		$this->assertSame( 'post', Entity::kind( 'post:812' ) );
		$this->assertSame( 'wordpress', Entity::kind( 'wordpress' ) );
	}

	public function test_an_entry_touches_a_row_only_through_what_it_wrote(): void {
		$this->assertTrue( Entity::matches( 'columns', array( 'post_title', 'meta:_edit_lock' ), 0, 'update' ) );
		$this->assertFalse( Entity::matches( 'columns', array( 'meta:_edit_lock' ), 0, 'update' ), 'opening the editor is no edit of the post' );
		$this->assertTrue( Entity::matches( 'columns', array(), 0, 'update' ), 'an update whose columns are unknown' );
		$this->assertTrue( Entity::matches( 'meta:_price', array( 'meta:_price' ), 0, 'update' ) );
		$this->assertFalse( Entity::matches( 'meta:_price', array( 'meta:_sku' ), 0, 'update' ) );
		$this->assertTrue( Entity::matches( 'meta:_price', array( 'meta:_sku' ), 3, 'update' ), 'it may be among those only counted' );
		$this->assertTrue( Entity::matches( 'meta:_price', array(), 0, 'insert' ), 'made or removed whole' );
		$this->assertTrue( Entity::matches( 'terms:', array( 'terms:category' ), 0, 'update' ) );
		$this->assertTrue( Entity::matches( null, array(), 0, 'update' ) );
	}

	public function test_code_and_files_a_release_changes_are_named_for_what_they_are(): void {
		$this->assertSame( array( 'plugin:acme', null ), Entity::code( 'content:plugins/acme' ) );
		$this->assertSame( array( 'theme:twentytwentyfive', null ), Entity::code( 'content:themes/twentytwentyfive' ) );
		$this->assertSame( array( 'mu-plugin:guard', null ), Entity::code( 'content:mu-plugins/guard.php' ) );
		$this->assertSame( array( 'wordpress', 'file:wp-includes' ), Entity::code( 'wordpress:wp-includes' ) );
		$this->assertSame( array( 'code:content:custom', null ), Entity::code( 'content:custom' ) );
		$this->assertSame( array( 'file:uploads:2026/12/hero.jpg', null ), Entity::file( 'uploads:2026/12/hero.jpg' ) );
		$this->assertSame( array( 'wordpress', 'file:index.php' ), Entity::file( 'wordpress:index.php' ) );
		$this->assertSame( 'akismet', Entity::plugin( 'akismet/akismet.php' ) );
		$this->assertSame( 'hello', Entity::plugin( 'hello.php' ) );
		$long = Entity::fit( 'file:uploads:' . str_repeat( 'a/', 200 ) . 'b.jpg' );
		$this->assertSame( Entity::LENGTH, mb_strlen( $long ) );
		$this->assertNotSame( $long, Entity::fit( 'file:uploads:' . str_repeat( 'a/', 200 ) . 'c.jpg' ), 'two long names stay two' );
	}

	public function test_only_the_columns_that_changed_are_named(): void {
		$this->assertSame( array( 'post_title', 'post_excerpt' ), Entity::changed( array( 'ID' => 1, 'post_title' => 'a', 'post_excerpt' => null ), array( 'ID' => 1, 'post_title' => 'b', 'post_excerpt' => '' ) ) );
	}

	public function test_a_direct_write_that_names_its_row_plainly_is_named_precisely(): void {
		$this->assertSame( array( 'post:812', 'meta:_price' ), Queries::named( "UPDATE `wp_postmeta` SET `meta_value` = '9.00' WHERE `post_id` = 812 AND `meta_key` = '_price'", 'postmeta' ) );
		$this->assertSame( array( 'user:5', "meta:it's" ), Queries::named( "DELETE FROM wp_usermeta WHERE user_id = '5' AND meta_key = 'it\\'s'", 'usermeta' ) );
		$this->assertSame( array( 'post:7', 'meta:_sku' ), Queries::named( "INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (7, '_sku', 'A, (1)')", 'postmeta' ) );
		$this->assertSame( array( 'table:postmeta', 'meta:_sku' ), Queries::named( "DELETE FROM wp_postmeta WHERE meta_key = '_sku'", 'postmeta' ), 'its key without its object: the table, with its part' );
		$this->assertSame( array( 'table:postmeta', null ), Queries::named( "UPDATE wp_postmeta SET meta_value = 'x' WHERE meta_id = 5", 'postmeta' ) );
		$this->assertSame( array( 'table:postmeta', null ), Queries::named( "UPDATE wp_postmeta SET meta_key = '_a', post_id = 3 WHERE meta_id = 5", 'postmeta' ), 'only what the WHERE names' );
		$this->assertSame( array( 'table:postmeta', null ), Queries::named( "INSERT INTO wp_postmeta (post_id, meta_key) VALUES (1, 'a'), (2, 'b')", 'postmeta' ), 'many rows: the table' );
		$this->assertSame( array( 'option:blogname', null ), Queries::named( "UPDATE `wp_options` SET `option_value` = 'x' WHERE `option_name` = 'blogname'", 'options' ) );
		$this->assertNull( Queries::named( "DELETE FROM wp_options WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'", 'options' ), 'transients only: left out' );
		$this->assertNull( Queries::named( "DELETE FROM wp_options WHERE option_name = '_transient_timeout_x'", 'options' ) );
		$this->assertSame( array( 'table:options', null ), Queries::named( "DELETE FROM wp_options WHERE option_name LIKE '_transient_%' OR option_name = 'blogname'", 'options' ) );
		$this->assertSame( array( 'table:posts', null ), Queries::named( "UPDATE wp_posts SET post_title = 'x' WHERE ID = 3", 'posts' ) );
		$this->assertSame( array( 'option:blogname', null ), Queries::named( "UPDATE wp_options SET option_value = 'x' WHERE `wp_options`.`option_name` = 'blogname' LIMIT 1", 'options' ) );
		$this->assertNull( Queries::named( "DELETE FROM wp_options WHERE option_name IN ('_transient_a', '_site_transient_b')", 'options' ) );
	}

	public function test_a_direct_write_is_named_only_when_its_where_clause_is_nothing_but_its_names(): void {
		$whole = array( 'table:options', null );
		foreach ( array(
			"DELETE FROM wp_options WHERE option_name = 'blogname' OR option_value = 'x'"                          => 'another column',
			"DELETE FROM wp_options WHERE option_name = 'a' AND autoload = 'yes'"                                 => 'AND another column',
			"DELETE FROM wp_options WHERE option_name IN (SELECT option_name FROM wp_x)"                          => 'a subquery',
			"DELETE FROM wp_options WHERE option_name = (SELECT 'a')"                                             => 'a subquery for the value',
			"DELETE FROM wp_options WHERE NOT option_name = '_transient_a'"                                       => 'NOT',
			"DELETE FROM wp_options WHERE option_name NOT LIKE '_transient_%'"                                    => 'NOT LIKE',
			"DELETE FROM wp_options WHERE option_name BETWEEN '_transient_a' AND '_transient_z'"                  => 'BETWEEN',
			"DELETE FROM wp_options WHERE LOWER(option_name) = '_transient_a'"                                    => 'a function',
			"DELETE FROM wp_options WHERE option_name = CONCAT('_transient_', 'a')"                               => 'a function for the value',
			'DELETE FROM wp_options WHERE option_name = "_transient_a"'                                          => 'a double-quoted string',
			"DELETE FROM wp_options WHERE option_name = '_transient_a' OR 1=1"                                    => 'an always-true OR',
			"INSERT INTO wp_options (option_name, option_value) SELECT '_transient_a', 'x' FROM DUAL"             => 'INSERT … SELECT',
			"INSERT INTO wp_options SELECT * FROM wp_options_backup WHERE option_name = '_transient_a'"           => 'INSERT … SELECT with a WHERE',
			"UPDATE wp_options SET option_value = (SELECT 1 FROM wp_x WHERE option_name = 'a') WHERE option_id = 3" => 'a WHERE inside the SET',
			"DELETE FROM wp_options WHERE option_name = 'a' -- AND option_name = 'b'"                             => 'a comment',
		) as $sql => $why ) {
			$this->assertSame( $whole, Queries::named( $sql, 'options' ), $why );
		}
		$meta = array( 'table:postmeta', null );
		foreach ( array(
			"DELETE FROM wp_postmeta WHERE post_id = 5 AND meta_key = '_a' AND meta_value = 'x'"                => 'another column',
			"DELETE FROM wp_postmeta WHERE post_id = 5 OR meta_key = '_a'"                                       => 'OR between object and key',
			"DELETE FROM wp_postmeta WHERE post_id IN (SELECT ID FROM wp_posts) AND meta_key = '_a'"             => 'a subquery',
			"DELETE FROM wp_postmeta WHERE meta_key IN ('_a', '_b')"                                             => 'more than one key',
			"DELETE FROM wp_postmeta WHERE post_id > 5 AND meta_key = '_a'"                                      => 'not an equality',
		) as $sql => $why ) {
			$this->assertSame( $meta, Queries::named( $sql, 'postmeta' ), $why );
		}
		$this->assertSame( array( 'post:5', 'meta:_a' ), Queries::named( "DELETE FROM wp_postmeta WHERE meta_key = '_a' AND post_id = '5'", 'postmeta' ) );
	}

	public function test_writes_are_told_from_reads_and_their_table_found(): void {
		$cases = array(
			'SELECT * FROM wp_wc_orders'                                     => null,
			'SHOW TABLES'                                                    => null,
			"INSERT INTO `wp_wc_orders` (id) VALUES (1)"                     => array( 'insert', 'wp_wc_orders' ),
			"  insert ignore into wp_x VALUES (1)"                           => array( 'insert', 'wp_x' ),
			"REPLACE INTO wp_x VALUES (1)"                                   => array( 'insert', 'wp_x' ),
			"UPDATE LOW_PRIORITY `wp_x` SET a = 1"                           => array( 'update', 'wp_x' ),
			"DELETE FROM wp_x WHERE id = 3"                                  => array( 'delete', 'wp_x' ),
			"TRUNCATE TABLE wp_x"                                            => array( 'delete', 'wp_x' ),
			"CREATE TABLE IF NOT EXISTS wp_x (id int)"                       => array( 'ddl', 'wp_x' ),
			"ALTER TABLE `db`.`wp_x` ADD c int"                              => array( 'ddl', 'wp_x' ),
			"DROP TABLE IF EXISTS wp_x"                                      => array( 'ddl', 'wp_x' ),
			"RENAME TABLE wp_x TO wp_y"                                      => array( 'ddl', 'wp_x' ),
			"CREATE TEMPORARY TABLE wp_tmp (id int)"                         => null,
			"DROP TEMPORARY TABLE wp_tmp"                                    => null,
			"START TRANSACTION"                                              => null,
			"COMMIT"                                                         => null,
			"DESCRIBE wp_x"                                                  => null,
		);
		foreach ( $cases as $sql => $want ) {
			$this->assertSame( $want, Queries::parse( $sql ), $sql );
		}
		$skip = array( 'wp_posts' => true );
		$this->assertSame( 'wc_orders', Queries::table( 'wp_wc_orders', 'wp_', $skip ) );
		$this->assertNull( Queries::table( 'wp_posts', 'wp_', $skip ), 'a table a hook records' );
		$this->assertNull( Queries::table( 'other_x', 'wp_', $skip ), "another install's" );
		$this->assertNull( Queries::table( 'wp_mw_journal', 'wp_', $skip ), "the plugin's own" );
		$this->assertNull( Queries::table( 'wp_mw_pulls', 'wp_', $skip ), "the plugin's own" );
		$this->assertSame( 'mw_other', Queries::table( 'wp_mw_other', 'wp_', $skip ), "another plugin's, named mw_" );
	}
}
