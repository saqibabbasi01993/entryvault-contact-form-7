<?php
/**
 * Export handler – CFDB7-compatible CSV + JSON download.
 *
 * CSV column order: Id, Date, Status, Name, Email, Subject, Message [, extras…]
 * This matches CFDB7's export format exactly for round-trip compatibility.
 *
 * fwrite() / fclose() notes
 * -------------------------
 * WPCS flags fwrite() and fclose() as "file system operations" even when the
 * stream is php://output (an HTTP response stream, not a disk file). WP_Filesystem
 * is the correct alternative for reading and writing files on disk, but it has no
 * equivalent for streaming data directly to the browser. The phpcs:ignore comments
 * below are therefore intentional and correct; they are scoped to the minimum
 * number of lines and include the rule name and a plain-English justification.
 *
 * @package EVCF7_Plugin
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EVCF7_Export
 */
class EVCF7_Export {

	/** Entries loaded per batch while exporting. */
	const BATCH = 500;

	/** @var EVCF7_Export|null */
	private static $instance = null;

	/**
	 * Return singleton instance.
	 *
	 * @return EVCF7_Export
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Constructor. */
	private function __construct() {
		add_action( 'admin_init', array( $this, 'handle' ) );
	}

	/**
	 * Handle an export request (fires on admin_init).
	 *
	 * @return void
	 */
	public function handle() {
		// Only act when our trigger parameter is present.
		if ( ! isset( $_GET['evcf7_export'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below before any action
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'entryvault-contact-form-7' ) );
		}

		// Verify nonce before reading any other parameters.
		if (
			! isset( $_GET['_wpnonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'evcf7_export' )
		) {
			wp_die( esc_html__( 'Security check failed.', 'entryvault-contact-form-7' ) );
		}

		// All reads below are safe: nonce verified, capability checked.
		$format = sanitize_key( $_GET['evcf7_export'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above
		$fid    = isset( $_GET['fid'] ) ? EVCF7_Admin::read_fid( wp_unslash( $_GET['fid'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; read_fid() sanitizes ('none' = entries without a form)

		$args = array(
			'form_id'   => $fid,
			'status'    => isset( $_GET['status'] )    ? sanitize_key( $_GET['status'] )                         : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above
			'date_from' => isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above
			'date_to'   => isset( $_GET['date_to'] )   ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) )   : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above
			'search'    => isset( $_GET['s'] )          ? sanitize_text_field( wp_unslash( $_GET['s'] ) )         : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above
		);

		/*
		 * The date filter on the Entries screen is in the site time zone
		 * (since 1.4.3), so the export reads it the same way and always
		 * contains exactly the entries the admin sees in the list.
		 */
		$args['dates_local'] = true;

		if ( 'csv' === $format ) {
			$this->stream_csv( $args );
		} elseif ( 'json' === $format ) {
			$this->stream_json( $args );
		} else {
			wp_die( esc_html__( 'Unknown export format.', 'entryvault-contact-form-7' ) );
		}
	}

	/**
	 * Call $callback for every matching entry, newest first, loading 500
	 * entries (and their meta) at a time so memory use stays flat however
	 * many entries are exported.
	 *
	 * @since 1.4.3
	 * @param array    $args     Filter arguments.
	 * @param callable $callback Receives one entry object (with ->fields).
	 * @return void
	 */
	private function each_entry( array $args, $callback ) {
		$after = null;
		do {
			$batch = EVCF7_Database::get_export_batch( $args, $after, self::BATCH );
			foreach ( $batch as $entry ) {
				call_user_func( $callback, $entry );
			}
			if ( $batch ) {
				$after = end( $batch );
				flush();
			}
		} while ( count( $batch ) === self::BATCH );
	}

	/**
	 * Protect a CSV cell against formula injection (CWE-1236).
	 *
	 * Values that a spreadsheet would run as a formula (starting with =, +,
	 * -, @, tab or carriage return) get a leading apostrophe. A value that
	 * already starts with apostrophes followed by one of those characters
	 * gets one more, so the importer (which removes exactly one) restores
	 * every value exactly. Filter `evcf7_csv_escape_formulas` (default true)
	 * turns this off.
	 *
	 * @since 1.4.3
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function escape_formula( $value ) {
		$value = (string) $value;
		if ( '' !== $value && preg_match( '/^\'*[=+\-@\t\r]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Form title as plain text for JSON and REST output. get_the_title()
	 * returns HTML, so "Contact & Sales" came out as "Contact &#038; Sales".
	 *
	 * @since 1.4.5
	 * @param int $form_id Form ID.
	 * @return string '' when the form does not exist.
	 */
	public static function plain_form_title( $form_id ) {
		return $form_id ? html_entity_decode( get_the_title( $form_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	/* -----------------------------------------------------------------------
	 * CSV output
	 * -------------------------------------------------------------------- */

	/**
	 * Stream a CFDB7-compatible CSV file to the browser.
	 *
	 * We open php://output (an HTTP response stream) and write to it directly
	 * using fopen/fwrite/fputcsv/fclose. WP_Filesystem is not used because it
	 * is designed for disk I/O and provides no method for writing to an HTTP
	 * response stream. The phpcs:ignore comments are intentional; the WPCS rule
	 * WordPress.WP.AlternativeFunctions.file_system_operations_fwrite and _fclose
	 * does not apply to php://output streams.
	 *
	 * @param array $args Filter arguments.
	 * @return void
	 */
	private function stream_csv( array $args ) {
		// Build ordered list of field names (standard CF7 fields first).
		$standard   = array( 'your-name', 'name', 'your-email', 'email', 'your-subject', 'subject', 'your-message', 'message' );
		$all_fields = array_fill_keys( EVCF7_Database::get_field_names( $args ), true );

		uksort(
			$all_fields,
			function ( $a, $b ) use ( $standard ) {
				$ai = array_search( $a, $standard, true );
				$bi = array_search( $b, $standard, true );
				if ( false !== $ai && false !== $bi ) { return $ai - $bi; }
				if ( false !== $ai ) { return -1; }
				if ( false !== $bi ) { return 1; }
				return strcmp( $a, $b );
			}
		);

		$field_names = array_keys( $all_fields );

		// CFDB7-compatible human labels for the header row.
		$label_map = array(
			'your-name'    => 'Name',
			'your-email'   => 'Email',
			'your-subject' => 'Subject',
			'your-message' => 'Message',
			'name'         => 'Name',
			'email'        => 'Email',
			'subject'      => 'Subject',
			'message'      => 'Message',
		);

		/*
		 * Every column needs its own header (since 1.4.3). When two fields
		 * would get the same label (for example `your-name` and `name` both
		 * become "Name"), the first keeps the label and the others use their
		 * field name, which the importer maps back to the same field.
		 */
		$header = array( 'Id', 'Date', 'Status' );
		$used   = array( 'id' => true, 'date' => true, 'status' => true );
		foreach ( $field_names as $field ) {
			$label = isset( $label_map[ $field ] ) ? $label_map[ $field ] : ucwords( str_replace( '-', ' ', $field ) );
			if ( isset( $used[ strtolower( $label ) ] ) ) {
				$label = $field;
			}
			$used[ strtolower( $label ) ] = true;
			$header[]                      = $label;
		}

		$escape = (bool) apply_filters( 'evcf7_csv_escape_formulas', true );

		// Field names can come from the visitor, so the header row needs the
		// same protection as the values (since 1.4.5).
		if ( $escape ) {
			$header = array_map( array( __CLASS__, 'escape_formula' ), $header );
		}

		// Send HTTP headers before any output.
		$filename = 'cf7-entries-' . gmdate( 'Y-m-d' ) . '.csv';
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		/*
		 * Open php://output for writing.
		 * phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		 * Reason: php://output is an HTTP response stream, not a disk file.
		 * WP_Filesystem has no method for streaming data to the browser.
		 */
		$handle = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		// Write UTF-8 BOM so Excel opens the file with correct encoding.
		// Reason: Writing to php://output (HTTP stream), not a filesystem file.
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		/*
		 * No escape character (since 1.4.5). With PHP's default backslash, a
		 * quote after a backslash is not doubled, so Excel and Google Sheets
		 * end the cell there: the columns shift, and the rest of the value
		 * can start a new cell with a formula. The importer reads both kinds
		 * of file (see EVCF7_Importer::csv_escape_char()).
		 */
		fputcsv( $handle, $header, ',', '"', '' );

		$this->each_entry(
			$args,
			function ( $entry ) use ( $handle, $field_names, $escape ) {
				// A CFDB7 Id is always a number; anything else was not written by the importer.
				$cfdb7_id = isset( $entry->fields['_cfdb7_id'] ) ? (string) $entry->fields['_cfdb7_id'] : '';

				$row = array(
					ctype_digit( $cfdb7_id ) ? $cfdb7_id : $entry->id,
					$entry->created_at,
					$entry->status,
				);
				foreach ( $field_names as $field ) {
					$value = isset( $entry->fields[ $field ] ) ? $entry->fields[ $field ] : '';
					$row[] = $escape ? self::escape_formula( $value ) : $value;
				}
				fputcsv( $handle, $row, ',', '"', '' );
			}
		);

		// Reason: Closing the php://output HTTP stream, not a filesystem file.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		exit;
	}

	/* -----------------------------------------------------------------------
	 * JSON output
	 * -------------------------------------------------------------------- */

	/**
	 * Stream a JSON file to the browser.
	 *
	 * @param array $args Filter arguments.
	 * @return void
	 */
	private function stream_json( array $args ) {
		$filename = 'cf7-entries-' . gmdate( 'Y-m-d' ) . '.json';
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		/*
		 * Streamed item by item (since 1.4.3). Each item is pretty-printed on
		 * its own and indented one level, which gives exactly the same bytes
		 * as pretty-printing the whole array at once.
		 */
		$titles = array();
		$count  = 0;

		$this->each_entry(
			$args,
			function ( $entry ) use ( &$titles, &$count ) {
				$fields = isset( $entry->fields ) ? $entry->fields : array();

				// Remove internal underscore-prefixed fields from the output.
				$public_fields = array();
				foreach ( $fields as $key => $value ) {
					if ( '_' !== substr( $key, 0, 1 ) ) {
						$public_fields[ $key ] = $value;
					}
				}

				$form_id = (int) $entry->form_id;
				if ( ! array_key_exists( $form_id, $titles ) ) {
					$titles[ $form_id ] = self::plain_form_title( $form_id ) ?: null;
				}

				$item = array(
					'id'           => (int) $entry->id,
					'cfdb7_id'     => isset( $fields['_cfdb7_id'] ) ? (int) $fields['_cfdb7_id'] : null,
					'form_id'      => $form_id,
					'form_title'   => $titles[ $form_id ],
					'status'       => $entry->status,
					'submitted_on' => $entry->created_at,
					'fields'       => (object) $public_fields,
				);

				$json = wp_json_encode( $item, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
				if ( false === $json ) {
					return;
				}

				echo ( 0 === $count ? "[\n" : ",\n" ) . '    ' . str_replace( "\n", "\n    ", $json ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file download (Content-Type application/json), encoded by wp_json_encode().
				++$count;
			}
		);

		echo 0 === $count ? '[]' : "\n]";
		exit;
	}
}
