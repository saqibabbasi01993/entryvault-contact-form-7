<?php
/**
 * CF7 submission hooks – captures form data and stores it.
 *
 * @package EVCF7_Plugin
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EVCF7_Hooks
 */
class EVCF7_Hooks {

	/** @var EVCF7_Hooks */
	private static $instance = null;

	/** @return EVCF7_Hooks */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Constructor. */
	private function __construct() {
		// Fires after CF7 successfully sends the mail.
		add_action( 'wpcf7_mail_sent', array( $this, 'capture_submission' ) );
	}

	/**
	 * Capture a CF7 form submission and persist it to the database.
	 *
	 * @param WPCF7_ContactForm $contact_form The contact form instance.
	 * @return void
	 */
	public function capture_submission( $contact_form ) {
		if ( ! $contact_form instanceof WPCF7_ContactForm ) {
			return;
		}

		$form_id    = absint( $contact_form->id() );
		$submission = WPCF7_Submission::get_instance();

		if ( ! $submission ) {
			return;
		}

		// Raw posted data keyed by field tag name.
		$raw_data = $submission->get_posted_data();

		if ( empty( $raw_data ) || ! is_array( $raw_data ) ) {
			return;
		}

		// Strip internal CF7 fields (prefixed with _).
		$fields = array_filter(
			$raw_data,
			function ( $key ) {
				return strpos( $key, '_' ) !== 0;
			},
			ARRAY_FILTER_USE_KEY
		);

		/**
		 * Filter the entry data before it is saved.
		 *
		 * @since 1.0.0
		 * @param array              $fields       Field name => value pairs.
		 * @param int                $form_id      CF7 form post ID.
		 * @param WPCF7_ContactForm  $contact_form CF7 form object.
		 */
		$fields = apply_filters( 'evcf7_entry_data', $fields, $form_id, $contact_form );

		if ( empty( $fields ) ) {
			return;
		}

		$entry_id = EVCF7_Database::insert_entry( $form_id, $fields );

		if ( ! $entry_id ) {
			return;
		}

		/**
		 * Fires after an entry has been saved.
		 *
		 * @since 1.0.0
		 * @param int                $entry_id     Newly inserted entry ID.
		 * @param int                $form_id      CF7 form post ID.
		 * @param array              $fields       Saved field data.
		 * @param WPCF7_ContactForm  $contact_form CF7 form object.
		 */
		do_action( 'evcf7_after_entry_saved', $entry_id, $form_id, $fields, $contact_form );
	}
}
