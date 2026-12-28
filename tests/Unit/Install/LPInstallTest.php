<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Install;

use Brain\Monkey\Functions;
use LearnPress\Databases\DataBase;
use LearnPress\Helpers\Config;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionClass;

/**
 * Unit tests for LP_Install::__construct().
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class LPInstallTest extends BrainMonkeyTestCase {

	public function test_construct_fresh_install_does_not_alter_missing_tables(): void {
		$this->assertSame( array(), $this->get_columns_added( 'no' ) );
	}

	public function test_construct_installed_site_adds_missing_columns(): void {
		$columns = $this->get_columns_added( 'yes' );

		$this->assertContains( 'user_item_results.user_id', $columns );
		$this->assertContains( 'user_items.extra_data', $columns );
	}

	/**
	 * Run the constructor and collect the columns it tries to add.
	 *
	 * @param string $tables_installed Value of option learn_press_check_tables.
	 *
	 * @return string[]
	 */
	private function get_columns_added( string $tables_installed ): array {
		$columns = array();

		Functions\when( 'learn_press_add_user_roles' )->justReturn( null );
		Functions\when( 'get_option' )->alias(
			static function ( $name, $default_value = false ) use ( $tables_installed ) {
				$options = array(
					'learn_press_check_tables' => $tables_installed,
					'learn_press_tb_notifications_created' => 'yes',
					'learn_press_tb_mini_apps_created' => 'yes',
				);
				return $options[ $name ] ?? $default_value;
			}
		);

		$settings = Mockery::mock( 'alias:LP_Settings' );
		foreach ( array( 'thim_cache', 'courses', 'material_files', 'mcp_api_keys', 'webhooks', 'notes' ) as $table ) {
			$settings->shouldReceive( "is_created_tb_{$table}" )->andReturn( true );
		}

		$wpdb = Mockery::mock();
		$wpdb->shouldReceive( 'query' )->andReturn( true );

		$lp_db                                = Mockery::mock( DataBase::class );
		$lp_db->wpdb                          = $wpdb;
		$lp_db->tb_lp_user_items              = 'user_items';
		$lp_db->tb_lp_user_item_results       = 'user_item_results';
		$lp_db->tb_lp_question_answer_config  = 'question_answer_config';
		$lp_db->shouldReceive( 'add_col_table' )->andReturnUsing(
			static function ( $table, $column ) use ( &$columns ) {
				$columns[] = "{$table}.{$column}";
				return true;
			}
		);
		$this->set_static( DataBase::class, '_instance', $lp_db );

		$config = Mockery::mock( Config::class );
		$config->shouldReceive( 'get' )->andReturn( array( 'question_answer_config' => 'CREATE TABLE' ) );
		$this->set_static( Config::class, 'instance', $config );

		require_once LP_INC_PATH . 'class-lp-install.php';
		if ( ! class_exists( 'LearnPress', false ) ) {
			eval( 'class LearnPress { public static $time_limit_default_of_sever = 0; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		\LP_Install::instance();

		return $columns;
	}

	/**
	 * Set a non-public static property.
	 *
	 * @param string $class_name
	 * @param string $property
	 * @param mixed  $value
	 */
	private function set_static( string $class_name, string $property, $value ): void {
		$prop = ( new ReflectionClass( $class_name ) )->getProperty( $property );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}
}
