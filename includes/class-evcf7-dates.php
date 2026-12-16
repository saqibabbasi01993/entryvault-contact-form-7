<?php
/**
 * Date helpers.
 *
 * Entries store `created_at` in UTC (current_time( 'mysql', true )). Since
 * 1.4.3 the admin screens show it in the site time zone and the admin date
 * filters are read as site-local dates.
 *
 * Entries imported from a CSV before 1.4.3 kept the file's date exactly as
 * written (CFDB7 writes site-local time), so their stored value is not UTC.
 * Those entries are recognised by a `_cfdb7_id` meta row without the
 * `_evcf7_date_utc` marker, and are shown exactly as stored, as before.
 * Nothing stored is ever rewritten.
 *
 * @package EVCF7_Plugin
 * @since   1.4.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EVCF7_Dates
 */
class EVCF7_Dates {

	/** Meta key marking an imported entry whose created_at is UTC. */
	const UTC_MARKER = '_evcf7_date_utc';

	/**
	 * Whether an entry's stored created_at is UTC.
	 *
	 * @param array $fields The entry's meta (field_name => value), including internal keys.
	 * @return bool
	 */
	public static function stored_as_utc( array $fields ) {
		if ( ! isset( $fields['_cfdb7_id'] ) ) {
			return true; // Captured from a form, or imported without an Id.
		}
		return isset( $fields[ self::UTC_MARKER ] );
	}

	/**
	 * Format an entry's date for display in the site time zone.
	 *
	 * @param string $created_at Stored value (Y-m-d H:i:s).
	 * @param array  $fields     The entry's meta, used to recognise pre-1.4.3 imports.
	 * @param string $format     PHP date format. Default Y-m-d H:i:s, the layout
	 *                           the admin screens used before 1.4.3.
	 * @return string
	 */
	public static function display( $created_at, array $fields = array(), $format = 'Y-m-d H:i:s' ) {
		$created_at = (string) $created_at;
		if ( '' === $created_at || 0 === strpos( $created_at, '0000-00-00' ) ) {
			return $created_at;
		}
		if ( '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}

		$tz = self::stored_as_utc( $fields ) ? new DateTimeZone( 'UTC' ) : wp_timezone();
		$dt = date_create_immutable( $created_at, $tz );
		if ( ! $dt ) {
			return $created_at;
		}

		return wp_date( $format, $dt->getTimestamp() );
	}

	/**
	 * Convert a site-local date (Y-m-d) to the UTC start of that day, or of
	 * the next day when $end is true (exclusive upper bound).
	 *
	 * @param string $date Y-m-d in the site time zone.
	 * @param bool   $end  Return the start of the following day.
	 * @return string UTC Y-m-d H:i:s, or '' when the date is not valid.
	 */
	public static function local_day_to_utc( $date, $end = false ) {
		$date = substr( trim( (string) $date ), 0, 10 );
		$dt   = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date ) {
			return '';
		}
		if ( $end ) {
			$dt = $dt->modify( '+1 day' );
		}
		return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Parse a date from an imported CSV and return it in UTC.
	 *
	 * @param string $value     Date text from the file.
	 * @param bool   $file_utc  True when the file's dates are UTC (EntryVault export),
	 *                          false when they are site-local (CFDB7 export).
	 * @return string UTC Y-m-d H:i:s, or '' when the text is not a recognised date.
	 */
	public static function import_to_utc( $value, $file_utc ) {
		$value = trim( (string) $value );
		$tz    = $file_utc ? new DateTimeZone( 'UTC' ) : wp_timezone();

		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d' ) as $format ) {
			$dt = DateTimeImmutable::createFromFormat( '!' . $format, $value, $tz );
			if ( $dt && $dt->format( $format ) === $value ) {
				return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}
		return '';
	}
}
