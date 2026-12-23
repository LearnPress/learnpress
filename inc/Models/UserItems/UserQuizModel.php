<?php

namespace LearnPress\Models\UserItems;

use Exception;
use LearnPress\Databases\LockDB;
use LP_Helper;
use LearnPress\Databases\UserItemsDB;
use LearnPress\Filters\UserItemsFilter;
use LearnPress\Helpers\LPDateTime;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Question\QuestionPostModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Models\UserItemMeta\UserQuizMetaModel;
use LearnPress\Models\UserItemResults\UserItemResultModel;
use LearnPress\Models\UserModel;
use LearnPress\Databases\UserItemResultsDB;
use LearnPress\Filters\UserItemResultsFilter;
use LP_Debug;
use LP_Quiz_CURD;
use LP_User_Items_Result_DB;
use stdClass;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit();

/**
 * Class UserQuizModel
 *
 * @package LearnPress/Classes
 * @version 1.0.3
 * @since 4.2.5
 */
class UserQuizModel extends UserItemModel {
	/**
	 * Item type Course
	 *
	 * @var string Item type
	 */
	public $item_type = LP_QUIZ_CPT;
	/**
	 * Ref type Order
	 *
	 * @var string
	 */
	public $ref_type = LP_COURSE_CPT;

	public const STATUS_STARTED = 'started';

	public function __construct( $data = null ) {
		parent::__construct( $data );
	}

	/**
	 * Get quiz model
	 *
	 * @return bool|QuizPostModel
	 * @since 4.2.5
	 * @version 1.0.2
	 */
	public function get_quiz_post_model() {
		$quizPostModel = false;
		$courseModel   = $this->get_course_model();
		if ( $courseModel instanceof CourseModel ) {
			$quizPostModel = $courseModel->get_item_model( $this->item_id, LP_QUIZ_CPT );
		}

		return $quizPostModel;
	}

	/**
	 * Get course model
	 *
	 * @return false|CourseModel
	 * @since 4.2.7.6
	 * @version 1.0.0
	 */
	public function get_course_model() {
		return CourseModel::find( $this->ref_id, true );
	}

	/**
	 * Get user course model
	 *
	 * @return false|UserCourseModel
	 * @since 4.2.7.6
	 * @version 1.0.0
	 */
	public function get_user_course_model() {
		return UserCourseModel::find( $this->user_id, $this->ref_id, true );
	}

	/**
	 * Get status
	 *
	 * @return string
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Get all question's ids of the quiz.
	 *
	 * @param string $context
	 *
	 * @move from LP_Quiz
	 * @return int[]
	 * @editor tungnx
	 * @version 1.0.1
	 * @since 3.2.0
	 * @deprecated 4.4.12
	 */
	public function get_question_ids( string $context = 'display' ): array {
		_deprecated_function( __METHOD__, '4.4.12' );
		return [];

		$curd         = new LP_Quiz_CURD();
		$question_ids = $curd->read_question_ids( $this->item_id, $context );
		$question_ids = apply_filters( 'learn-press/quiz/get-question-ids', $question_ids, $this->item_id, $this->ref_id, $context );
		if ( ! is_array( $question_ids ) ) {
			$question_ids = array();
		}

		return $question_ids;
	}

	/**
	 * Get time remaining when user doing assignment.
	 *
	 * @return int seconds
	 * @since 4.2.7.6
	 * @version 1.0.0
	 */
	public function get_time_remaining(): int {
		$time_remaining = 0;
		$quizPostModel  = $this->get_quiz_post_model();
		if ( ! $quizPostModel instanceof QuizPostModel ) {
			return $time_remaining;
		}

		$duration          = $quizPostModel->get_duration();
		$start_time_stamp  = strtotime( $this->get_start_time() );
		$expire_time_stamp = strtotime( '+' . $duration, $start_time_stamp );
		$time_remaining    = $expire_time_stamp - time();

		if ( $time_remaining < 0 ) {
			$time_remaining = 0;
		}

		return $time_remaining;
	}

	/**
	 * Start quiz.
	 *
	 * @throws Exception
	 * @since 4.2.5
	 * @version 1.0.1
	 */
	public function handle_start() {
		// Parallel requests must not both pass can_start() and insert two rows.
		$lock_key = "quiz_start_{$this->user_id}_{$this->ref_id}_{$this->item_id}";
		if ( ! LockDB::acquire( $lock_key ) ) {
			throw new Exception( __( 'The quiz is starting, please try again.', 'learnpress' ) );
		}

		try {
			$can_start = $this->can_start();
			if ( is_wp_error( $can_start ) ) {
				/**
				 * @var WP_Error $can_start
				 */
				throw new Exception( $can_start->get_error_message() );
			}

			$this->status     = self::STATUS_STARTED;
			$this->graduation = LP_COURSE_GRADUATION_IN_PROGRESS;
			$this->save();
		} finally {
			LockDB::release( $lock_key );
		}

		// Hook old - random quiz using.
		do_action( 'learn-press/user/quiz-started', $this->item_id, $this->ref_id, $this->user_id );
		// Hook new
		do_action( 'learn-press/user/quiz/started', $this );
	}

	/**
	 * Finish quiz.
	 *
	 * @param array $data ['answered', 'time_spend']
	 * @return array
	 * @throws Exception
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function handle_finish( array $data = [] ): array {
		$can_finish = $this->can_finish();
		if ( is_wp_error( $can_finish ) ) {
			throw new Exception( $can_finish->get_error_message() );
		}

		$answered = $data['answered'] ?? [];

		$userItemResultModel = UserItemResultModel::find_by_user_item_id(
			$this->get_user_item_id(),
			true
		);
		if ( ! $userItemResultModel instanceof UserItemResultModel ) {
			throw new Exception( __( 'Quiz result is invalid.', 'learnpress' ) );
		}

		// Merge answers saved by Instant Check.
		$questions_instant_check = $userItemResultModel->get_result_by_key( 'questions', array() );
		if ( ! empty( $questions_instant_check ) ) {
			foreach ( $questions_instant_check as $question_id => $question_answer ) {
				if ( ! empty( $question_answer['answered'] ) ) {
					$answered[ $question_id ] = $question_answer['answered'];
				}
			}
		}

		$start_time = strtotime( (string) $this->get_start_time() );
		$time_spend = $start_time > 0
			? max( 0, time() - $start_time )
			: absint( $data['time_spend'] ?? 0 );

		$quizPostModel = $this->get_quiz_post_model();
		if ( $quizPostModel instanceof QuizPostModel && class_exists( 'LP_Duration' ) ) {
			$duration = ( new \LP_Duration( $quizPostModel->get_duration() ) )->get();
			if ( $duration > 0 ) {
				$time_spend = min( $time_spend, $duration );
			}
		}

		$base_time        = $start_time > 0 ? $start_time : time();
		$this->end_time   = gmdate( LPDateTime::FORMAT_MYSQL, $base_time + $time_spend );
		$result           = $this->calculate_quiz_result( $answered );
		$this->status     = self::STATUS_COMPLETED;
		$this->graduation = $result['pass'] ? self::GRADUATION_PASSED : self::GRADUATION_FAILED;
		$this->save();

		// Get result after change data on UserItemModel and set result
		$userItemResultModel = UserItemResultModel::find_by_user_item_id( $this->get_user_item_id(), true );
		$userItemResultModel->set_result( $result );
		$userItemResultModel->save();

		do_action( 'learn-press/user/quiz-finished', $this->item_id, $this->ref_id, $this->user_id, $this );
		// @since 4.5.0
		do_action( 'learnpress/user/quiz-finished', $this );

		$result['status']   = $this->get_status();
		$result['attempts'] = $this->get_attempts();
		$result['answered'] = $result['questions'];
		$result['results']  = $result;

		return $result;
	}

	/**
	 * Retake quiz.
	 *
	 * @throws Exception
	 * @since 4.2.5
	 * @version 1.0.2
	 */
	public function handle_retake() {
		$can_retake = $this->can_retake();
		if ( is_wp_error( $can_retake ) ) {
			/**
			 * @var WP_Error $can_retake
			 */
			throw new Exception( $can_retake->get_error_message() );
		}

		// Update retaken count, extra_data is saved with save() below.
		$this->set_retaken_count( $this->get_retaken_count() + 1 );

		// Remove questions checked (for case enable instant check).
		$this->delete_meta( UserQuizMetaModel::KEY_QUESTION_CHECKED );
		//learn_press_delete_user_item_meta( $this->get_user_item_id(), '_lp_question_checked' );

		$this->status                            = self::STATUS_STARTED;
		$this->start_time                        = gmdate( LPDateTime::FORMAT_MYSQL, time() );
		$this->end_time                          = null;
		$this->graduation                        = LP_COURSE_GRADUATION_IN_PROGRESS;
		$this->must_create_new_data_table_result = 1;
		$this->save();

		// Hook old - random quiz using.
		do_action( 'learn-press/user/quiz-retried', $this->item_id, $this->ref_id, $this->user_id );
		// Hook new
		do_action( 'learn-press/user/quiz/retake', $this );
	}

	/**
	 * Check user can start quiz.
	 * If user can start quiz, return true, else return WP_Error.
	 * Set user, quiz, course, user_course and parent_id for this object.
	 *
	 * @throws Exception
	 * return bool|WP_Error
	 *
	 * @since 4.2.5
	 * @version 1.0.4
	 */
	public function can_start() {
		$can_start = true;

		$userModel = $this->get_user_model();
		if ( ! $userModel instanceof UserModel ) {
			$can_start = new WP_Error( 'user_invalid', __( 'User is invalid.', 'learnpress' ) );
		} elseif ( ! $this->get_course_model() instanceof CourseModel ) {
			$can_start = new WP_Error( 'course_invalid', __( 'Course is invalid.', 'learnpress' ) );
		} elseif ( ! $this->get_quiz_post_model() instanceof QuizPostModel ) {
			$can_start = new WP_Error( 'quiz_invalid', __( 'Quiz is invalid.', 'learnpress' ) );
		} else {
			$userQuizModel = UserQuizModel::find_user_item(
				$this->user_id,
				$this->item_id,
				$this->item_type,
				$this->ref_id,
				$this->ref_type,
				true
			);
			if ( $userQuizModel instanceof UserQuizModel ) {
				$can_start = new WP_Error(
					'quiz_started',
					__( 'You have already started the quiz.', 'learnpress' )
				);
			} else {
				// Check user, course of quiz can impact item.
				$userCourseModel = $this->get_user_course_model();
				if ( ! $userCourseModel instanceof UserCourseModel ) {
					$can_start = new WP_Error(
						'not_errol_course',
						__( 'Please enroll in the course before starting the quiz.', 'learnpress' )
					);
				} else {
					$can_impact_item = $userCourseModel->can_impact_item();
					if ( $can_impact_item instanceof WP_Error ) {
						$can_start = $can_impact_item;
					} else {
						// Set Parent id for user quiz to save DB.
						$this->parent_id = $userCourseModel->get_user_item_id();
					}
				}
			}
		}

		// Hook old.
		if ( has_filter( 'learn-press/can-start-quiz' ) ) {
			try {
				$can_start = apply_filters(
					'learn-press/can-start-quiz',
					$can_start,
					$this->item_id,
					$this->ref_id,
					$this->user_id
				);
			} catch ( Throwable $e ) {
				$can_start = new WP_Error( 'can_not_start_quiz', $e->getMessage() );
			}
		}

		// Hook can start quiz
		return apply_filters(
			'learn-press/user/can-start-quiz',
			$can_start,
			$this
		);
	}

	/**
	 * Check user can finish quiz.
	 *
	 * @return bool|WP_Error
	 * @since 4.5.0
	 * @version 1.0.1
	 */
	public function can_finish() {
		$can_finish = true;

		$userModel = $this->get_user_model();
		if ( ! $userModel instanceof UserModel ) {
			$can_finish = new WP_Error( 'user_invalid', __( 'User is invalid.', 'learnpress' ) );
		} elseif ( ! $this->get_course_model() instanceof CourseModel ) {
			$can_finish = new WP_Error( 'course_invalid', __( 'Course is invalid.', 'learnpress' ) );
		} elseif ( ! $this->get_quiz_post_model() instanceof QuizPostModel ) {
			$can_finish = new WP_Error( 'quiz_invalid', __( 'Quiz is invalid.', 'learnpress' ) );
		} else {
			$userCourseModel = $this->get_user_course_model();
			if ( ! $userCourseModel instanceof UserCourseModel ) {
				$can_finish = new WP_Error(
					'not_enrolled_course',
					__( 'User is not enrolled in the course.', 'learnpress' )
				);
			} else {
				$can_impact_quiz = $userCourseModel->can_impact_item();
				if ( $can_impact_quiz instanceof WP_Error ) {
					$can_finish = $can_impact_quiz;
				} elseif ( $this->has_finished() ) {
					$can_finish = new WP_Error(
						'quiz_finished',
						__( 'You have completed this quiz.', 'learnpress' )
					);
				} elseif ( ! $this->has_started() ) {
					$can_finish = new WP_Error(
						'quiz_not_start',
						__( 'Quiz must start.', 'learnpress' )
					);
				} else {
					$userItemResultModel = UserItemResultModel::find_by_user_item_id( $this->get_user_item_id() );
					if ( ! $userItemResultModel instanceof UserItemResultModel ) {
						$can_finish = new WP_Error(
							'quiz_result_invalid',
							__( 'Quiz result is invalid.', 'learnpress' )
						);
					}
				}
			}
		}

		return apply_filters( 'learn-press/user/can-finish-quiz', $can_finish, $this );
	}

	/**
	 * Check can retake quiz.
	 *
	 * @throws Exception
	 * @since 4.2.5
	 * @version 1.0.3
	 */
	public function can_retake() {
		$can_retake = true;

		$userModel = $this->get_user_model();
		if ( ! $userModel instanceof UserModel ) {
			$can_retake = new WP_Error( 'user_invalid', __( 'User is invalid.', 'learnpress' ) );
		} elseif ( ! $this->get_course_model() instanceof CourseModel ) {
			$can_retake = new WP_Error( 'course_invalid', __( 'Course is invalid.', 'learnpress' ) );
		} else {
			$quizPostModel = $this->get_quiz_post_model();
			if ( ! $quizPostModel instanceof QuizPostModel ) {
				$can_retake = new WP_Error( 'quiz_invalid', __( 'Quiz is invalid.', 'learnpress' ) );
			} else {
				$userCourseModel = $this->get_user_course_model();
				if ( ! $userCourseModel instanceof UserCourseModel ) {
					$can_retake = new WP_Error(
						'not_errol_course',
						__( 'Please enroll in the course before starting the quiz.', 'learnpress' )
					);
				} else {
					$can_impact_item = $userCourseModel->can_impact_item();
					if ( $can_impact_item instanceof WP_Error ) {
						$can_retake = $can_impact_item;
					} elseif ( ! $this->has_finished() ) {
						$can_retake = new WP_Error(
							'not_completed_quiz',
							__( 'You have not completed the quiz.', 'learnpress' )
						);
					} else {
						$retake_max = $quizPostModel->get_retake_count();
						if ( $retake_max != -1 && $this->get_remaining_retake() === 0 ) {
							$can_retake = new WP_Error(
								'exceed_retaken_count',
								__( 'You have exceeded the number of retakes.', 'learnpress' )
							);
						}
					}
				}
			}
		}

		// Hook can retake quiz
		return apply_filters(
			'learn-press/user/can-retake-quiz',
			$can_retake,
			$this
		);
	}

	/**
	 * Get number retake remaining.
	 *
	 * @return int
	 * @since 4.2.7.6
	 * @version 1.0.0
	 */
	public function get_remaining_retake(): int {
		$quizPostModel    = $this->get_quiz_post_model();
		$retake_max       = $quizPostModel->get_retake_count();
		$retaken_count    = $this->get_retaken_count();
		$remaining_retake = $retake_max - $retaken_count;
		if ( $remaining_retake <= 0 ) {
			$remaining_retake = 0;
		}

		return $remaining_retake;
	}

	/**
	 * Get all attempts of a quiz.
	 *
	 * @move from LP_Quiz
	 * @param int $limit
	 *
	 * @return array
	 */
	public function get_attempts( $limit = 3 ) {
		$limit = $limit ?? 3;

		$limit = absint( apply_filters( 'lp/quiz/get-attempts/limit', $limit ) );

		$results = LP_User_Items_Result_DB::instance()->get_results( $this->get_user_item_id(), $limit, true );
		$output  = array();

		if ( ! empty( $results ) ) {
			foreach ( $results as $result ) {
				if ( $result && is_string( $result ) ) {
					$result = json_decode( $result );

					unset( $result->questions );

					$output[] = $result;
				}
			}
		}

		return $output;
	}

	/**
	 * Get number retaken count.
	 *
	 * Read from column extra_data (table learnpress_user_items) first,
	 * if not exists fallback to user item meta (old data).
	 *
	 * @move from LP_Quiz
	 * @return integer
	 * @version 1.0.2
	 */
	public function get_retaken_count(): int {
		$count = $this->get_extra_data_by_key( UserQuizMetaModel::KEY_RETAKEN_COUNT );
		if ( null === $count ) {
			$count = $this->get_meta_value_from_key( UserQuizMetaModel::KEY_RETAKEN_COUNT, 0 );
		}

		return absint( $count );
	}

	/**
	 * Set retaken count of user quiz.
	 * Store on user item meta and column extra_data with the same key.
	 *
	 * Meta is saved immediately, extra_data is saved when call save().
	 *
	 * @param int $count
	 *
	 * @return void
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function set_retaken_count( int $count ) {
		$this->set_meta_value_for_key( UserQuizMetaModel::KEY_RETAKEN_COUNT, $count );
		$this->set_extra_data_by_key_value( UserQuizMetaModel::KEY_RETAKEN_COUNT, $count );
	}

	/**
	 * Get all questions user has already used "Check"
	 * @move from LP_Quiz
	 *
	 * @return array
	 */
	public function get_checked_questions(): array {
		$value_str = $this->get_meta_value_from_key( UserQuizMetaModel::KEY_QUESTION_CHECKED, [] );
		$value     = LP_Helper::maybe_unserialize( $value_str );

		if ( $value ) {
			$value = (array) $value;
		} else {
			$value = array();
		}

		return $value;
	}

	/**
	 * Mark a question as checked.
	 *
	 * @param int $question_id
	 *
	 * @return void
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function save_questions_instant_checked( int $question_id ) {
		$checked_questions = $this->get_checked_questions();

		if ( ! in_array( $question_id, $checked_questions, true ) ) {
			$checked_questions[] = $question_id;
			$this->set_meta_value_for_key( UserQuizMetaModel::KEY_QUESTION_CHECKED, $checked_questions );
		}
	}

	/**
	 * Check user can instantly check a question.
	 *
	 * @param int $question_id
	 *
	 * @return bool|WP_Error
	 * @since 4.5.0
	 * @version 1.0.2
	 */
	public function can_check_instant_answer( int $question_id = 0 ) {
		// Only an attempt in progress can be checked, check on a completed attempt will rewrite its result saved.
		if ( ! $this->has_started() ) {
			return new WP_Error( 'quiz_not_started', __( 'The quiz is not in progress.', 'learnpress' ) );
		}

		$quizPostModel = $this->get_quiz_post_model();
		if ( ! $quizPostModel instanceof QuizPostModel ) {
			return new WP_Error( 'quiz_invalid', __( 'Quiz is invalid', 'learnpress' ) );
		}

		if ( ! $quizPostModel->has_instant_check() ) {
			return new WP_Error( 'instant_check_disable', __( 'Instant check is disable', 'learnpress' ) );
		}

		// Same as finish quiz: user must be enrolled and course can impact item (not finished, not expired).
		$userCourseModel = $this->get_user_course_model();
		if ( ! $userCourseModel instanceof UserCourseModel ) {
			return new WP_Error( 'not_enrolled_course', __( 'User is not enrolled in the course.', 'learnpress' ) );
		}

		$can_impact_item = $userCourseModel->can_impact_item();
		if ( $can_impact_item instanceof WP_Error ) {
			return $can_impact_item;
		}

		if ( in_array( $question_id, $this->get_checked_questions() ) ) {
			return new WP_Error( 'already_checked', __( 'This question is already selected', 'learnpress' ) );
		}

		return apply_filters(
			'learn-press/user/can-instant-check-quiz',
			true,
			$question_id,
			$this
		);
	}

	/**
	 * Instant check question.
	 * Result saved has only the question checking and the questions checked before.
	 *
	 * @param int $question_id
	 * @param mixed $answered
	 *
	 * @return array
	 * @throws Exception
	 * @since 4.5.0
	 * @version 1.0.2
	 */
	public function instant_check_question( int $question_id, $answered = null ): array {
		$questionPostModel = QuestionPostModel::find( $question_id, true );
		if ( ! $questionPostModel ) {
			throw new Exception( __( 'The question is invalid!', 'learnpress' ) );
		}

		$can_check = $this->can_check_instant_answer( $question_id );
		if ( is_wp_error( $can_check ) ) {
			throw new Exception( $can_check->get_error_message() );
		} elseif ( ! $can_check ) {
			throw new Exception( __( 'Cannot check the answer to the question.', 'learnpress' ) );
		}

		// Questions checked before, can_check_instant_answer() ensures the question checking is not one of them.
		$questions_checked = array_map( 'absint', $this->get_checked_questions() );

		$answered_check = array(
			'instant_check' => 1,
			$question_id    => $answered,
		);

		$user_item_id        = $this->get_user_item_id();
		$userItemResultModel = $user_item_id ? UserItemResultModel::find_by_user_item_id( $user_item_id, true ) : false;

		// Answers of questions checked before, they are calculated again with the question checking.
		if ( $userItemResultModel instanceof UserItemResultModel ) {
			$questions_result = $this->filter_questions_checked(
				$userItemResultModel->get_result_by_key( 'questions', array() ),
				$questions_checked
			);

			foreach ( $questions_result as $question_checked_id => $question_result ) {
				$answered_checked = $question_result['answered'] ?? '';
				if ( ! empty( $answered_checked ) ) {
					$answered_check[ $question_checked_id ] = $answered_checked;
				}
			}
		}

		$result_answer = $this->calculate_quiz_result( $answered_check );

		// calculate_quiz_result() returns all questions of quiz, keep only questions checked, not leak the others.
		$questions_checked[]        = $question_id;
		$result_answer['questions'] = $this->filter_questions_checked(
			$result_answer['questions'] ?? array(),
			$questions_checked
		);

		if ( $userItemResultModel instanceof UserItemResultModel ) {
			$userItemResultModel->set_result( $result_answer );
			$userItemResultModel->save();
			$this->save_questions_instant_checked( $question_id );
		} elseif ( $user_item_id ) {
			throw new Exception( __( 'Quiz result is invalid.', 'learnpress' ) );
		}

		$checked = array(
			'answered' => $answered,
			'mark'     => $result_answer['questions'][ $question_id ]['mark'] ?? 0,
			'correct'  => $result_answer['questions'][ $question_id ]['correct'] ?? false,
		);

		return $checked;
	}

	/**
	 * Remove question snapshots from a quiz result before sending it to the client.
	 *
	 * The snapshot holds answers_config (with is_true = correct answer) and meta_data of each question.
	 * It is only for storage and server-side rendering of the review (that respects quiz settings),
	 * it must never be returned by REST/JWT APIs, because it discloses the answer key of the quiz.
	 *
	 * Handles keys 'questions', 'answered' and nested 'results' (shape returned by handle_finish()).
	 *
	 * @param array $result
	 *
	 * @return array
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public static function remove_questions_snapshot( array $result ): array {
		foreach ( array( 'questions', 'answered' ) as $key ) {
			if ( empty( $result[ $key ] ) || ! is_array( $result[ $key ] ) ) {
				continue;
			}

			foreach ( $result[ $key ] as $question_id => $question_result ) {
				if ( is_array( $question_result ) ) {
					unset( $result[ $key ][ $question_id ]['questionSnapshot'] );
				} elseif ( is_object( $question_result ) ) {
					unset( $result[ $key ][ $question_id ]->questionSnapshot );
				}
			}
		}

		if ( ! empty( $result['results'] ) && is_array( $result['results'] ) ) {
			$result['results'] = self::remove_questions_snapshot( $result['results'] );
		}

		return $result;
	}

	/**
	 * Keep only results of questions user has checked (instant check), drop the other questions.
	 * Result of quiz when doing must not hold questions not checked yet.
	 *
	 * @param array $questions [ question_id => [ answered, mark, correct ] ]
	 * @param array $question_ids_checked
	 *
	 * @return array same shape as $questions
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function filter_questions_checked( array $questions, array $question_ids_checked ): array {
		$question_ids_checked = array_map( 'absint', $question_ids_checked );

		return array_intersect_key( $questions, array_flip( $question_ids_checked ) );
	}

	/**
	 * Get result when user completed quiz.
	 *
	 * @move from LP_Quiz
	 * @return array
	 */
	public function get_result(): array {
		$result = array(
			'questions'         => array(),
			'mark'              => 0,
			'user_mark'         => 0,
			'minus_point'       => 0,
			'question_count'    => 0,
			'question_empty'    => 0,
			'question_answered' => 0,
			'question_wrong'    => 0,
			'question_correct'  => 0,
			'status'            => '',
			'result'            => 0,
			'time_spend'        => '',
			'passing_grade'     => '',
			'pass'              => 0,
		);

		try {
			$userQuizResultModel = UserItemResultModel::find_by_user_item_id( $this->get_user_item_id(), true );
			if ( $userQuizResultModel instanceof UserItemResultModel ) {
				// Quiz just started has no result yet, or only questions of instant check.
				$result_saved = $userQuizResultModel->get_result();
				if ( is_array( $result_saved ) ) {
					$result = array_merge( $result, $result_saved );
				}
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $result;
	}

	/**
	 * Calculate result of quiz.
	 * @move from LP_Quiz
	 * @param array $answered [question_id => answered, 'instant_check' => 0]
	 *
	 * @return array
	 * @throws Exception
	 * @version 1.0.0
	 * @since 4.2.5
	 */
	public function calculate_quiz_result( array $answered ): array {
		$result = array(
			'questions'         => array(),
			'mark'              => 0,
			'user_mark'         => 0,
			'minus_point'       => 0,
			'question_count'    => 0,
			'question_empty'    => 0,
			'question_answered' => 0,
			'question_wrong'    => 0,
			'question_correct'  => 0,
			'status'            => '',
			'result'            => 0,
			'time_spend'        => '',
			'passing_grade'     => '',
			'pass'              => 0,
		);

		$quizPostModel = $this->get_quiz_post_model();
		if ( ! $quizPostModel instanceof QuizPostModel ) {
			return $result;
		}

		$question_ids             = $quizPostModel->get_question_ids();
		$result['mark']           = $quizPostModel->get_mark();
		$result['question_count'] = $quizPostModel->count_questions();
		$result['time_spend']     = $this->get_time_spend();
		$result['passing_grade']  = $quizPostModel->get_passing_grade();

		foreach ( $question_ids as $question_id ) {
			// $questionPostModel = QuestionPostModel::find( $question_id, true );
			// Temporary not get cache for case of QuestionSortingChoiceModel, when addon sorting choice update for this model will use cache again
			$questionPostModel = QuestionPostModel::find( $question_id );
			if ( ! $questionPostModel instanceof QuestionPostModel ) {
				continue;
			}

			if ( $questionPostModel->is_legacy_answer_type() ) {
				$answers_config = $questionPostModel->get_answers_for_legacy_type();
			} else {
				$answers_config = $questionPostModel->get_answers_config();
			}

			$questionPostModel->get_all_metadata();
			$point = floatval( $questionPostModel->get_mark() );

			// Set question snapshot, for case get question from this, not query question present, if question deleted still keep info
			$questionSnapShort                   = [];
			$questionSnapShort['ID']             = $questionPostModel->get_id();
			$questionSnapShort['question_type']  = $questionPostModel->get_type();
			$questionSnapShort['post_title']     = $questionPostModel->post_title;
			$questionSnapShort['post_content']   = $questionPostModel->post_content;
			$questionSnapShort['meta_data']      = (array) $questionPostModel->get_all_metadata();
			$questionSnapShort['answers_config'] = json_decode( json_encode( $answers_config ), true );
			// End set question snapshot

			$result['questions'][ $question_id ]                     = array();
			$result['questions'][ $question_id ]['questionSnapshot'] = $questionSnapShort;
			$result['questions'][ $question_id ]['answered']         = $answered[ $question_id ] ?? '';

			if ( isset( $answered[ $question_id ] ) ) { // User's answer
				++$result['question_answered'];

				$check = $questionPostModel->check( $answered[ $question_id ] );
				$point = apply_filters(
					'learn-press/user/calculate-quiz-result/point',
					$point,
					$questionPostModel,
					$check
				);
				if ( $check['correct'] ) {
					++$result['question_correct'];
					$result['user_mark'] += $point;

					$result['questions'][ $question_id ]['correct'] = true;
					$result['questions'][ $question_id ]['mark']    = $point;
				} else {
					if ( $quizPostModel->has_negative_marking() ) {
						$result['user_mark']   -= $point;
						$result['minus_point'] += $point;
					}
					++$result['question_wrong'];

					$result['questions'][ $question_id ]['correct'] = false;
					$result['questions'][ $question_id ]['mark']    = 0;
				}
			} elseif ( ! array_key_exists( 'instant_check', $answered ) ) { // User skip question
				if ( $quizPostModel->has_minus_skip_questions() ) {
					$result['user_mark']   -= $point;
					$result['minus_point'] += $point;
				}
				++$result['question_empty'];

				$result['questions'][ $question_id ]['correct'] = false;
				$result['questions'][ $question_id ]['mark']    = 0;
			}

			// Submit quiz: options has result of user's answer, correct answer only when option "Show the correct answer" enabled.
			// Comment this code, code only use for API LP_Jwt_Quiz_V1_Controller::submit_quiz -> LP_REST_Users_Controller::submit_quiz
			/*if ( ! array_key_exists( 'instant_check', $answered ) ) {
				if ( $quizPostModel->has_instant_check() ) {
					$result['questions'][ $question_id ]['explanation'] = $questionPostModel->get_explanation();
				}

				$result['questions'][ $question_id ]['options'] = learn_press_get_question_options_for_js(
					$questionPostModel,
					array(
						'include_is_true'     => true,
						'show_correct_answer' => $quizPostModel->has_show_correct_review(),
						'answer'              => $answered[ $question_id ] ?? '',
					)
				);
			}*/
		}

		if ( $result['user_mark'] < 0 ) {
			$result['user_mark'] = 0;
		}

		if ( $result['user_mark'] > 0 && $result['mark'] > 0 ) {
			$result['result'] = round( $result['user_mark'] * 100 / $result['mark'], 2, PHP_ROUND_HALF_DOWN );
		}

		$passing_grade = $quizPostModel->get_passing_grade();
		if ( $result['result'] >= $passing_grade ) {
			$result['pass'] = 1;
		} else {
			$result['pass'] = 0;
		}

		return $result;
	}

	/**
	 * Get string time spend.
	 *
	 * @return string
	 */
	public function get_time_spend(): string {
		$interval = $this->get_total_timestamp_completed();
		if ( empty( $interval ) ) {
			return '--:--';
		}

		return gmdate( 'H:i:s', $interval );
	}

	/**
	 * Get history user did quiz.
	 *
	 * @param int $limit
	 *
	 * @return array
	 * @version 1.0.2
	 * @since 4.2.7.6
	 */
	public function get_history( int $limit = 3 ): array {
		$history = array();

		try {
			$filter                  = new UserItemResultsFilter();
			$filter->user_id         = $this->user_id;
			$filter->item_id         = $this->item_id;
			$filter->item_type       = $this->item_type;
			$filter->ref_id          = $this->ref_id;
			$filter->ref_type        = $this->ref_type;
			$filter->order_by        = UserItemsFilter::COL_END_TIME;
			$filter->order           = 'DESC';
			$filter->limit           = $limit + 1;
			$filter->run_query_count = false;

			$results = UserItemResultsDB::getInstance()->get_user_item_results( $filter );

			if ( ! empty( $results ) ) {
				// Remove the most recent result from the history list.
				array_shift( $results );

				foreach ( $results as $result ) {
					$user_item_result = new UserItemResultModel( $result );
					$result_data      = $user_item_result->get_result();
					$history[]        = $result_data;
				}
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $history;
	}

	/**
	 * Check has finished
	 *
	 * @return bool
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function has_started(): bool {
		return $this->get_status() === self::STATUS_STARTED;
	}

	/**
	 * Check has finished
	 *
	 * @return bool
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function has_finished(): bool {
		return $this->get_status() === self::STATUS_COMPLETED;
	}
}
