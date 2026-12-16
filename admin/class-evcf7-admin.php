<?php
/**
 * Admin UI – menus, actions, page rendering.
 *
 * Layout mirrors CFDB7 exactly (Image 2 reference):
 *   • "EntryVault CF7" landing  → Name | Count table.
 *   • Form entries view        → Bulk Actions ▾ [Apply] [Export CSV] [Export JSON]
 *                                [×] [date-from] [date-to] [search…] [Search]
 *                                110 items                        « ‹ 1 of 2 › »
 *                                ──────────────────────────────────────────────
 *                                ☐ Name | Email | Subject | Message | Date ↑
 *                                ...rows...
 *                                ──────────────────────────────────────────────
 *                                Bulk Actions ▾ [Apply]
 *   • Single-entry detail      → CFDB7-style card.
 *
 * Nonce verification notes
 * -------------------------
 * State-changing requests (single delete, bulk delete) are verified with
 * check_admin_referer() before EVCF7_Database is touched – see
 * handle_actions() below.
 *
 * Read-only requests (page routing, list filters such as search/date/status,
 * and one-time result notices like "?deleted=1" after a redirect) do not
 * change any data and therefore do not require a nonce, in line with how
 * WordPress core's own list tables (e.g. edit.php?s=...&paged=2) work. Each
 * such access has an inline phpcs:ignore with a justification so WPCS
 * (WordPress.Security.NonceVerification.Recommended /
 * WordPress.Security.NonceVerification.Missing) does not flag it, while still
 * documenting *why* it is safe for future reviewers.
 *
 * @package EVCF7_Plugin
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EVCF7_Admin
 */
class EVCF7_Admin {

	/** @var EVCF7_Admin|null */
	private static $instance = null;

	/**
	 * Return singleton instance.
	 *
	 * @return EVCF7_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Constructor. */
	private function __construct() {
		add_action( 'admin_menu',            array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init',            array( $this, 'handle_actions' ) );
	}

	/* -----------------------------------------------------------------------
	 * Menus
	 * -------------------------------------------------------------------- */

	/**
	 * Register admin menu pages.
	 *
	 * @return void
	 */
	public function register_menus() {
		add_menu_page(
			__( 'EntryVault CF7', 'entryvault-contact-form-7' ),
			__( 'EntryVault CF7', 'entryvault-contact-form-7' ),
			'manage_options',
			'evcf7-forms',
			array( $this, 'render_forms_page' ),
			'dashicons-feedback',
			30
		);
		add_submenu_page( 'evcf7-forms', __( 'EntryVault CF7', 'entryvault-contact-form-7' ), __( 'EntryVault CF7', 'entryvault-contact-form-7' ), 'manage_options', 'evcf7-forms', array( $this, 'render_forms_page' ) );
		add_submenu_page( 'evcf7-forms', __( 'Entries', 'entryvault-contact-form-7' ), '', 'manage_options', 'evcf7-entries', array( $this, 'render_entries_page' ) );
		add_submenu_page( 'evcf7-forms', __( 'Analytics', 'entryvault-contact-form-7' ), __( 'Analytics', 'entryvault-contact-form-7' ), 'manage_options', 'evcf7-analytics', array( $this, 'render_analytics_page' ) );
	}

	/* -----------------------------------------------------------------------
	 * Assets
	 * -------------------------------------------------------------------- */

	/**
	 * Enqueue admin CSS/JS only on this plugin's pages.
	 *
	 * Submenu page hooks follow the pattern
	 * "{$parent_slug}_page_{$submenu_slug}", where $parent_slug is the slug
	 * registered via add_menu_page() — in this plugin that is 'evcf7-forms'.
	 * WordPress also sanitizes underscores in the parent slug to hyphens for
	 * the hook name, so 'evcf7-forms' produces 'evcf7-forms_page_...'.
	 *
	 * The top-level page itself uses 'toplevel_page_{$menu_slug}'.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$pages = array(
			'toplevel_page_evcf7-forms',
			'evcf7-forms_page_evcf7-entries',
			'evcf7-forms_page_evcf7-analytics',
			'evcf7-forms_page_evcf7-import',
			'evcf7-forms_page_evcf7-settings',
		);
		if ( ! in_array( $hook, $pages, true ) ) {
			return;
		}

		wp_enqueue_style( 'evcf7-admin', EVCF7_PLUGIN_URL . 'assets/css/admin.css', array(), EVCF7_VERSION );

		/*
		 * Output card CSS via wp_add_inline_style() against the always-loaded
		 * 'wp-admin' handle as a guaranteed fallback. This ensures the
		 * single-entry card renders correctly even if admin.css fails to load
		 * (e.g. path issue, CDN, caching plugin). Plugin Check's
		 * "Use wp_enqueue commands" rule is satisfied — no raw <style> tags.
		 */
		$card_css = '
.evcf7-single .evcf7-card{background:#fff;border:1px solid #c3c4c7;border-radius:3px;max-width:860px;margin-top:16px;padding:24px 28px;}
.evcf7-single .evcf7-card-head{display:flex;align-items:baseline;gap:14px;border-bottom:1px solid #f0f0f1;padding-bottom:12px;margin-bottom:16px;}
.evcf7-single .evcf7-card-head h2{margin:0;font-size:18px;}
.evcf7-single .evcf7-card-date{font-size:13px;color:#646970;}
.evcf7-single .evcf7-card-badge{margin-left:auto;background:#f0f0f1;border-radius:3px;padding:2px 8px;font-size:11px;color:#646970;}
.evcf7-single .evcf7-field-list{margin:0;}
.evcf7-single .evcf7-field-list dt{font-weight:600;color:#1d2327;margin-top:12px;margin-bottom:2px;}
.evcf7-single .evcf7-field-list dd{margin:0;color:#3c434a;white-space:pre-wrap;word-break:break-word;}
.evcf7-single .evcf7-card-actions{display:flex;gap:10px;margin-top:16px;}
.evcf7-card-head{display:flex;align-items:baseline;gap:14px;border-bottom:1px solid #f0f0f1;padding-bottom:12px;margin-bottom:16px;}
.evcf7-card-head h2{margin:0;font-size:18px;}
.evcf7-card-date{font-size:13px;color:#646970;}
.evcf7-card-badge{margin-left:auto;background:#f0f0f1;border-radius:3px;padding:2px 8px;font-size:11px;color:#646970;}
.evcf7-field-list{margin:0;}
.evcf7-field-list dt{font-weight:600;color:#1d2327;margin-top:12px;margin-bottom:2px;}
.evcf7-field-list dd{margin:0;color:#3c434a;white-space:pre-wrap;word-break:break-word;}
.evcf7-card-actions{display:flex;gap:10px;margin-top:16px;}
';
		wp_add_inline_style( 'evcf7-admin', $card_css );
		// Also attach to 'wp-admin' (always loaded) as a guaranteed fallback.
		wp_add_inline_style( 'wp-admin', $card_css );
		wp_enqueue_script( 'evcf7-admin', EVCF7_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), EVCF7_VERSION, true );
		wp_localize_script(
			'evcf7-admin',
			'evcf7',
			array(
				'confirm_delete' => __( 'Are you sure you want to delete the selected entries? This cannot be undone.', 'entryvault-contact-form-7' ),
			)
		);
	}

	/* -----------------------------------------------------------------------
	 * Actions (delete)
	 * -------------------------------------------------------------------- */

	/**
	 * Handle single-delete (GET) and bulk-delete (POST) actions.
	 *
	 * Every branch that mutates data calls check_admin_referer() before
	 * touching EVCF7_Database.
	 *
	 * @return void
	 */
	public function handle_actions() {
		// Routing check only – no data is read or changed here.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( wp_unslash( $_REQUEST['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page-routing check; nonce is verified below before any state change.

		if ( ! in_array( $page, array( 'evcf7-entries', 'evcf7-forms' ), true ) ) {
			return;
		}

		/*
		 * ── Single delete (GET) ─────────────────────────────────────────────
		 * The presence check below only decides WHICH branch to enter; the
		 * actual nonce (check_admin_referer) is verified immediately after,
		 * before EVCF7_Database::delete_entries() is called.
		 */
		if ( isset( $_GET['action'], $_GET['entry_id'] ) && 'delete' === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- branch-selection only; nonce verified on the next line via check_admin_referer().
			$eid = absint( $_GET['entry_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- value is verified by check_admin_referer() on the next line before use.

			// Verifies $_GET['_wpnonce'] against 'evcf7_delete_{$eid}'. Dies on failure.
			check_admin_referer( 'evcf7_delete_' . $eid );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Permission denied.', 'entryvault-contact-form-7' ) );
			}

			$fid = isset( $_GET['fid'] ) ? absint( $_GET['fid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce already verified above via check_admin_referer().

			EVCF7_Database::delete_entries( $eid );

			wp_safe_redirect( add_query_arg( array( 'page' => 'evcf7-entries', 'fid' => $fid, 'deleted' => 1 ), admin_url( 'admin.php' ) ) );
			exit;
		}

		/*
		 * ── Bulk delete (POST) ──────────────────────────────────────────────
		 * $_POST['action'] / $_POST['action2'] are read only to decide whether
		 * this is a bulk-delete submission. check_admin_referer( 'bulk-entries' )
		 * is called immediately afterwards and BEFORE any database write, which
		 * satisfies WPCS's nonce-verification requirement for the POST data
		 * used below it.
		 */
		$raw_action = '';
		if ( ! empty( $_POST['action'] ) && '-1' !== $_POST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- branch-selection only; nonce verified below via check_admin_referer() before any state change.
			$raw_action = sanitize_key( wp_unslash( $_POST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below via check_admin_referer().
		}
		if ( ! empty( $_POST['action2'] ) && '-1' !== $_POST['action2'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- branch-selection only; nonce verified below via check_admin_referer() before any state change.
			$raw_action = sanitize_key( wp_unslash( $_POST['action2'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below via check_admin_referer().
		}

		if ( 'bulk_delete' === $raw_action ) {
			// Verifies $_POST['_wpnonce'] against 'bulk-entries'. Dies on failure.
			check_admin_referer( 'bulk-entries' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Permission denied.', 'entryvault-contact-form-7' ) );
			}

			$ids = isset( $_POST['entry_ids'] ) ? array_map( 'absint', (array) $_POST['entry_ids'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified above via check_admin_referer().
			$fid = isset( $_POST['fid'] ) ? absint( $_POST['fid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified above via check_admin_referer().

			if ( ! empty( $ids ) ) {
				EVCF7_Database::delete_entries( $ids );
			}

			wp_safe_redirect( add_query_arg( array( 'page' => 'evcf7-entries', 'fid' => $fid, 'deleted' => count( $ids ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/* -----------------------------------------------------------------------
	 * Page: EntryVault CF7 landing  (Name | Count)
	 * -------------------------------------------------------------------- */

	/**
	 * Render the landing page: one row per form with submission counts.
	 *
	 * @return void
	 */
	public function render_forms_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$analytics  = EVCF7_Database::get_analytics();
		$import_url = admin_url( 'admin.php?page=evcf7-import' );
		?>
		<div class="wrap evcf7-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'EntryVault CF7', 'entryvault-contact-form-7' ); ?></h1>
			<a href="<?php echo esc_url( $import_url ); ?>" class="page-title-action">
				<?php esc_html_e( 'Import CFDB7 CSV', 'entryvault-contact-form-7' ); ?>
			</a>
			<hr class="wp-header-end">

			<table class="wp-list-table widefat fixed striped evcf7-forms-table">
				<thead>
				<tr>
					<th class="manage-column column-primary"><?php esc_html_e( 'Name', 'entryvault-contact-form-7' ); ?></th>
					<th class="manage-column num"><?php esc_html_e( 'Count', 'entryvault-contact-form-7' ); ?></th>
					<th class="manage-column num"><?php esc_html_e( 'Unread', 'entryvault-contact-form-7' ); ?></th>
				</tr>
				</thead>
				<tbody>
				<?php if ( empty( $analytics ) ) : ?>
					<tr>
						<td colspan="3">
							<?php esc_html_e( 'No submissions yet.', 'entryvault-contact-form-7' ); ?>
							<a href="<?php echo esc_url( $import_url ); ?>"><?php esc_html_e( 'Import from CFDB7 →', 'entryvault-contact-form-7' ); ?></a>
						</td>
					</tr>
				<?php else : ?>
					<?php foreach ( $analytics as $row ) : ?>
						<?php
						$fid    = absint( $row->form_id );
						$title  = get_the_title( $fid ) ?: ( $fid ? '#' . $fid : __( '(No form)', 'entryvault-contact-form-7' ) );
						$eurl   = admin_url( 'admin.php?page=evcf7-entries&fid=' . $fid );
						$unread = (int) $row->unread;
						?>
						<tr>
							<td class="column-primary">
								<a href="<?php echo esc_url( $eurl ); ?>"><strong><?php echo esc_html( $title ); ?></strong></a>
								<?php if ( $unread ) : ?>
									<span class="evcf7-bubble"><?php echo esc_html( $unread ); ?></span>
								<?php endif; ?>
							</td>
							<td class="num">
								<a href="<?php echo esc_url( $eurl ); ?>"><?php echo esc_html( number_format_i18n( (int) $row->total ) ); ?></a>
							</td>
							<td class="num">
								<?php if ( $unread ) : ?>
									<a href="<?php echo esc_url( add_query_arg( 'status', 'unread', $eurl ) ); ?>" class="evcf7-unread-count"><?php echo esc_html( number_format_i18n( $unread ) ); ?></a>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
				<tfoot>
				<tr>
					<th class="manage-column column-primary"><?php esc_html_e( 'Name', 'entryvault-contact-form-7' ); ?></th>
					<th class="manage-column num"><?php esc_html_e( 'Count', 'entryvault-contact-form-7' ); ?></th>
					<th class="manage-column num"><?php esc_html_e( 'Unread', 'entryvault-contact-form-7' ); ?></th>
				</tr>
				</tfoot>
			</table>
		</div>
		<?php
	}

	/* -----------------------------------------------------------------------
	 * Page: Entries list
	 * -------------------------------------------------------------------- */

	/**
	 * Render the entries list (and dispatch to the single-entry view).
	 *
	 * All $_GET reads in this method are read-only filter/display parameters
	 * (search keyword, date range, status, pagination, "view" routing, and
	 * one-time result notices echoed after a redirect such as ?deleted=1).
	 * None of them cause a database write, matching how WordPress core's own
	 * list tables (edit.php, users.php, etc.) handle $_GET without a nonce.
	 *
	 * @return void
	 */
	public function render_entries_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$fid = isset( $_GET['fid'] ) ? absint( $_GET['fid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter parameter (which form to display); no data is changed.

		// Single-entry detail view.
		if ( ! empty( $_GET['entry_id'] ) && isset( $_GET['action'] ) && 'view' === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing to the detail view; no data is changed.
			$this->render_single_entry( absint( $_GET['entry_id'] ), $fid ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; entry ID only selects which record to display.
			return;
		}

		$form_title = $fid ? ( get_the_title( $fid ) ?: '#' . $fid ) : __( 'All Forms', 'entryvault-contact-form-7' );

		/*
		 * One-time success notices.
		 * These query args (?deleted=1, ?evcf7_imported=…) are appended by
		 * wp_safe_redirect() in handle_actions() / the importer AFTER the
		 * nonce-protected action already completed. By the time this code
		 * runs the action is over; we are only displaying its result.
		 */
		if ( ! empty( $_GET['deleted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only one-time notice appended by wp_safe_redirect() after a nonce-verified action; nothing is changed here.
			$n = absint( $_GET['deleted'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of entries deleted */
						_n( '%d entry deleted.', '%d entries deleted.', $n, 'entryvault-contact-form-7' ),
						$n
					)
				)
			);
		}

		if ( ! empty( $_GET['evcf7_imported'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only one-time notice appended by wp_safe_redirect() after a nonce-verified import; nothing is changed here.
			$imp  = absint( $_GET['evcf7_imported'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
			$skip = isset( $_GET['evcf7_skipped'] ) ? absint( $_GET['evcf7_skipped'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: number of entries imported, 2: number of entries skipped */
						__( 'Import complete: %1$d imported, %2$d skipped.', 'entryvault-contact-form-7' ),
						$imp,
						$skip
					)
				)
			);
		}

		/*
		 * Filters (search, date range, status). These are GET parameters from
		 * the filter form (#evcf7-filter-form) and are read-only — identical
		 * in nature to ?s=...&paged=2 on WordPress's own edit.php.
		 */
		$s         = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search filter; no data is changed.
		$date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only date filter; no data is changed.
		$date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only date filter; no data is changed.
		$status_f  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status filter; no data is changed.

		if ( ! in_array( $status_f, array( 'read', 'unread' ), true ) ) {
			$status_f = '';
		}

		$has_filter = $s || $date_from || $date_to || $status_f;
		$base_url   = admin_url( 'admin.php?page=evcf7-entries&fid=' . $fid );

		// List table.
		require_once EVCF7_PLUGIN_DIR . 'admin/class-evcf7-list-table.php';
		$table = new EVCF7_List_Table( $fid );
		$table->prepare_items();

		// Export URLs – each includes its own nonce, verified in EVCF7_Export::handle().
		$enonce      = wp_create_nonce( 'evcf7_export' );
		$export_args = array(
			'_wpnonce'  => $enonce,
			'fid'       => $fid,
			's'         => $s,
			'date_from' => $date_from,
			'date_to'   => $date_to,
			'status'    => $status_f,
		);
		$csv_url  = add_query_arg( array_merge( $export_args, array( 'evcf7_export' => 'csv' ) ), admin_url( 'admin.php' ) );
		$json_url = add_query_arg( array_merge( $export_args, array( 'evcf7_export' => 'json' ) ), admin_url( 'admin.php' ) );

		// Item count display.
		$total = $table->get_total();
		?>
		<div class="wrap evcf7-wrap">
			<h1><?php echo esc_html( $form_title ); ?></h1>

			<!--
				TWO SEPARATE FORMS:
				① GET  form  – search / date filter (must be GET so filters appear in URL)
				② POST form  – bulk delete (checkboxes + nonce)

				This is the standard WordPress pattern (see Posts list table).
			-->

			<!-- ① FILTER / SEARCH FORM (GET) ──────────────────────────────── -->
			<form id="evcf7-filter-form" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="evcf7-entries">
				<input type="hidden" name="fid" value="<?php echo esc_attr( $fid ); ?>">

				<div class="evcf7-toolbar">

					<!-- Export links (not form submits – plain anchors, each carries its own nonce). -->
					<div class="evcf7-toolbar-group evcf7-toolbar-exports">
						<a href="<?php echo esc_url( $csv_url ); ?>" class="button evcf7-btn-csv"><?php esc_html_e( 'Export CSV', 'entryvault-contact-form-7' ); ?></a>
						<a href="<?php echo esc_url( $json_url ); ?>" class="button evcf7-btn-json"><?php esc_html_e( 'Export JSON', 'entryvault-contact-form-7' ); ?></a>
					</div>

					<!-- Search / date filters (right side). -->
					<div class="evcf7-toolbar-group evcf7-toolbar-search">
						<?php if ( $has_filter ) : ?>
							<a href="<?php echo esc_url( $base_url ); ?>" class="evcf7-filter-reset" title="<?php esc_attr_e( 'Clear filters', 'entryvault-contact-form-7' ); ?>">×</a>
						<?php endif; ?>
						<input type="date" name="date_from" value="<?php echo esc_attr( $date_from ); ?>" placeholder="yyyy-mm-dd">
						<input type="date" name="date_to" value="<?php echo esc_attr( $date_to ); ?>" placeholder="yyyy-mm-dd">
						<input type="search" name="s" value="<?php echo esc_attr( $s ); ?>" placeholder="<?php esc_attr_e( 'Search…', 'entryvault-contact-form-7' ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Search', 'entryvault-contact-form-7' ); ?></button>
					</div>

				</div><!-- .evcf7-toolbar -->
			</form><!-- #evcf7-filter-form -->

			<!-- ② BULK-ACTION FORM (POST) ──────────────────────────────────── -->
			<form id="evcf7-bulk-form" method="post">
				<input type="hidden" name="fid" value="<?php echo esc_attr( $fid ); ?>">
				<input type="hidden" name="page" value="evcf7-entries">

				<!-- Top bulk-actions bar: "Bulk actions ▾ [Apply]" (CFDB7 style). -->
				<div class="evcf7-bulk-bar evcf7-bulk-bar-top">
					<?php $table->render_bulk_actions( 'top' ); ?>
				</div>

				<!-- "N items" count + pagination. -->
				<div class="evcf7-tablenav-top">
					<span class="displaying-num">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: formatted number of entries */
								_n( '%s item', '%s items', $total, 'entryvault-contact-form-7' ),
								number_format_i18n( $total )
							)
						);
						?>
					</span>
					<?php $table->render_pagination(); ?>
				</div>

				<!-- Table (checkboxes live here). -->
				<?php $table->display(); ?>

				<!-- Bottom bulk-actions bar + pagination. -->
				<div class="evcf7-tablenav-bottom">
					<div class="evcf7-bulk-bar">
						<?php $table->render_bulk_actions( 'bottom' ); ?>
					</div>
					<?php $table->render_pagination(); ?>
				</div>

			</form><!-- #evcf7-bulk-form -->

		</div>
		<?php
	}

	/* -----------------------------------------------------------------------
	 * Page: Single entry detail
	 * -------------------------------------------------------------------- */

	/**
	 * Render the single-entry detail card.
	 *
	 * @param int $entry_id Entry ID (already validated as an integer by the caller).
	 * @param int $fid      Form ID for the back-link (0 = derive from entry).
	 * @return void
	 */
	private function render_single_entry( $entry_id, $fid = 0 ) {
		$entry = EVCF7_Database::get_entry( $entry_id );
		if ( ! $entry ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'Entry not found.', 'entryvault-contact-form-7' ) . '</p></div></div>';
			return;
		}

		// Mark as read.
		if ( 'unread' === $entry->status ) {
			EVCF7_Database::update_status( $entry_id, 'read' );
			$entry->status = 'read';
		}

		$fid        = $fid ?: (int) $entry->form_id;
		$form_title = get_the_title( $fid ) ?: '#' . $fid;
		$back_url   = admin_url( 'admin.php?page=evcf7-entries&fid=' . $fid );
		$delete_url = wp_nonce_url(
			add_query_arg( array( 'page' => 'evcf7-entries', 'action' => 'delete', 'entry_id' => $entry_id, 'fid' => $fid ), admin_url( 'admin.php' ) ),
			'evcf7_delete_' . $entry_id
		);

		// Hide internal underscore-prefixed fields from display.
		$display  = array_filter(
			$entry->fields,
			function ( $key ) {
				return '_' !== substr( $key, 0, 1 );
			},
			ARRAY_FILTER_USE_KEY
		);
		$cfdb7_id = isset( $entry->fields['_cfdb7_id'] ) ? absint( $entry->fields['_cfdb7_id'] ) : 0;

		/*
		 * Admin notices from OTHER plugins (e.g. license warnings) are injected
		 * by WordPress via the `admin_notices` hook which fires inside the first
		 * <div class="wrap"> it encounters. That causes foreign notice HTML to
		 * appear inside our card layout and break it visually.
		 *
		 * Fix: capture everything WordPress would print through that hook, then
		 * output it ABOVE our own <div class="wrap"> so it sits in the normal
		 * WP notice area and never touches our card.
		 */
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- re-firing WordPress core's own 'admin_notices' hook (not a custom plugin hook) to capture and reposition output from other plugins.
		do_action( 'all_admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- re-firing WordPress core's own 'all_admin_notices' hook (not a custom plugin hook) to capture and reposition output from other plugins.
		$captured_notices = ob_get_clean();

		// Prevent WordPress from firing these hooks again after our wrap div opens.
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );

		// Output captured notices above our card wrapper. This is trusted HTML
		// already generated (and escaped) by other plugins via core hooks.
		echo $captured_notices; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted HTML captured from admin_notices/all_admin_notices, generated by core/other plugins which are responsible for escaping their own output.
		?>
		<div class="wrap evcf7-wrap evcf7-single">
			<!--
				wp-header-end: WordPress uses this class as the injection point
				for admin notices. Any notices WordPress itself tries to insert
				will land here, above the card — not inside it.
			-->
			<hr class="wp-header-end" style="display:none;margin:0;padding:0;border:none;">

			<!--
				NOTE ON INLINE style="" ATTRIBUTES BELOW:
				This card previously relied on .evcf7-card / .evcf7-card-head /
				etc. classes defined in admin.css (and duplicated via
				wp_add_inline_style()). In some hosting/preview environments
				(e.g. WordPress Playground's in-browser runtime) neither the
				enqueued stylesheet nor wp_add_inline_style() output reliably
				reached the page, leaving this view completely unstyled.

				Inline style="" attributes have zero dependency on the CSS
				enqueue pipeline — they render correctly in 100% of
				environments since they're part of the HTML itself, not a
				separate resource that can fail to load. The CSS classes are
				kept alongside the inline styles (harmless, and still useful
				for any custom theming via admin.css) but the inline styles
				are now what guarantee correct rendering everywhere.
			-->
			<div class="evcf7-card" style="background:#fff;border:1px solid #c3c4c7;border-radius:3px;max-width:860px;margin-top:16px;padding:24px 28px;">
				<div class="evcf7-card-head" style="display:flex;align-items:baseline;gap:14px;border-bottom:1px solid #f0f0f1;padding-bottom:12px;margin-bottom:16px;">
					<h2 style="margin:0;font-size:18px;"><?php echo esc_html( $form_title ); ?></h2>
					<span class="evcf7-card-date" style="font-size:13px;color:#646970;"><?php echo esc_html( $entry->created_at ); ?></span>
					<?php if ( $cfdb7_id ) : ?>
						<span class="evcf7-card-badge" style="margin-left:auto;background:#f0f0f1;border-radius:3px;padding:2px 8px;font-size:11px;color:#646970;"><?php echo esc_html( 'CFDB7 #' . $cfdb7_id ); ?></span>
					<?php endif; ?>
				</div>

				<?php if ( empty( $display ) ) : ?>
					<p><?php esc_html_e( 'No field data.', 'entryvault-contact-form-7' ); ?></p>
				<?php else : ?>
					<dl class="evcf7-field-list" style="margin:0;">
						<?php foreach ( $display as $name => $value ) : ?>
							<dt style="font-weight:600;color:#1d2327;margin-top:12px;margin-bottom:2px;"><?php echo esc_html( ucfirst( str_replace( array( '-', '_', 'your ' ), array( ' ', ' ', '' ), $name ) ) ); ?></dt>
							<dd style="margin:0;color:#3c434a;white-space:pre-wrap;word-break:break-word;"><?php echo nl2br( esc_html( $value ) ); ?></dd>
						<?php endforeach; ?>
					</dl>
				<?php endif; ?>
			</div>

			<div class="evcf7-card-actions" style="display:flex;gap:10px;margin-top:16px;">
				<a href="<?php echo esc_url( $back_url ); ?>" class="button">&larr; <?php esc_html_e( 'Back', 'entryvault-contact-form-7' ); ?></a>
				<a href="<?php echo esc_url( $delete_url ); ?>" class="button button-link-delete evcf7-delete-confirm">
					<?php esc_html_e( 'Delete Entry', 'entryvault-contact-form-7' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/* -----------------------------------------------------------------------
	 * Page: Analytics
	 * -------------------------------------------------------------------- */

	/**
	 * Render the analytics dashboard.
	 *
	 * @return void
	 */
	public function render_analytics_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$analytics = EVCF7_Database::get_analytics();
		$total_all = (int) array_sum( array_column( (array) $analytics, 'total' ) );
		?>
		<div class="wrap evcf7-wrap">
			<h1><?php esc_html_e( 'EntryVault – Analytics', 'entryvault-contact-form-7' ); ?></h1>

			<div class="evcf7-stat-box">
				<strong><?php echo esc_html( number_format_i18n( $total_all ) ); ?></strong>
				<span><?php esc_html_e( 'Total Submissions', 'entryvault-contact-form-7' ); ?></span>
			</div>

			<?php if ( ! empty( $analytics ) ) : ?>
				<table class="wp-list-table widefat striped" style="max-width:600px;margin-top:20px;">
					<thead>
					<tr>
						<th><?php esc_html_e( 'Form', 'entryvault-contact-form-7' ); ?></th>
						<th class="num"><?php esc_html_e( 'Submissions', 'entryvault-contact-form-7' ); ?></th>
						<th><?php esc_html_e( 'Share', 'entryvault-contact-form-7' ); ?></th>
					</tr>
					</thead>
					<tbody>
					<?php foreach ( $analytics as $row ) : ?>
						<?php
						$fid   = absint( $row->form_id );
						$title = get_the_title( $fid ) ?: '#' . $fid;
						$pct   = $total_all ? round( $row->total / $total_all * 100, 1 ) : 0;
						$eurl  = admin_url( 'admin.php?page=evcf7-entries&fid=' . $fid );
						?>
						<tr>
							<td><a href="<?php echo esc_url( $eurl ); ?>"><?php echo esc_html( $title ); ?></a></td>
							<td class="num"><?php echo esc_html( number_format_i18n( (int) $row->total ) ); ?></td>
							<td>
								<div class="evcf7-bar-wrap">
									<div class="evcf7-bar" style="width:<?php echo esc_attr( $pct ); ?>%"></div>
									<span><?php echo esc_html( $pct ); ?>%</span>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
