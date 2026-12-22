<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\UserItems;

use Brain\Monkey\Functions;
use LearnPress\Databases\UserItemResultsDB;
use LearnPress\Databases\UserItemsDB;
use LearnPress\Models\CourseModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Models\UserItemResults\UserItemResultModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionProperty;
use stdClass;

/**
 * Unit tests for UserCourseModel::calculate_course_results().
 *
 * Strategy: the result row of learnpress_user_item_results is served from wp_cache_get
 * (or a mocked UserItemResultsDB when missing), course and progress are partial mocks.
 */
class UserCourseModelTest extends BrainMonkeyTestCase {

	/**
	 * Unique user id per test, avoid static cache_load_first collisions.
	 *
	 * @var int
	 */
	private static $user_id = 1000;

	/**
	 * Row returned by DB for find().
	 *
	 * @var stdClass|null
	 */
	private $db_row = null;

	protected function setUp(): void {
		parent::setUp();

		defined( 'LP_COURSE_ENROLLED' ) || define( 'LP_COURSE_ENROLLED', 'enrolled' );
		defined( 'LP_COURSE_FINISHED' ) || define( 'LP_COURSE_FINISHED', 'finished' );

		// UserItemResultModel::get_result() decodes via LP_Helper::json_decode().
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}

		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	protected function tearDown(): void {
		( new ReflectionProperty( UserItemResultsDB::class, '_instance' ) )->setValue( null, null );
		( new ReflectionProperty( UserItemsDB::class, '_instance' ) )->setValue( null, null );

		parent::tearDown();
	}

	/**
	 * Serve the result row from cache, or null when the row does not exist on DB.
	 *
	 * @param UserItemResultModel|null $userItemResult
	 */
	private function stub_result_row( $userItemResult ): void {
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key ) use ( $userItemResult ) {
				if ( 0 === strpos( $key, 'userModel/' ) ) {
					return Mockery::mock( UserModel::class );
				}

				if ( 0 === strpos( $key, 'userItemResultModel/' ) && $userItemResult ) {
					return $userItemResult;
				}

				return false;
			}
		);

		if ( ! $userItemResult ) {
			$wpdb = Mockery::mock();
			$wpdb->shouldReceive( 'get_row' )->andReturn( null );

			$db = Mockery::mock( UserItemResultsDB::class );
			$db->shouldReceive( 'get_query_single_row' );
			$db->shouldReceive( 'get_user_item_results' )->andReturn( 'SQL' );
			$db->wpdb = $wpdb;
			( new ReflectionProperty( UserItemResultsDB::class, '_instance' ) )->setValue( null, $db );
		}
	}

	/**
	 * Partial mock UserCourseModel: course has 2 lessons, user completed $lessons_completed.
	 *
	 * @return UserCourseModel|Mockery\MockInterface
	 */
	private function make_user_course( string $status, int $lessons_completed = 1 ) {
		$courseModel = Mockery::mock( CourseModel::class );
		$courseModel->shouldReceive( 'get_id' )->andReturn( 50 );
		$courseModel->shouldReceive( 'get_meta_value_by_key' )->andReturn( 'evaluate_lesson' );
		$courseModel->shouldReceive( 'get_passing_condition' )->andReturn( 80.0 );
		$courseModel->shouldReceive( 'count_items' )->andReturnUsing(
			function ( $type = '' ) {
				return LP_LESSON_CPT === $type || '' === $type ? 2 : 0;
			}
		);

		$count_completed                                        = new stdClass();
		$count_completed->count_status                          = $lessons_completed;
		$count_completed->{LP_LESSON_CPT . '_status_completed'} = $lessons_completed;

		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->shouldReceive( 'get_course_model' )->andReturn( $courseModel );
		$userCourseModel->shouldReceive( 'count_items_completed' )->andReturn( $count_completed );
		$userCourseModel->user_id = ++self::$user_id;
		$userCourseModel->item_id = 50;
		$userCourseModel->status  = $status;
		( new ReflectionProperty( UserCourseModel::class, 'user_item_id' ) )->setValue( $userCourseModel, 325 );

		return $userCourseModel;
	}

	public function test_calculate_course_results_finished_without_result_row_calculates_progress(): void {
		$this->stub_result_row( null );

		$results = $this->make_user_course( LP_COURSE_FINISHED )->calculate_course_results( true );

		$this->assertEquals( 50, $results['result'] );
		$this->assertSame( 0, $results['pass'] );
		$this->assertSame( 2, $results['count_items'] );
		$this->assertSame( 1, $results['completed_items'] );
	}

	public function test_calculate_course_results_finished_with_empty_result_calculates_progress(): void {
		$userItemResult = new UserItemResultModel();
		$this->stub_result_row( $userItemResult );

		$results = $this->make_user_course( LP_COURSE_FINISHED, 2 )->calculate_course_results( true );

		$this->assertEquals( 100, $results['result'] );
		$this->assertSame( 1, $results['pass'] );
	}

	public function test_calculate_course_results_finished_returns_saved_snapshot(): void {
		$userItemResult = new UserItemResultModel();
		$userItemResult->set_result(
			[
				'result' => 75,
				'pass'   => 1,
			]
		);
		$this->stub_result_row( $userItemResult );

		$userCourseModel = $this->make_user_course( LP_COURSE_FINISHED );
		$userCourseModel->shouldNotReceive( 'count_items_completed' );

		$results = $userCourseModel->calculate_course_results( true );

		$this->assertSame( 75, $results['result'] );
		$this->assertSame( 1, $results['pass'] );
	}

	public function test_calculate_course_results_not_enrolled_returns_empty_result(): void {
		$this->stub_result_row( null );

		$results = $this->make_user_course( 'purchased' )->calculate_course_results( true );

		$this->assertSame( 0, $results['result'] );
		$this->assertSame( 0, $results['count_items'] );
	}

	public function test_get_retaken_count_reads_extra_data_first(): void {
		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->set_extra_data( [ UserCourseModel::META_KEY_RETAKEN_COUNT => 3 ] );
		$userCourseModel->shouldNotReceive( 'get_meta_value_from_key' );

		$this->assertSame( 3, $userCourseModel->get_retaken_count() );
	}

	public function test_get_retaken_count_extra_data_zero_wins_over_meta(): void {
		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->set_extra_data( [ UserCourseModel::META_KEY_RETAKEN_COUNT => 0 ] );
		$userCourseModel->shouldNotReceive( 'get_meta_value_from_key' );

		$this->assertSame( 0, $userCourseModel->get_retaken_count() );
	}

	public function test_get_retaken_count_falls_back_to_meta_when_key_missing_in_extra_data(): void {
		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->set_extra_data( [ 'other_key' => 'x' ] );
		$userCourseModel->shouldReceive( 'get_meta_value_from_key' )
			->with( UserCourseModel::META_KEY_RETAKEN_COUNT, 0 )
			->andReturn( '2' );

		$this->assertSame( 2, $userCourseModel->get_retaken_count() );
	}

	public function test_get_retaken_count_falls_back_to_meta_when_extra_data_null(): void {
		$userCourseModel             = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->extra_data = null;
		$userCourseModel->shouldReceive( 'get_meta_value_from_key' )
			->with( UserCourseModel::META_KEY_RETAKEN_COUNT, 0 )
			->andReturn( 0 );

		$this->assertSame( 0, $userCourseModel->get_retaken_count() );
	}

	public function test_set_retaken_count_stores_meta_and_extra_data_keeping_other_keys(): void {
		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->set_extra_data( [ 'other_key' => 'x' ] );
		$userCourseModel->shouldReceive( 'set_meta_value_for_key' )
			->once()
			->with( UserCourseModel::META_KEY_RETAKEN_COUNT, 4 );

		$userCourseModel->set_retaken_count( 4 );

		$this->assertSame(
			[
				'other_key'                            => 'x',
				UserCourseModel::META_KEY_RETAKEN_COUNT => 4,
			],
			$userCourseModel->get_extra_data()
		);
	}

	/**
	 * Addon Random Quiz shows 5 of 20 questions: total must be 5, else user can not pass.
	 * Quiz completed: total is from result saved, not count again (admin viewing result counts 20).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider evaluate_by_question_types
	 */
	public function test_evaluate_by_question_uses_questions_user_did( string $evaluate_type, string $status, int $count, int $result_expected ): void {
		$quizPostModel = Mockery::mock( QuizPostModel::class );
		$quizPostModel->shouldReceive( 'count_questions' )->andReturn( $count );
		$quizPostModel->shouldReceive( 'get_mark' )->andReturn( $count * 2 );
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key ) use ( $quizPostModel ) {
				return false !== strpos( $key, 'quizPostModel/find/9' ) ? $quizPostModel : false;
			}
		);

		Mockery::mock( 'overload:LP_User_Items_Filter' );
		Mockery::mock( 'alias:LP_User_Items_DB' )
			->shouldReceive( 'getInstance->get_user_course_items_by_item_type' )
			->andReturn(
				[
					(object) [
						'user_item_id' => 1,
						'item_id'      => '9',
						'status'       => $status,
					],
				]
			);
		Mockery::mock( 'alias:LP_User_Items_Result_DB' )
			->shouldReceive( 'instance->get_result' )
			->once()
			->andReturn(
				[
					'question_correct' => 5,
					'question_count'   => 5,
					'user_mark'        => 10,
					'mark'             => 10,
				]
			);

		$courseModel = Mockery::mock( CourseModel::class );
		$courseModel->shouldReceive( 'get_passing_condition' )->andReturn( 80.0 );
		$courseModel->shouldReceive( 'get_section_items' )->andReturn(
			[
				(object) [
					'items' => [
						(object) [
							'id'   => '8',
							'type' => LP_LESSON_CPT,
						],
						(object) [
							'id'   => '9',
							'type' => LP_QUIZ_CPT,
						],
					],
				],
			]
		);

		$userCourseModel = Mockery::mock( UserCourseModel::class )->makePartial();
		$userCourseModel->shouldReceive( 'get_course_model' )->andReturn( $courseModel );
		$userCourseModel->shouldReceive( 'get_user_item_id' )->andReturn( 325 );

		$method = new \ReflectionMethod( UserCourseModel::class, 'evaluate_course_by_question' );
		$method->setAccessible( true );
		$result = $method->invoke( $userCourseModel, $evaluate_type );

		$this->assertEquals( $result_expected, $result['result'] );
		$this->assertSame( $result_expected >= 80 ? 1 : 0, $result['pass'] );
	}

	public function test_is_add_via_manual_reads_type_from_extra_data(): void {
		$userCourseModel = new UserCourseModel();
		$this->assertFalse( $userCourseModel->is_add_via_manual() );

		$userCourseModel->set_extra_data_by_key_value( 'other', 1 );
		$userCourseModel->set_extra_data_by_key_value( UserCourseModel::EXTRA_KEY_TYPE, UserCourseModel::TYPE_ADD_VIA_MANUAL );
		$this->assertTrue( $userCourseModel->is_add_via_manual() );
		$this->assertSame( '{"other":1,"type":"add_via_manual"}', $userCourseModel->extra_data );

		$userCourseModel->remove_add_via_manual();
		$this->assertFalse( $userCourseModel->is_add_via_manual() );
		$this->assertSame( 1, $userCourseModel->get_extra_data()['other'] );
	}

	public function test_get_extra_data_by_key_returns_value_or_default(): void {
		$userCourseModel = new UserCourseModel();
		$this->assertNull( $userCourseModel->get_extra_data_by_key( 'missing' ) );

		$userCourseModel->extra_data = 'not-json';
		$this->assertSame( 'def', $userCourseModel->get_extra_data_by_key( 'missing', 'def' ) );

		$userCourseModel->set_extra_data( [ 'zero' => 0, 'name' => 'x' ] );
		$this->assertSame( 0, $userCourseModel->get_extra_data_by_key( 'zero', 5 ) );
		$this->assertSame( 'x', $userCourseModel->get_extra_data_by_key( 'name' ) );
		$this->assertSame( 'def', $userCourseModel->get_extra_data_by_key( 'missing', 'def' ) );
	}

	/**
	 * Object cache in memory, and a DB returning $this->db_row for every lookup.
	 *
	 * @return \ArrayObject one element per query
	 */
	private function stub_find(): \ArrayObject {
		$store = [];
		Functions\when( 'wp_cache_add_non_persistent_groups' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->alias(
			static function ( $key, $group = '' ) use ( &$store ) {
				if ( 0 === strpos( $key, 'courseModel/' ) ) {
					return Mockery::mock( CourseModel::class );
				}
				if ( 0 === strpos( $key, 'userModel/' ) ) {
					return Mockery::mock( UserModel::class );
				}

				return $store[ $group ][ $key ] ?? false;
			}
		);
		Functions\when( 'wp_cache_set' )->alias(
			static function ( $key, $data, $group = '' ) use ( &$store ) {
				$store[ $group ][ $key ] = $data;

				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			static function ( $key, $group = '' ) use ( &$store ) {
				unset( $store[ $group ][ $key ] );

				return true;
			}
		);

		$queries = new \ArrayObject();
		$wpdb    = Mockery::mock();
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function () use ( $queries ) {
				$queries[] = 1;

				return $this->db_row;
			}
		);
		$db = Mockery::mock( UserItemsDB::class );
		$db->shouldReceive( 'get_query_single_row' );
		$db->shouldReceive( 'get_user_items' )->andReturn( 'SQL' );
		$db->wpdb = $wpdb;
		( new ReflectionProperty( UserItemsDB::class, '_instance' ) )->setValue( null, $db );

		return $queries;
	}

	public function test_find_not_enrolled_queries_once_when_check_cache(): void {
		$queries = $this->stub_find();

		$this->assertFalse( UserCourseModel::find( 5, 50, true ) );
		$this->assertFalse( UserCourseModel::find( 5, 50, true ) );
		$this->assertCount( 1, $queries );

		UserCourseModel::find( 5, 50 );
		$this->assertCount( 2, $queries, 'Without check cache always reads DB.' );

		UserCourseModel::find( 6, 50, true );
		$this->assertCount( 3, $queries, 'Another user is not affected.' );
	}

	public function test_find_sees_user_course_created_after_not_found(): void {
		$this->stub_find();
		$this->assertFalse( UserCourseModel::find( 5, 50, true ) );

		$this->db_row = (object) [
			'user_item_id' => 9,
			'user_id'      => 5,
			'item_id'      => 50,
		];
		UserCourseModel::clear_cache_find( 5, 50 );

		$this->assertInstanceOf( UserCourseModel::class, UserCourseModel::find( 5, 50, true ) );
	}

	public function test_clear_cache_find_removes_user_course_cached(): void {
		$this->stub_find();
		$this->db_row = (object) [
			'user_item_id' => 9,
			'user_id'      => 5,
			'item_id'      => 50,
		];
		$this->assertInstanceOf( UserCourseModel::class, UserCourseModel::find( 5, 50, true ) );

		$this->db_row = null;
		UserCourseModel::clear_cache_find( 5, 50 );

		$this->assertFalse( UserCourseModel::find( 5, 50, true ) );
	}

	public static function evaluate_by_question_types(): array {
		return [
			'questions, admin views quiz completed' => [ 'evaluate_questions', 'completed', 20, 100 ],
			'mark, admin views quiz completed'      => [ 'evaluate_mark', 'completed', 20, 100 ],
			'questions, quiz in progress'           => [ 'evaluate_questions', 'started', 20, 25 ],
			'mark, quiz in progress'                => [ 'evaluate_mark', 'started', 20, 25 ],
		];
	}
}
