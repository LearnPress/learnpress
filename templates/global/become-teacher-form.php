<?php
/**
 * Template for displaying the form let user fill out their information to become a teacher.
 *
 * This template can be overridden by copying it to yourtheme/learnpress/global/become-teacher-form.php.
 *
 * @author  ThimPress
 * @package  Learnpress/Templates
 * @version  4.1.5.2
 */

use LearnPress\Helpers\Template;

defined( 'ABSPATH' ) || exit();

$user = learn_press_get_current_user();
// Security: do not refill from $_POST, and neutralize shortcode brackets: Elementor output passes through do_shortcode().
$bat_name  = Template::neutralize_shortcode_brackets( esc_attr( $user->get_display_name() ) );
$bat_email = Template::neutralize_shortcode_brackets( esc_attr( $user->get_email() ) );
?>

<div id="learn-press-become-teacher-form" class="become-teacher-form learn-press-form">
	<?php if ( ! empty( $title ) ) : ?>
		<h3><?php echo esc_html( $title ); ?></h3>
	<?php endif ?>

	<form name="become-teacher-form" method="post" enctype="multipart/form-data" action="">
		<?php if ( ! empty( $description ) ) : ?>
			<p class="become-teacher-form__description"><?php echo wp_kses_post( $description ); ?></p>
		<?php endif ?>

		<ul class="become-teacher-fields form-fields">
			<?php do_action( 'learnpress/become-a-teacher/before-form' ); ?>

				<li class="form-field">
					<label for="bat_name"><?php esc_html_e( 'Name', 'learnpress' ); ?></label>
					<input type="text" name="bat_name" required placeholder="<?php esc_attr_e( 'Your name', 'learnpress' ); ?>" value="<?php echo $bat_name; ?>">
				</li>
				<li class="form-field">
					<label for="bat_email"><?php esc_html_e( 'Email', 'learnpress' ); ?></label>
					<input type="email" name="bat_email" required placeholder="<?php esc_attr_e( 'Your email address', 'learnpress' ); ?>" value="<?php echo $bat_email; ?>">
				</li>
				<li class="form-field">
					<label for="bat_phone"><?php esc_html_e( 'Phone', 'learnpress' ); ?></label>
					<input type="text" name="bat_phone" placeholder="<?php esc_attr_e( 'Your phone number', 'learnpress' ); ?>">
				</li>
				<li class="form-field">
					<label for="bat_message"><?php esc_html_e( 'Message', 'learnpress' ); ?></label>
					<textarea name="bat_message" placeholder="<?php esc_attr_e( 'Your message', 'learnpress' ); ?>"></textarea>
				</li>

			<?php do_action( 'learnpress/become-a-teacher/after-form' ); ?>

		</ul>

		<input type="hidden" name="request-become-a-teacher-nonce" value="<?php echo wp_create_nonce( 'request-become-a-teacher' ); ?>">

		<button type="submit" data-text="<?php echo ! empty( $submit_button_process_text ) ? esc_attr( $submit_button_process_text ) : esc_attr__( 'Submitting', 'learnpress' ); ?>">
			<?php echo ! empty( $submit_button_text ) ? esc_html( $submit_button_text ) : esc_html__( 'Submit', 'learnpress' ); ?>
		</button>
	</form>
</div>
