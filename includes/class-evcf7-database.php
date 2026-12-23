<?php
/**
 * Database handler.
 *
 * Tables:
 *   {prefix}cf7_entries    (id, form_id, status, created_at)
 *   {prefix}cf7_entry_meta (id, entry_id, field_name, field_value)
 *
 * SQL safety approach
 * --------------------
 * Every dynamic WHERE fragment that contains a user-supplied value is built
 * with its OWN call to $wpdb->prepare( 'clause = %s', $value ) – e.g.
 * `$wpdb->prepare( 'e.form_id = %d', $form_id )`. Each such call has exactly
 * one literal placeholder and one value, so PHPCS's PreparedSQLPlaceholders
 * sniff can verify it statically with no ambiguity. The resulting fragments
 * are fully-escaped, self-contained SQL strings containing no remaining
 * placeholders.
 *
 * Table names ({$et}, {$mt}) are built from $wpdb->prefix (a WordPress core
 * value) plus fixed plugin constants – never from user input. Interpolating
 * them directly into a SQL string is safe, but the
 * WordPress.DB.PreparedSQL.InterpolatedNotPrepared sniff still flags every
 * line where such interpolation occurs (it cannot distinguish a trusted
 * table-name variable from a user-supplied one). Each such line therefore
 * carries its own inline `// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared`
 * comment with a justification.
 *
 * Custom tables are not covered by the WordPress object cache, so
 * DirectDatabaseQuery.NoCaching is also ignored inline with justification.
 *
 * @package EVCF7_Plugin
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EVCF7_Database
 */
class EVCF7_Database {

	/* -----------------------------------------------------------------------
	 * Schema
	 * -------------------------------------------------------------------- */

	/**
	 * Create or upgrade plugin database tables via dbDelta().
	 * Safe to call repeatedly – dbDelta only applies changes.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$et              = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt              = $wpdb->prefix . EVCF7_TABLE_META;

		$sql = "
			CREATE TABLE {$et} (
				id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id    BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				status     VARCHAR(20)         NOT NULL DEFAULT 'unread',
				created_at DATETIME            NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY (id),
				KEY idx_form_id    (form_id),
				KEY idx_status     (status),
				KEY idx_created_at (created_at)
			) {$charset_collate};

			CREATE TABLE {$mt} (
				id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				entry_id    BIGINT(20) UNSIGNED NOT NULL,
				field_name  VARCHAR(255)        NOT NULL DEFAULT '',
				field_value LONGTEXT,
				PRIMARY KEY (id),
				KEY idx_entry_id   (entry_id),
				KEY idx_field_name (field_name(191))
			) {$charset_collate};
		";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'evcf7_db_version', EVCF7_VERSION );
	}

	/* -----------------------------------------------------------------------
	 * Write
	 * -------------------------------------------------------------------- */

	/**
	 * Insert one entry row and its associated meta.
	 *
	 * @param int    $form_id CF7 form post ID.
	 * @param array  $fields  Associative array of field_name => value.
	 * @param string $status  'read' or 'unread'.
	 * @param string $date    UTC datetime string (Y-m-d H:i:s). Empty = now.
	 * @return int|false Inserted entry ID, or false on failure.
	 */
	public static function insert_entry( $form_id, array $fields, $status = 'unread', $date = '' ) {
		global $wpdb;

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		$status = in_array( $status, array( 'read', 'unread' ), true ) ? $status : 'unread';
		$date   = ( $date && preg_match( '/^\d{4}-\d{2}-\d{2}/', $date ) )
		          ? $date
		          : current_time( 'mysql', true );

		/*
		 * $wpdb->insert() builds its own parameterised query internally and
		 * is the WordPress-approved API for single-row inserts; no further
		 * escaping is required. Custom table, hence NoCaching ignore.
		 */
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $wpdb->insert() is the WordPress API for writes; custom table is not covered by the object cache.
			$et,
			array(
				'form_id'    => absint( $form_id ),
				'status'     => $status,
				'created_at' => $date,
			),
			array( '%d', '%s', '%s' )
		);

		if ( ! $ok ) {
			return false;
		}

		$entry_id = (int) $wpdb->insert_id;

		/*
		 * All meta rows in one multi-row INSERT (since 1.4.3; previously one
		 * query per field). Same values, same row order, so the stored data
		 * is identical. Chunked so a very large entry never exceeds
		 * max_allowed_packet.
		 */
		$rows = array();
		foreach ( $fields as $name => $value ) {
			$rows[] = array(
				sanitize_text_field( $name ),
				is_array( $value )
					? implode( ', ', array_map( 'sanitize_textarea_field', $value ) )
					: sanitize_textarea_field( (string) $value ),
			);
		}

		foreach ( array_chunk( $rows, 50 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '(%d,%s,%s)' ) );
			$values       = array();
			foreach ( $chunk as $row ) {
				$values[] = $entry_id;
				$values[] = $row[0];
				$values[] = $row[1];
			}
			$saved = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
				$wpdb->prepare(
					"INSERT INTO `{$mt}` (entry_id, field_name, field_value) VALUES {$placeholders}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; {$placeholders} contains one '(%d,%s,%s)' group per row in $values; PHPCS cannot statically expand this variable.
					$values
				)
			);

			/*
			 * One value the table cannot hold (for example an emoji in an old
			 * utf8 table) makes the whole statement fail. Save the fields one
			 * by one then, so the rest of the submission is never lost
			 * (since 1.4.5).
			 */
			if ( false === $saved ) {
				foreach ( $chunk as $row ) {
					self::insert_meta_row_safely( $entry_id, $row[0], $row[1] );
				}
			}
		}

		return $entry_id;
	}

	/**
	 * Insert one field; if the database refuses the value, retry with emoji
	 * written as HTML entities, then with unsupported characters removed.
	 *
	 * @since 1.4.5
	 * @param int    $entry_id Entry ID.
	 * @param string $name     Sanitized field name.
	 * @param string $value    Sanitized field value.
	 * @return bool
	 */
	private static function insert_meta_row_safely( $entry_id, $name, $value ) {
		global $wpdb;

		if ( self::insert_entry_meta( $entry_id, $name, $value ) ) {
			return true;
		}
		if ( self::insert_entry_meta( $entry_id, wp_encode_emoji( $name ), wp_encode_emoji( $value ) ) ) {
			return true;
		}

		$mt    = $wpdb->prefix . EVCF7_TABLE_META;
		$name  = $wpdb->strip_invalid_text_for_column( $mt, 'field_name', $name );
		$value = $wpdb->strip_invalid_text_for_column( $mt, 'field_value', $value );
		if ( is_wp_error( $name ) || is_wp_error( $value ) ) {
			return false;
		}
		return self::insert_entry_meta( $entry_id, $name, $value );
	}

	/**
	 * Insert a single meta row for an existing entry.
	 *
	 * Used internally to store extra data alongside an entry — e.g. the
	 * mail-delivery status ('_mail_status' => 'mail_sent'|'mail_failed').
	 * Keys that begin with an underscore are treated as private/internal.
	 *
	 * @param int    $entry_id    Entry ID.
	 * @param string $field_name  Meta key (e.g. '_mail_status').
	 * @param string $field_value Meta value.
	 * @return bool True on success, false on failure.
	 */
	public static function insert_entry_meta( $entry_id, $field_name, $field_value ) {
		global $wpdb;

		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $wpdb->insert() is the WordPress API for writes; custom table is not covered by the object cache.
			$mt,
			array(
				'entry_id'    => absint( $entry_id ),
				'field_name'  => sanitize_text_field( $field_name ),
				'field_value' => sanitize_textarea_field( (string) $field_value ),
			),
			array( '%d', '%s', '%s' )
		);

		return (bool) $ok;
	}

	/**
	 * Update the status of a single entry.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $status   'read' or 'unread'.
	 * @return bool
	 */
	public static function update_status( $entry_id, $status ) {
		global $wpdb;

		$status = in_array( $status, array( 'read', 'unread' ), true ) ? $status : 'unread';

		return (bool) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $wpdb->update() is the WordPress API for writes; custom table is not covered by the object cache.
			$wpdb->prefix . EVCF7_TABLE_ENTRIES,
			array( 'status' => $status ),
			array( 'id'     => absint( $entry_id ) ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Delete entries and their meta rows.
	 *
	 * @param int|int[] $entry_ids One or more entry IDs.
	 * @return int Number of entry rows deleted.
	 */
	public static function delete_entries( $entry_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', (array) $entry_ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		/*
		 * Each prepare() call here has exactly N '%d' placeholders (from
		 * $placeholders) and an N-element $ids array, so PHPCS can verify
		 * the count statically. {$mt}/{$et} are trusted table names
		 * (wpdb prefix + plugin constant), flagged inline below.
		 */
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"DELETE FROM `{$mt}` WHERE entry_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; {$placeholders} contains '%d' placeholders (one per element of $ids); PHPCS cannot statically expand this variable to see them, hence the UnfinishedPrepare ignore.
				$ids
			)
		);

		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"DELETE FROM `{$et}` WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input; {$placeholders} contains '%d' placeholders (one per element of $ids); PHPCS cannot statically expand this variable to see them, hence the UnfinishedPrepare ignore.
				$ids
			)
		);

		return (int) $deleted;
	}

	/* -----------------------------------------------------------------------
	 * Read – paged list
	 * -------------------------------------------------------------------- */

	/**
	 * Build a fully-escaped WHERE clause (including the "WHERE" keyword)
	 * from filter args.
	 *
	 * Every condition is added via its own single-placeholder
	 * $wpdb->prepare() call, so all user-supplied values are safely
	 * quoted/escaped. The final returned string contains no remaining
	 * %s/%d placeholders – it is ready to be appended to a query as-is.
	 *
	 * The mail status (`_mail_status`) and the import date marker
	 * (`_evcf7_date_utc`) are not searched (since 1.4.3), so a search for
	 * "mail" or "1" no longer matches every entry. Other internal values
	 * such as `_cfdb7_id` stay searchable.
	 *
	 * @param array  $args Same filter keys as get_entries(), plus `dates_local`
	 *                     (bool, default false): read date_from / date_to as
	 *                     site-local days.
	 * @param string $mt   Meta table name (prefix + constant; trusted).
	 * @return string A " WHERE ..." clause, e.g. " WHERE 1=1 AND e.form_id = 5".
	 */
	private static function build_where_clause( array $args, $mt ) {
		global $wpdb;

		$where = '1=1';

		if ( isset( $args['form_id'] ) && 'none' === $args['form_id'] ) {
			// Entries imported without a form (since 1.4.4; 0 itself means "all forms").
			$where .= ' AND e.form_id = 0';
		} elseif ( ! empty( $args['form_id'] ) ) {
			$where .= ' AND ' . $wpdb->prepare( 'e.form_id = %d', absint( $args['form_id'] ) );
		}

		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'read', 'unread' ), true ) ) {
			$where .= ' AND ' . $wpdb->prepare( 'e.status = %s', $args['status'] );
		}

		if ( ! empty( $args['dates_local'] ) ) {
			/*
			 * Admin screens and exports (since 1.4.3): the dates the admin picks
			 * are site-local days; convert them to UTC boundaries, because
			 * created_at is stored in UTC. Comparing the column directly also
			 * lets the created_at index be used. Invalid dates are ignored.
			 */
			$utc   = array();
			$local = array();
			if ( ! empty( $args['date_from'] ) ) {
				$from = EVCF7_Dates::local_day_to_utc( $args['date_from'] );
				if ( '' !== $from ) {
					$utc[]   = $wpdb->prepare( 'e.created_at >= %s', $from );
					$local[] = $wpdb->prepare( 'e.created_at >= %s', substr( $args['date_from'], 0, 10 ) . ' 00:00:00' );
				}
			}
			if ( ! empty( $args['date_to'] ) ) {
				$to = EVCF7_Dates::local_day_to_utc( $args['date_to'], true );
				if ( '' !== $to ) {
					$next    = gmdate( 'Y-m-d', strtotime( substr( $args['date_to'], 0, 10 ) . ' 00:00:00 UTC +1 day' ) );
					$utc[]   = $wpdb->prepare( 'e.created_at < %s', $to );
					$local[] = $wpdb->prepare( 'e.created_at < %s', $next . ' 00:00:00' );
				}
			}

			if ( $utc ) {
				if ( self::has_legacy_imports() ) {
					/*
					 * Entries imported before 1.4.3 store the file's site-local
					 * date (see EVCF7_Dates), and are displayed unconverted, so
					 * they are filtered on the local day too.
					 */
					$legacy = "e.id IN ( SELECT entry_id FROM `{$mt}` WHERE field_name = '_cfdb7_id' ) AND e.id NOT IN ( SELECT entry_id FROM `{$mt}` WHERE field_name = '_evcf7_date_utc' )";
					$where .= ' AND ( ( ' . $legacy . ' AND ' . implode( ' AND ', $local ) . ' ) OR ( NOT ( ' . $legacy . ' ) AND ' . implode( ' AND ', $utc ) . ' ) )';
				} else {
					$where .= ' AND ' . implode( ' AND ', $utc );
				}
			}
		} else {
			// REST API and other callers: compare the stored (UTC) date, as before 1.4.3.
			if ( ! empty( $args['date_from'] ) ) {
				$where .= ' AND ' . $wpdb->prepare( 'DATE(e.created_at) >= %s', sanitize_text_field( $args['date_from'] ) );
			}

			if ( ! empty( $args['date_to'] ) ) {
				$where .= ' AND ' . $wpdb->prepare( 'DATE(e.created_at) <= %s', sanitize_text_field( $args['date_to'] ) );
			}
		}

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%';

			$where .= ' AND ' . $wpdb->prepare(
				"e.id IN ( SELECT entry_id FROM `{$mt}` WHERE field_value LIKE %s AND field_name NOT IN ( '_mail_status', '_evcf7_date_utc' ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; the only user-controlled value uses the %s placeholder.
				$like
			);
		}

		return ' WHERE ' . $where;
	}

	/**
	 * Whether any entry was imported before 1.4.3 (has `_cfdb7_id` but no
	 * `_evcf7_date_utc` marker). Checked once per request.
	 *
	 * @since 1.4.3
	 * @return bool
	 */
	public static function has_legacy_imports() {
		static $result = null;
		if ( null !== $result ) {
			return $result;
		}
		global $wpdb;
		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		$result = (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table not covered by object cache; no user-supplied values.
			"SELECT 1 FROM `{$mt}` m WHERE m.field_name = '_cfdb7_id' AND NOT EXISTS ( SELECT 1 FROM `{$mt}` u WHERE u.entry_id = m.entry_id AND u.field_name = '_evcf7_date_utc' ) LIMIT 1" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input.
		);
		return $result;
	}

	/**
	 * Return a paged list of entries (shallow rows, no meta).
	 *
	 * @param array $args {
	 *   @type int    $form_id   Filter by CF7 form post ID. Default 0 (all); 'none' = entries without a form.
	 *   @type string $status    'read', 'unread', or '' (all). Default ''.
	 *   @type string $date_from MySQL date string Y-m-d. Default ''.
	 *   @type string $date_to   MySQL date string Y-m-d. Default ''.
	 *   @type string $search    Keyword matched against meta field values.
	 *   @type int    $per_page  Rows per page. Default 55.
	 *   @type int    $page      1-based page number. Default 1.
	 *   @type string $orderby   Column name. Default 'created_at'.
	 *   @type string $order     'ASC' or 'DESC'. Default 'DESC'.
	 *   @type bool   $dates_local Read date_from/date_to as site-local days. Default false.
	 * }
	 * @return array { entries: object[], total: int }
	 */
	public static function get_entries( array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'form_id'     => 0,
				'status'      => '',
				'date_from'   => '',
				'date_to'     => '',
				'search'      => '',
				'per_page'    => 55,
				'page'        => 1,
				'orderby'     => 'created_at',
				'order'       => 'DESC',
				'dates_local' => false,
			)
		);

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		// Whitelist orderby and order to prevent SQL injection.
		$allowed_orderby = array( 'id', 'form_id', 'status', 'created_at' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		// Integers only – safe to interpolate directly.
		$pp     = max( 1, (int) $args['per_page'] );
		$offset = ( max( 1, (int) $args['page'] ) - 1 ) * $pp;

		/*
		 * Build the WHERE clause ONCE as a complete, fully-escaped string
		 * (including the "WHERE" keyword). Every value inside it has already
		 * been through $wpdb->prepare( 'clause = %s/%d', $value ) inside
		 * build_where_clause() – the returned string contains no remaining
		 * placeholders.
		 */
		$where_clause = self::build_where_clause( $args, $mt );

		/*
		 * Count query.
		 * The complete query string is assembled in its own statement and
		 * the resulting bare variable ($count_query) is passed directly to
		 * get_var() – no function calls or concatenation happen inside the
		 * get_var() argument itself.
		 * {$et} is a trusted table name (wpdb prefix + plugin constant).
		 */
		$count_query = "SELECT COUNT(DISTINCT e.id) FROM `{$et}` e" . $where_clause; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input; $where_clause is fully pre-escaped via $wpdb->prepare() in build_where_clause() and contains no remaining placeholders or raw user input.

		$total = (int) $wpdb->get_var( $count_query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table not covered by object cache; $count_query is a complete pre-escaped string built above (see comment there) and passed here as a bare variable with no further concatenation.

		/*
		 * List query – same approach: assemble the complete string first,
		 * then pass the bare variable to get_results().
		 * {$et}      – trusted table name.
		 * {$orderby} – whitelisted against $allowed_orderby above.
		 * {$order}   – hardcoded to 'ASC' or 'DESC' above.
		 * $pp / $offset are cast to (int) and concatenated as literals.
		 */
		$list_query = 'SELECT e.id, e.form_id, e.status, e.created_at'
			. " FROM `{$et}` e" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input.
			. $where_clause // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_clause is fully pre-escaped via $wpdb->prepare() in build_where_clause() and contains no remaining placeholders or raw user input.
			. " ORDER BY e.`{$orderby}` {$order}, e.id {$order}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$orderby} is whitelisted against a fixed allow-list ($allowed_orderby) above; {$order} is hardcoded to 'ASC' or 'DESC' above. Neither contains user input. The e.id tie-breaker keeps the order stable across pages.
			. ' LIMIT ' . (int) $pp . ' OFFSET ' . (int) $offset; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $list_query is assembled entirely from: a trusted table name, $where_clause (pre-escaped via $wpdb->prepare() in build_where_clause()), $orderby/$order (whitelisted/hardcoded above), and (int)-cast integers. No raw user input is interpolated.

		$entries = $wpdb->get_results( $list_query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table not covered by object cache; $list_query is a complete pre-escaped string built above (see comments there) and passed here as a bare variable with no further concatenation.

		return array(
			'entries' => $entries ? $entries : array(),
			'total'   => $total,
		);
	}

	/* -----------------------------------------------------------------------
	 * Read – list with meta (batch-loaded for the list table)
	 * -------------------------------------------------------------------- */

	/**
	 * Like get_entries() but also attaches meta fields to every entry row.
	 * Loads all meta for the current page in a single query (no N+1).
	 *
	 * @param array $args Same as get_entries().
	 * @return array { entries: object[], total: int, field_order: string[] }
	 */
	public static function get_entries_with_meta( array $args = array() ) {
		global $wpdb;

		$result  = self::get_entries( $args );
		$entries = $result['entries'];

		if ( empty( $entries ) ) {
			return array_merge( $result, array( 'field_order' => array() ) );
		}

		$ids = array_values( array_map( 'intval', wp_list_pluck( $entries, 'id' ) ) );
		$ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$mt  = $wpdb->prefix . EVCF7_TABLE_META;

		$meta_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT entry_id, field_name, field_value FROM `{$mt}` WHERE entry_id IN ({$ph}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; {$ph} contains '%d' placeholders (one per element of $ids); PHPCS cannot statically expand this variable to see them, hence the UnfinishedPrepare ignore.
				$ids
			)
		);

		// Index meta by entry_id and collect unique visible field names.
		$meta_map    = array();
		$seen_fields = array();

		foreach ( $meta_rows as $row ) {
			$eid = (int) $row->entry_id;
			if ( ! isset( $meta_map[ $eid ] ) ) {
				$meta_map[ $eid ] = array();
			}
			$meta_map[ $eid ][ $row->field_name ] = $row->field_value;

			// Skip internal (underscore-prefixed) fields from column detection.
			if ( '_' !== substr( $row->field_name, 0, 1 ) ) {
				$seen_fields[ $row->field_name ] = true;
			}
		}

		foreach ( $entries as $entry ) {
			$entry->fields = isset( $meta_map[ (int) $entry->id ] ) ? $meta_map[ (int) $entry->id ] : array();
		}

		// Order: standard CF7 fields first, extras in discovery order.
		$standard = array( 'your-name', 'name', 'your-email', 'email', 'your-subject', 'subject', 'your-message', 'message' );
		$ordered  = array();

		foreach ( $standard as $key ) {
			if ( isset( $seen_fields[ $key ] ) ) {
				$ordered[] = $key;
				unset( $seen_fields[ $key ] );
			}
		}
		foreach ( array_keys( $seen_fields ) as $key ) {
			$ordered[] = $key;
		}

		return array_merge( $result, array( 'field_order' => $ordered ) );
	}

	/* -----------------------------------------------------------------------
	 * Read – single entry with all meta
	 * -------------------------------------------------------------------- */

	/**
	 * Retrieve one entry row with all its meta fields attached as ->fields.
	 *
	 * @param int $entry_id Entry ID.
	 * @return object|null Entry object with ->fields array, or null if not found.
	 */
	public static function get_entry( $entry_id ) {
		global $wpdb;

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt = $wpdb->prefix . EVCF7_TABLE_META;

		$entry = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT * FROM `{$et}` WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input.
				absint( $entry_id )
			)
		);

		if ( ! $entry ) {
			return null;
		}

		$meta = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT field_name, field_value FROM `{$mt}` WHERE entry_id = %d ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input.
				absint( $entry_id )
			)
		);

		$entry->fields = array();
		foreach ( $meta as $row ) {
			$entry->fields[ $row->field_name ] = $row->field_value;
		}

		return $entry;
	}

	/* -----------------------------------------------------------------------
	 * Read – all entries for export (no pagination)
	 * -------------------------------------------------------------------- */

	/**
	 * Return all matching entries with meta attached (used for CSV/JSON export).
	 *
	 * @param array $args Same filter keys as get_entries(). Pagination ignored.
	 * @return object[] Entries with ->fields populated.
	 */
	public static function get_entries_for_export( array $args = array() ) {
		$args['per_page'] = 9999999;
		$args['page']     = 1;
		$result           = self::get_entries_with_meta( $args );
		return $result['entries'];
	}

	/**
	 * Distinct visible field names of all entries matching the filters.
	 * Used by the streamed CSV export to build the header row before the
	 * first batch is written. Compared byte by byte (since 1.4.5): the
	 * table's collation treats `City` and `city` as equal, which left the
	 * second field out of the export.
	 *
	 * @since 1.4.3
	 * @param array $args Same filter keys as get_entries().
	 * @return string[] Field names, unsorted.
	 */
	public static function get_field_names( array $args = array() ) {
		global $wpdb;

		$et    = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt    = $wpdb->prefix . EVCF7_TABLE_META;
		$where = self::build_where_clause( $args, $mt );

		$query = "SELECT DISTINCT CAST( m.field_name AS BINARY ) FROM `{$mt}` m WHERE LEFT(m.field_name, 1) <> '_' AND m.entry_id IN ( SELECT e.id FROM `{$et}` e" . $where . ' )'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$mt}/{$et} are trusted table names (wpdb prefix + plugin constant); $where is fully pre-escaped via $wpdb->prepare() in build_where_clause().

		$names = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table not covered by object cache; $query is a complete pre-escaped string built above.

		return $names ? array_map( 'strval', $names ) : array();
	}

	/**
	 * One batch of entries for the streamed export, newest first (the same
	 * order as get_entries_for_export()), with meta attached as ->fields.
	 *
	 * Uses keyset paging on (created_at, id), so entries submitted while an
	 * export runs never shift a batch boundary (no duplicates, no gaps).
	 *
	 * @since 1.4.3
	 * @param array       $args  Same filter keys as get_entries().
	 * @param object|null $after Last entry of the previous batch, or null for the first batch.
	 * @param int         $limit Batch size.
	 * @return object[]
	 */
	public static function get_export_batch( array $args, $after = null, $limit = 500 ) {
		global $wpdb;

		$et    = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt    = $wpdb->prefix . EVCF7_TABLE_META;
		$where = self::build_where_clause( $args, $mt );

		if ( $after ) {
			$where .= ' AND ' . $wpdb->prepare(
				'( e.created_at < %s OR ( e.created_at = %s AND e.id < %d ) )',
				$after->created_at,
				$after->created_at,
				(int) $after->id
			);
		}

		$query = 'SELECT e.id, e.form_id, e.status, e.created_at'
			. " FROM `{$et}` e" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input.
			. $where
			. ' ORDER BY e.created_at DESC, e.id DESC'
			. ' LIMIT ' . max( 1, (int) $limit );

		$entries = $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table not covered by object cache; $query is assembled from trusted table names, the pre-escaped $where and an (int) limit.

		if ( empty( $entries ) ) {
			return array();
		}

		$ids = array_values( array_map( 'intval', wp_list_pluck( $entries, 'id' ) ) );
		$ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$meta_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT entry_id, field_name, field_value FROM `{$mt}` WHERE entry_id IN ({$ph}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; {$ph} contains '%d' placeholders (one per element of $ids).
				$ids
			)
		);

		$map = array();
		foreach ( $meta_rows as $row ) {
			$map[ (int) $row->entry_id ][ $row->field_name ] = $row->field_value;
		}
		foreach ( $entries as $entry ) {
			$entry->fields = isset( $map[ (int) $entry->id ] ) ? $map[ (int) $entry->id ] : array();
		}

		return $entries;
	}

	/* -----------------------------------------------------------------------
	 * Analytics
	 * -------------------------------------------------------------------- */

	/**
	 * Return per-form submission counts including unread totals.
	 *
	 * Uses CASE/WHEN instead of the MySQL-only SUM(col='value') shorthand
	 * for full SQL-mode compatibility.
	 *
	 * @return object[] Objects with form_id, total, unread.
	 */
	public static function get_analytics() {
		global $wpdb;

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table not covered by object cache; query contains no user-supplied values (see inline note below).
			'SELECT form_id,'
			. ' COUNT(*) AS total,'
			. " SUM(CASE WHEN status = 'unread' THEN 1 ELSE 0 END) AS unread"
			. " FROM `{$et}`" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input.
			. ' GROUP BY form_id'
			. ' ORDER BY total DESC'
		);
	}

	/**
	 * Return all distinct form IDs that have at least one entry.
	 *
	 * @return int[]
	 */
	public static function get_form_ids_with_entries() {
		global $wpdb;

		$et = $wpdb->prefix . EVCF7_TABLE_ENTRIES;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table not covered by object cache; query contains no user-supplied values (see inline note below).
			"SELECT DISTINCT form_id FROM `{$et}` ORDER BY form_id ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$et} is a trusted table name (wpdb prefix + plugin constant), not user input.
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Check whether a CFDB7 original Id has already been imported.
	 * Prevents duplicate imports when the same CSV is uploaded twice.
	 *
	 * @param int $cfdb7_id Original CFDB7 submission Id.
	 * @return bool
	 */
	public static function cfdb7_id_exists( $cfdb7_id ) {
		return in_array( (string) absint( $cfdb7_id ), self::existing_cfdb7_ids( array( $cfdb7_id ) ), true );
	}

	/**
	 * Which of the given CFDB7 Ids have already been imported (one query).
	 *
	 * @since 1.4.3
	 * @param int[] $cfdb7_ids CFDB7 Ids.
	 * @return string[] The Ids (as strings) that already exist.
	 */
	public static function existing_cfdb7_ids( array $cfdb7_ids ) {
		global $wpdb;

		$values = array_values( array_unique( array_map( 'strval', array_filter( array_map( 'absint', $cfdb7_ids ) ) ) ) );
		if ( empty( $values ) ) {
			return array();
		}

		$mt = $wpdb->prefix . EVCF7_TABLE_META;
		$ph = implode( ',', array_fill( 0, count( $values ), '%s' ) );

		$found = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT DISTINCT field_value FROM `{$mt}` WHERE field_name = '_cfdb7_id' AND field_value IN ({$ph})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name (wpdb prefix + plugin constant), not user input; {$ph} contains one '%s' placeholder per element of $values.
				$values
			)
		);

		return $found ? array_map( 'strval', $found ) : array();
	}

	/**
	 * For EntryVault CSV files: find entries that may already hold a row.
	 *
	 * A candidate has the row's date and that Id as its own entry ID, as its
	 * `_evcf7_source_id`, or as its `_cfdb7_id` (an EntryVault export writes
	 * the CFDB7 Id when present). The importer then compares the values
	 * (see values_fingerprint()), so an unrelated entry that only shares a
	 * number and a time is never treated as a duplicate.
	 *
	 * @since 1.4.3
	 * @param array $pairs List of array( 'id' => int, 'date' => 'Y-m-d H:i:s' ).
	 * @return array "id|date" => array of value fingerprints of the candidates.
	 */
	public static function existing_source_pairs( array $pairs ) {
		global $wpdb;

		$ids = array();
		foreach ( $pairs as $pair ) {
			if ( ! empty( $pair['id'] ) ) {
				$ids[] = absint( $pair['id'] );
			}
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$et  = $wpdb->prefix . EVCF7_TABLE_ENTRIES;
		$mt  = $wpdb->prefix . EVCF7_TABLE_META;
		$phd = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$phs = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$str = array_map( 'strval', $ids );

		$own = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT id AS sid, id AS entry_id, created_at FROM `{$et}` WHERE id IN ({$phd})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$et} is a trusted table name; {$phd} contains one '%d' placeholder per element of $ids.
				$ids
			)
		);

		$meta = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT m.field_value AS sid, e.id AS entry_id, e.created_at FROM `{$mt}` m INNER JOIN `{$et}` e ON e.id = m.entry_id WHERE m.field_name IN ( '_evcf7_source_id', '_cfdb7_id' ) AND m.field_value IN ({$phs})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt}/{$et} are trusted table names; {$phs} contains one '%s' placeholder per element of $str.
				$str
			)
		);

		$wanted = array();
		foreach ( $pairs as $pair ) {
			$wanted[ absint( $pair['id'] ) . '|' . $pair['date'] ] = true;
		}

		$candidates = array(); // key => entry IDs.
		foreach ( array_merge( (array) $own, (array) $meta ) as $row ) {
			$key = absint( $row->sid ) . '|' . $row->created_at;
			if ( isset( $wanted[ $key ] ) ) {
				$candidates[ $key ][] = (int) $row->entry_id;
			}
		}
		if ( empty( $candidates ) ) {
			return array();
		}

		$prints = self::values_fingerprints( array_merge( ...array_values( $candidates ) ) );

		$found = array();
		foreach ( $candidates as $key => $entry_ids ) {
			foreach ( array_unique( $entry_ids ) as $entry_id ) {
				if ( isset( $prints[ $entry_id ] ) ) {
					$found[ $key ][] = $prints[ $entry_id ];
				}
			}
		}
		return $found;
	}

	/**
	 * Fingerprint of an entry's visible values, independent of field names
	 * (a CSV round trip can rename `message` to `your-message`) and of empty
	 * fields (a CSV has a column for every field of every exported entry).
	 *
	 * @since 1.4.3
	 * @param array $fields field_name => value.
	 * @return string
	 */
	public static function values_fingerprint( array $fields ) {
		$values = array();
		foreach ( $fields as $name => $value ) {
			$value = trim( str_replace( array( "\r\n", "\r" ), "\n", (string) $value ) );
			if ( '_' !== substr( (string) $name, 0, 1 ) && '' !== $value ) {
				$values[] = $value;
			}
		}
		sort( $values, SORT_STRING );
		return md5( wp_json_encode( $values ) );
	}

	/**
	 * Value fingerprints of several entries (one query).
	 *
	 * @since 1.4.3
	 * @param int[] $entry_ids Entry IDs.
	 * @return array entry ID => fingerprint.
	 */
	private static function values_fingerprints( array $entry_ids ) {
		global $wpdb;

		$entry_ids = array_values( array_unique( array_filter( array_map( 'absint', $entry_ids ) ) ) );
		if ( empty( $entry_ids ) ) {
			return array();
		}
		$mt = $wpdb->prefix . EVCF7_TABLE_META;
		$ph = implode( ',', array_fill( 0, count( $entry_ids ), '%d' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, not covered by object cache.
			$wpdb->prepare(
				"SELECT entry_id, field_name, field_value FROM `{$mt}` WHERE entry_id IN ({$ph}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$mt} is a trusted table name; {$ph} contains one '%d' placeholder per element of $entry_ids.
				$entry_ids
			)
		);

		$fields = array_fill_keys( $entry_ids, array() );
		foreach ( (array) $rows as $row ) {
			$fields[ (int) $row->entry_id ][ $row->field_name ] = $row->field_value;
		}

		$prints = array();
		foreach ( $fields as $entry_id => $entry_fields ) {
			$prints[ $entry_id ] = self::values_fingerprint( $entry_fields );
		}
		return $prints;
	}
}
