<?php
/**
 * WordPress Admin UI and AJAX endpoints for EntropyAnti Supplier Feed Sync.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_Admin
 */
class SGSYNC_Admin {

	/**
	 * AJAX nonce action name.
	 */
	const NONCE_ACTION = 'sgsync_admin_nonce';

	/**
	 * Batch size for applying SKU updates without PHP timeouts.
	 */
	const APPLY_BATCH_SIZE = 50;

	/**
	 * Register WordPress admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'wp_ajax_sgsync_inspect_feed', array( $this, 'ajax_inspect_feed' ) );
		add_action( 'wp_ajax_sgsync_dry_run', array( $this, 'ajax_dry_run' ) );
		add_action( 'wp_ajax_sgsync_apply_batch', array( $this, 'ajax_apply_batch' ) );
		add_action( 'wp_ajax_sgsync_save_settings', array( $this, 'ajax_save_settings' ) );
		add_action( 'wp_ajax_sgsync_clear_log', array( $this, 'ajax_clear_log' ) );
	}

	/**
	 * Add submenu under WooCommerce.
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'EntropyAnti Supplier Feed Sync', 'entropyanti-supplier-feed-sync' ),
			__( 'Supplier Feed Sync', 'entropyanti-supplier-feed-sync' ),
			'manage_woocommerce',
			'entropyanti-supplier-feed-sync',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue scoped CSS and JS only on the EntropyAnti Supplier Feed Sync admin page.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( 'woocommerce_page_entropyanti-supplier-feed-sync' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'sgsync-admin',
			SGSYNC_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			SGSYNC_VERSION
		);

		wp_enqueue_script(
			'sgsync-admin',
			SGSYNC_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			SGSYNC_VERSION,
			true
		);

		wp_localize_script(
			'sgsync-admin',
			'sgsyncConfig',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
				'settings'  => sgsync_get_settings(),
				'auditLog'  => SGSYNC_Audit_Log::get_entries(),
				'batchSize' => self::APPLY_BATCH_SIZE,
			)
		);
	}

	/**
	 * Verify AJAX nonce and WooCommerce capability.
	 */
	private function verify_request() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to manage WooCommerce stock sync.', 'entropyanti-supplier-feed-sync' ) ),
				403
			);
		}
	}

	/**
	 * Transient key for storing an uploaded CSV per user (1 hour TTL).
	 *
	 * @return string
	 */
	private function get_upload_transient_key() {
		return 'sgsync_upload_' . get_current_user_id();
	}

	/**
	 * Transient key for storing the active Dry-Run diff per user (30 min TTL).
	 *
	 * @return string
	 */
	private function get_dryrun_transient_key() {
		return 'sgsync_dryrun_' . get_current_user_id();
	}

	/**
	 * Sanitize settings array submitted from the admin UI.
	 *
	 * @param array<string, mixed> $raw Raw input fields.
	 * @return array<string, mixed>
	 */
	private function sanitize_settings_input( $raw ) {
		$defaults    = sgsync_get_default_settings();
		$source_type = isset( $raw['source_type'] ) ? sanitize_key( (string) $raw['source_type'] ) : 'url';
		if ( ! in_array( $source_type, array( 'url', 'upload' ), true ) ) {
			$source_type = 'url';
		}

		$delimiter = isset( $raw['delimiter'] ) ? (string) $raw['delimiter'] : 'auto';
		if ( ! in_array( $delimiter, array( 'auto', ',', ';', "\t", '|' ), true ) ) {
			$delimiter = 'auto';
		}

		$rounding = isset( $raw['price_rounding'] ) ? sanitize_key( (string) $raw['price_rounding'] ) : 'none';
		if ( ! in_array( $rounding, array( 'none', 'nearest_cent', 'end_99', 'end_95', 'whole' ), true ) ) {
			$rounding = 'none';
		}

		$max_zero_stock_pct = isset( $raw['max_zero_stock_pct'] ) ? absint( $raw['max_zero_stock_pct'] ) : $defaults['max_zero_stock_pct'];
		$max_zero_stock_pct = min( 100, $max_zero_stock_pct );

		$max_price_drop_pct = isset( $raw['max_price_drop_pct'] ) ? absint( $raw['max_price_drop_pct'] ) : $defaults['max_price_drop_pct'];
		$max_price_drop_pct = min( 100, $max_price_drop_pct );

		return array(
			'source_type'        => $source_type,
			'feed_url'           => isset( $raw['feed_url'] ) ? esc_url_raw( trim( (string) $raw['feed_url'] ) ) : '',
			'delimiter'          => $delimiter,
			'map_sku'            => isset( $raw['map_sku'] ) ? sanitize_text_field( (string) $raw['map_sku'] ) : '',
			'map_stock_qty'      => isset( $raw['map_stock_qty'] ) ? sanitize_text_field( (string) $raw['map_stock_qty'] ) : '',
			'map_stock_status'   => isset( $raw['map_stock_status'] ) ? sanitize_text_field( (string) $raw['map_stock_status'] ) : '',
			'map_regular_price'  => isset( $raw['map_regular_price'] ) ? sanitize_text_field( (string) $raw['map_regular_price'] ) : '',
			'map_sale_price'     => isset( $raw['map_sale_price'] ) ? sanitize_text_field( (string) $raw['map_sale_price'] ) : '',
			'price_formula'      => isset( $raw['price_formula'] ) ? sanitize_text_field( trim( (string) $raw['price_formula'] ) ) : '',
			'price_rounding'     => $rounding,
			'auto_stock_status'  => ! empty( $raw['auto_stock_status'] ) && 'false' !== $raw['auto_stock_status'],
			'max_zero_stock_pct' => $max_zero_stock_pct,
			'block_zero_price'   => ! empty( $raw['block_zero_price'] ) && 'false' !== $raw['block_zero_price'],
			'max_price_drop_pct' => $max_price_drop_pct,
		);
	}

	/**
	 * Load raw CSV text from either a remote URL/Google Sheet or an uploaded file.
	 *
	 * @param string $source_type 'url' or 'upload'.
	 * @param string $feed_url    Remote CSV/Sheet URL.
	 * @return array<string, mixed>|WP_Error
	 */
	private function load_raw_csv( $source_type, $feed_url ) {
		if ( 'upload' === $source_type ) {
			// Check if a fresh file was uploaded in this request.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified in verify_request().
			if ( ! empty( $_FILES['csv_file']['tmp_name'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				$file_name = isset( $_FILES['csv_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['csv_file']['name'] ) ) : 'upload.csv';
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				$file_size = isset( $_FILES['csv_file']['size'] ) ? absint( $_FILES['csv_file']['size'] ) : 0;
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				$tmp_name = isset( $_FILES['csv_file']['tmp_name'] ) ? (string) $_FILES['csv_file']['tmp_name'] : '';

				$ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, array( 'csv', 'txt', 'tsv' ), true ) ) {
					return new WP_Error(
						'sgsync_invalid_ext',
						__( 'Only .csv, .tsv, and .txt files are allowed.', 'entropyanti-supplier-feed-sync' )
					);
				}

				if ( $file_size <= 0 || $file_size > SGSYNC_CSV_Fetcher::MAX_BYTES ) {
					return new WP_Error(
						'sgsync_invalid_size',
						__( 'Uploaded CSV must be non-empty and under 10 MB.', 'entropyanti-supplier-feed-sync' )
					);
				}

				if ( ! is_uploaded_file( $tmp_name ) ) {
					return new WP_Error(
						'sgsync_invalid_upload',
						__( 'Invalid file upload.', 'entropyanti-supplier-feed-sync' )
					);
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading PHP-verified uploaded temp file.
				$raw_csv = file_get_contents( $tmp_name );
				if ( false === $raw_csv ) {
					return new WP_Error(
						'sgsync_read_error',
						__( 'Could not read the uploaded file.', 'entropyanti-supplier-feed-sync' )
					);
				}

				$payload = array(
					'source_label' => 'Upload: ' . $file_name,
					'raw_csv'      => $raw_csv,
				);
				set_transient( $this->get_upload_transient_key(), $payload, HOUR_IN_SECONDS );
				return $payload;
			}

			// Otherwise reuse the previously uploaded CSV for this user session.
			$cached = get_transient( $this->get_upload_transient_key() );
			if ( is_array( $cached ) && ! empty( $cached['raw_csv'] ) ) {
				return $cached;
			}

			return new WP_Error(
				'sgsync_no_upload',
				__( 'Please select a CSV file to upload first.', 'entropyanti-supplier-feed-sync' )
			);
		}

		$fetched = SGSYNC_CSV_Fetcher::fetch_url( $feed_url );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}

		return array(
			'source_label'   => $fetched['normalized_url'],
			'normalized_url' => $fetched['normalized_url'],
			'raw_csv'        => $fetched['raw_csv'],
		);
	}

	/**
	 * AJAX: Inspect a supplier CSV feed (headers + sample rows + auto-guessed columns).
	 */
	public function ajax_inspect_feed() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$source_type = isset( $_POST['source_type'] ) ? sanitize_key( wp_unslash( $_POST['source_type'] ) ) : 'url';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$feed_url = isset( $_POST['feed_url'] ) ? esc_url_raw( wp_unslash( $_POST['feed_url'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$delimiter = isset( $_POST['delimiter'] ) ? sanitize_text_field( wp_unslash( $_POST['delimiter'] ) ) : 'auto';
		if ( 'tab' === $delimiter ) {
			$delimiter = "\t";
		}

		$loaded = $this->load_raw_csv( $source_type, $feed_url );
		if ( is_wp_error( $loaded ) ) {
			wp_send_json_error( array( 'message' => $loaded->get_error_message() ), 400 );
		}

		$parsed = SGSYNC_CSV_Fetcher::parse_csv( $loaded['raw_csv'], $delimiter );
		if ( is_wp_error( $parsed ) ) {
			wp_send_json_error( array( 'message' => $parsed->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'source_label'   => $loaded['source_label'],
				'normalized_url' => isset( $loaded['normalized_url'] ) ? $loaded['normalized_url'] : '',
				'headers'        => $parsed['headers'],
				'sample_rows'    => array_slice( $parsed['rows'], 0, 5 ),
				'row_count'      => $parsed['row_count'],
				'delimiter'      => "\t" === $parsed['delimiter'] ? 'tab' : $parsed['delimiter'],
				'truncated'      => $parsed['truncated'],
				'guessed'        => $parsed['guessed'],
			)
		);
	}

	/**
	 * AJAX: Save mapping & safety settings as defaults.
	 */
	public function ajax_save_settings() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$raw_input = wp_unslash( $_POST );
		if ( isset( $raw_input['delimiter'] ) && 'tab' === $raw_input['delimiter'] ) {
			$raw_input['delimiter'] = "\t";
		}

		$clean = $this->sanitize_settings_input( $raw_input );

		if ( '' !== $clean['price_formula'] ) {
			$valid = SGSYNC_Price_Formula::validate( $clean['price_formula'] );
			if ( is_wp_error( $valid ) ) {
				wp_send_json_error( array( 'message' => $valid->get_error_message() ), 400 );
			}
		}

		update_option( SGSYNC_OPTION_SETTINGS, $clean, false );

		wp_send_json_success(
			array(
				'message'  => __( 'Mapping and Anomaly Guard settings saved.', 'entropyanti-supplier-feed-sync' ),
				'settings' => $clean,
			)
		);
	}

	/**
	 * Transient key for storing a single Dry-Run batch chunk per user (30 min TTL).
	 *
	 * @param string $token       Dry-run session token.
	 * @param int    $batch_index Zero-based batch index.
	 * @return string
	 */
	private function get_dryrun_batch_transient_key( $token, $batch_index ) {
		return 'sgsync_drb_' . get_current_user_id() . '_' . substr( md5( (string) $token ), 0, 8 ) . '_' . absint( $batch_index );
	}

	/**
	 * Remove any leftover batch transients from a previous dry-run for this user.
	 */
	private function clear_previous_dryrun_transients() {
		$prev = get_transient( $this->get_dryrun_transient_key() );
		if ( is_array( $prev ) && ! empty( $prev['token'] ) && ! empty( $prev['batch_count'] ) ) {
			$count = absint( $prev['batch_count'] );
			for ( $i = 0; $i < $count; $i++ ) {
				delete_transient( $this->get_dryrun_batch_transient_key( $prev['token'], $i ) );
			}
		}
		delete_transient( $this->get_dryrun_transient_key() );
	}

	/**
	 * AJAX: Run mandatory Dry-Run Diff Preview + Anomaly Guard check.
	 */
	public function ajax_dry_run() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$raw_input = wp_unslash( $_POST );
		if ( isset( $raw_input['delimiter'] ) && 'tab' === $raw_input['delimiter'] ) {
			$raw_input['delimiter'] = "\t";
		}

		$settings = $this->sanitize_settings_input( $raw_input );

		$loaded = $this->load_raw_csv( $settings['source_type'], $settings['feed_url'] );
		if ( is_wp_error( $loaded ) ) {
			wp_send_json_error( array( 'message' => $loaded->get_error_message() ), 400 );
		}

		$parsed = SGSYNC_CSV_Fetcher::parse_csv( $loaded['raw_csv'], $settings['delimiter'] );
		if ( is_wp_error( $parsed ) ) {
			wp_send_json_error( array( 'message' => $parsed->get_error_message() ), 400 );
		}

		$diff = SGSYNC_Sync_Engine::build_dry_run( $parsed['rows'], $settings );
		if ( is_wp_error( $diff ) ) {
			wp_send_json_error( array( 'message' => $diff->get_error_message() ), 400 );
		}

		// Save settings on dry-run so returning merchants have 1-click setup.
		update_option( SGSYNC_OPTION_SETTINGS, $settings, false );

		$this->clear_previous_dryrun_transients();

		$token         = wp_generate_password( 20, false, false );
		$chunks        = array_chunk( $diff['changes'], self::APPLY_BATCH_SIZE );
		$total_changes = count( $diff['changes'] );

		foreach ( $chunks as $batch_index => $chunk ) {
			set_transient(
				$this->get_dryrun_batch_transient_key( $token, $batch_index ),
				$chunk,
				30 * MINUTE_IN_SECONDS
			);
		}

		set_transient(
			$this->get_dryrun_transient_key(),
			array(
				'token'         => $token,
				'created_at'    => microtime( true ),
				'source_label'  => $loaded['source_label'],
				'metrics'       => $diff['metrics'],
				'guard'         => $diff['guard'],
				'total_changes' => $total_changes,
				'batch_count'   => count( $chunks ),
			),
			30 * MINUTE_IN_SECONDS
		);

		wp_send_json_success(
			array(
				'token'            => $token,
				'source_label'     => $loaded['source_label'],
				'metrics'          => $diff['metrics'],
				'guard'            => $diff['guard'],
				'preview_changes'  => array_slice( $diff['changes'], 0, 200 ),
				'total_changes'    => $total_changes,
				'unmatched_sample' => $diff['unmatched_sample'],
			)
		);
	}

	/**
	 * AJAX: Apply a verified Dry-Run diff in safe batches of APPLY_BATCH_SIZE.
	 */
	public function ajax_apply_batch() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$override_guard = isset( $_POST['override_guard'] ) && '1' === (string) wp_unslash( $_POST['override_guard'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$started_ms = isset( $_POST['started_ms'] ) ? absint( $_POST['started_ms'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$acc_updated = isset( $_POST['acc_updated'] ) ? absint( $_POST['acc_updated'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$acc_errors = isset( $_POST['acc_errors'] ) ? absint( $_POST['acc_errors'] ) : 0;

		$snapshot = get_transient( $this->get_dryrun_transient_key() );
		if ( ! is_array( $snapshot ) || empty( $snapshot['token'] ) || ! hash_equals( (string) $snapshot['token'], $token ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Dry-run preview expired or invalid. Please run Dry-Run Preview again.', 'entropyanti-supplier-feed-sync' ) ),
				400
			);
		}

		$guard_blocked = ! empty( $snapshot['guard']['blocked'] );
		if ( $guard_blocked && ! $override_guard ) {
			wp_send_json_error(
				array( 'message' => __( 'Sync blocked by Anomaly Guard. Review the flagged items and check the override confirmation if you intentionally want to apply.', 'entropyanti-supplier-feed-sync' ) ),
				400
			);
		}

		$total       = isset( $snapshot['total_changes'] ) ? absint( $snapshot['total_changes'] ) : 0;
		$batch_index = (int) floor( $offset / self::APPLY_BATCH_SIZE );
		$batch_key   = $this->get_dryrun_batch_transient_key( $token, $batch_index );

		if ( $total > 0 ) {
			$batch = get_transient( $batch_key );
			if ( ! is_array( $batch ) ) {
				wp_send_json_error(
					array( 'message' => __( 'Dry-run batch expired or already applied. Please run Dry-Run Preview again.', 'entropyanti-supplier-feed-sync' ) ),
					400
				);
			}
			delete_transient( $batch_key );
		} else {
			$batch = array();
		}

		$result        = SGSYNC_Sync_Engine::apply_batch( $batch );
		$new_offset    = min( $total, $offset + count( $batch ) );
		$total_updated = $acc_updated + (int) $result['updated'];
		$total_errors  = $acc_errors + count( $result['errors'] );
		$done          = $new_offset >= $total;

		$audit_entry = null;
		if ( $done ) {
			$now_ms      = (int) round( microtime( true ) * 1000 );
			$duration_ms = $started_ms > 0 ? max( 0, $now_ms - $started_ms ) : 0;

			$guard_status = 'passed';
			if ( $guard_blocked && $override_guard ) {
				$guard_status = 'overridden';
			}

			$audit_entry = SGSYNC_Audit_Log::record(
				array(
					'source_label' => isset( $snapshot['source_label'] ) ? $snapshot['source_label'] : '',
					'rows_scanned' => isset( $snapshot['metrics']['rows_scanned'] ) ? $snapshot['metrics']['rows_scanned'] : 0,
					'matched'      => isset( $snapshot['metrics']['matched'] ) ? $snapshot['metrics']['matched'] : 0,
					'updated'      => $total_updated,
					'unchanged'    => isset( $snapshot['metrics']['unchanged'] ) ? $snapshot['metrics']['unchanged'] : 0,
					'unmatched'    => isset( $snapshot['metrics']['unmatched'] ) ? $snapshot['metrics']['unmatched'] : 0,
					'errors'       => $total_errors,
					'guard_status' => $guard_status,
					'duration_ms'  => $duration_ms,
				)
			);

			delete_transient( $this->get_dryrun_transient_key() );
		}

		wp_send_json_success(
			array(
				'done'          => $done,
				'processed'     => $new_offset,
				'total'         => $total,
				'batch_updated' => $result['updated'],
				'batch_errors'  => $result['errors'],
				'total_updated' => $total_updated,
				'total_errors'  => $total_errors,
				'audit_entry'   => $audit_entry,
				'audit_log'     => $done ? SGSYNC_Audit_Log::get_entries() : null,
			)
		);
	}

	/**
	 * AJAX: Clear audit log.
	 */
	public function ajax_clear_log() {
		$this->verify_request();
		SGSYNC_Audit_Log::clear();
		wp_send_json_success( array( 'audit_log' => array() ) );
	}

	/**
	 * Render the WooCommerce -> Supplier Feed Sync admin page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'entropyanti-supplier-feed-sync' ) );
		}

		$settings = sgsync_get_settings();
		?>
		<div class="wrap sgsync-wrap">
			<div class="sgsync-header">
				<div>
					<h1><?php esc_html_e( 'EntropyAnti Supplier Feed Sync', 'entropyanti-supplier-feed-sync' ); ?></h1>
					<p class="sgsync-subtitle">
						<?php esc_html_e( 'Update WooCommerce SKU stock and prices from a supplier CSV or public Google Sheet. Every run previews changes first and checks Anomaly Guard before writing.', 'entropyanti-supplier-feed-sync' ); ?>
					</p>
				</div>
				<span class="sgsync-badge">v<?php echo esc_html( SGSYNC_VERSION ); ?> &middot; HPOS Native</span>
			</div>

			<div class="sgsync-tabs" role="tablist">
				<button type="button" class="sgsync-tab is-active" data-tab="sync" role="tab" aria-selected="true">
					<?php esc_html_e( 'Sync & Dry-Run', 'entropyanti-supplier-feed-sync' ); ?>
				</button>
				<button type="button" class="sgsync-tab" data-tab="log" role="tab" aria-selected="false">
					<?php esc_html_e( 'Audit Log (Last 20 Runs)', 'entropyanti-supplier-feed-sync' ); ?>
				</button>
			</div>

			<div id="sgsync-notice" class="sgsync-notice" hidden></div>

			<!-- TAB 1: SYNC WORKFLOW -->
			<div id="sgsync-panel-sync" class="sgsync-panel">
				<!-- Step 1: Supplier Feed -->
				<section class="sgsync-card">
					<div class="sgsync-card-head">
						<span class="sgsync-step-num">1</span>
						<div>
							<h2><?php esc_html_e( 'Supplier Feed Source', 'entropyanti-supplier-feed-sync' ); ?></h2>
							<p><?php esc_html_e( 'Connect a CSV URL, a public Google Sheet link, or upload a CSV file.', 'entropyanti-supplier-feed-sync' ); ?></p>
						</div>
					</div>

					<div class="sgsync-source-toggle">
						<label class="sgsync-radio">
							<input type="radio" name="sgsync_source_type" value="url" <?php checked( $settings['source_type'], 'url' ); ?> />
							<span><?php esc_html_e( 'CSV URL or Public Google Sheet', 'entropyanti-supplier-feed-sync' ); ?></span>
						</label>
						<label class="sgsync-radio">
							<input type="radio" name="sgsync_source_type" value="upload" <?php checked( $settings['source_type'], 'upload' ); ?> />
							<span><?php esc_html_e( 'Upload CSV File', 'entropyanti-supplier-feed-sync' ); ?></span>
						</label>
					</div>

					<div id="sgsync-source-url-box" class="sgsync-field-row">
						<label for="sgsync-feed-url"><?php esc_html_e( 'Feed URL', 'entropyanti-supplier-feed-sync' ); ?></label>
						<input
							type="url"
							id="sgsync-feed-url"
							class="regular-text sgsync-input-wide"
							value="<?php echo esc_attr( $settings['feed_url'] ); ?>"
							placeholder="https://supplier.example.com/stock.csv or https://docs.google.com/spreadsheets/d/.../edit"
						/>
						<p class="description">
							<?php esc_html_e( 'Google Sheets links are automatically converted to CSV export URLs. Make sure sharing is set to "Anyone with the link can view".', 'entropyanti-supplier-feed-sync' ); ?>
						</p>
					</div>

					<div id="sgsync-source-upload-box" class="sgsync-field-row" hidden>
						<label for="sgsync-csv-file"><?php esc_html_e( 'CSV File (max 10 MB)', 'entropyanti-supplier-feed-sync' ); ?></label>
						<input type="file" id="sgsync-csv-file" accept=".csv,.tsv,.txt" />
					</div>

					<div class="sgsync-inline-controls">
						<div>
							<label for="sgsync-delimiter"><?php esc_html_e( 'Delimiter', 'entropyanti-supplier-feed-sync' ); ?></label>
							<select id="sgsync-delimiter">
								<option value="auto" <?php selected( $settings['delimiter'], 'auto' ); ?>><?php esc_html_e( 'Auto-detect', 'entropyanti-supplier-feed-sync' ); ?></option>
								<option value="," <?php selected( $settings['delimiter'], ',' ); ?>><?php esc_html_e( 'Comma (,)', 'entropyanti-supplier-feed-sync' ); ?></option>
								<option value=";" <?php selected( $settings['delimiter'], ';' ); ?>><?php esc_html_e( 'Semicolon (;)', 'entropyanti-supplier-feed-sync' ); ?></option>
								<option value="tab" <?php selected( $settings['delimiter'], "\t" ); ?>><?php esc_html_e( 'Tab', 'entropyanti-supplier-feed-sync' ); ?></option>
								<option value="|" <?php selected( $settings['delimiter'], '|' ); ?>><?php esc_html_e( 'Pipe (|)', 'entropyanti-supplier-feed-sync' ); ?></option>
							</select>
						</div>

						<button type="button" id="sgsync-btn-inspect" class="button button-secondary">
							<?php esc_html_e( 'Fetch & Read Columns', 'entropyanti-supplier-feed-sync' ); ?>
						</button>
					</div>

					<div id="sgsync-feed-meta" class="sgsync-meta-bar" hidden></div>
				</section>

				<!-- Step 2: Column Mapper & Safety Guardrails -->
				<section class="sgsync-card">
					<div class="sgsync-card-head">
						<span class="sgsync-step-num">2</span>
						<div>
							<h2><?php esc_html_e( 'Column Mapping & Anomaly Guard', 'entropyanti-supplier-feed-sync' ); ?></h2>
							<p><?php esc_html_e( 'Only mapped stock and price fields are updated. Product titles, descriptions, categories, and images are never touched.', 'entropyanti-supplier-feed-sync' ); ?></p>
						</div>
					</div>

					<div class="sgsync-grid-2">
						<div>
							<h3><?php esc_html_e( 'SKU & Field Mapping', 'entropyanti-supplier-feed-sync' ); ?></h3>
							<div class="sgsync-map-grid">
								<label for="sgsync-map-sku"><?php esc_html_e( 'SKU Column (Required)', 'entropyanti-supplier-feed-sync' ); ?></label>
								<select id="sgsync-map-sku" class="sgsync-col-select" data-saved="<?php echo esc_attr( $settings['map_sku'] ); ?>">
									<option value=""><?php esc_html_e( '-- Fetch feed to load columns --', 'entropyanti-supplier-feed-sync' ); ?></option>
								</select>

								<label for="sgsync-map-qty"><?php esc_html_e( 'Stock Quantity', 'entropyanti-supplier-feed-sync' ); ?></label>
								<select id="sgsync-map-qty" class="sgsync-col-select" data-saved="<?php echo esc_attr( $settings['map_stock_qty'] ); ?>">
									<option value=""><?php esc_html_e( '-- Do not update --', 'entropyanti-supplier-feed-sync' ); ?></option>
								</select>

								<label for="sgsync-map-status"><?php esc_html_e( 'Stock Status', 'entropyanti-supplier-feed-sync' ); ?></label>
								<select id="sgsync-map-status" class="sgsync-col-select" data-saved="<?php echo esc_attr( $settings['map_stock_status'] ); ?>">
									<option value=""><?php esc_html_e( '-- Do not update --', 'entropyanti-supplier-feed-sync' ); ?></option>
								</select>

								<label for="sgsync-map-price"><?php esc_html_e( 'Regular Price', 'entropyanti-supplier-feed-sync' ); ?></label>
								<select id="sgsync-map-price" class="sgsync-col-select" data-saved="<?php echo esc_attr( $settings['map_regular_price'] ); ?>">
									<option value=""><?php esc_html_e( '-- Do not update --', 'entropyanti-supplier-feed-sync' ); ?></option>
								</select>

								<label for="sgsync-map-sale"><?php esc_html_e( 'Sale Price', 'entropyanti-supplier-feed-sync' ); ?></label>
								<select id="sgsync-map-sale" class="sgsync-col-select" data-saved="<?php echo esc_attr( $settings['map_sale_price'] ); ?>">
									<option value=""><?php esc_html_e( '-- Do not update --', 'entropyanti-supplier-feed-sync' ); ?></option>
								</select>
							</div>

							<div class="sgsync-subgrid">
								<div>
									<label for="sgsync-price-formula"><?php esc_html_e( 'Optional Price Markup Formula', 'entropyanti-supplier-feed-sync' ); ?></label>
									<input
										type="text"
										id="sgsync-price-formula"
										value="<?php echo esc_attr( $settings['price_formula'] ); ?>"
										placeholder="price * 1.4"
									/>
									<p class="description"><?php esc_html_e( 'Examples: price * 1.4, price * 1.25 + 2, (price + 3) * 1.2', 'entropyanti-supplier-feed-sync' ); ?></p>
								</div>

								<div>
									<label for="sgsync-price-rounding"><?php esc_html_e( 'Price Rounding', 'entropyanti-supplier-feed-sync' ); ?></label>
									<select id="sgsync-price-rounding">
										<option value="none" <?php selected( $settings['price_rounding'], 'none' ); ?>><?php esc_html_e( 'Exact (2 decimals)', 'entropyanti-supplier-feed-sync' ); ?></option>
										<option value="end_99" <?php selected( $settings['price_rounding'], 'end_99' ); ?>><?php esc_html_e( 'End in .99', 'entropyanti-supplier-feed-sync' ); ?></option>
										<option value="end_95" <?php selected( $settings['price_rounding'], 'end_95' ); ?>><?php esc_html_e( 'End in .95', 'entropyanti-supplier-feed-sync' ); ?></option>
										<option value="whole" <?php selected( $settings['price_rounding'], 'whole' ); ?>><?php esc_html_e( 'Nearest whole number', 'entropyanti-supplier-feed-sync' ); ?></option>
									</select>
								</div>
							</div>

							<label class="sgsync-checkbox">
								<input type="checkbox" id="sgsync-auto-status" <?php checked( ! empty( $settings['auto_stock_status'] ) ); ?> />
								<span><?php esc_html_e( 'Automatically set status to In Stock (> 0) or Out of Stock (0) when syncing Stock Quantity', 'entropyanti-supplier-feed-sync' ); ?></span>
							</label>
						</div>

						<div class="sgsync-guard-box">
							<h3><?php esc_html_e( 'Anomaly Guard Rules', 'entropyanti-supplier-feed-sync' ); ?></h3>
							<p class="description">
								<?php esc_html_e( 'Blocks the sync automatically if a corrupted supplier CSV would wipe out your inventory or set broken prices.', 'entropyanti-supplier-feed-sync' ); ?>
							</p>

							<div class="sgsync-guard-field">
								<label for="sgsync-max-zero-pct"><?php esc_html_e( 'Abort if in-stock SKUs dropping to 0 exceeds (%)', 'entropyanti-supplier-feed-sync' ); ?></label>
								<input type="number" id="sgsync-max-zero-pct" min="0" max="100" value="<?php echo esc_attr( (string) $settings['max_zero_stock_pct'] ); ?>" />
							</div>

							<div class="sgsync-guard-field">
								<label for="sgsync-max-drop-pct"><?php esc_html_e( 'Abort if any single SKU price drops by (%) or more', 'entropyanti-supplier-feed-sync' ); ?></label>
								<input type="number" id="sgsync-max-drop-pct" min="0" max="100" value="<?php echo esc_attr( (string) $settings['max_price_drop_pct'] ); ?>" />
							</div>

							<label class="sgsync-checkbox">
								<input type="checkbox" id="sgsync-block-zero-price" <?php checked( ! empty( $settings['block_zero_price'] ) ); ?> />
								<span><?php esc_html_e( 'Block any zero or negative price ($0.00 or less)', 'entropyanti-supplier-feed-sync' ); ?></span>
							</label>
						</div>
					</div>

					<div class="sgsync-actions-row">
						<button type="button" id="sgsync-btn-dry-run" class="button button-primary button-large">
							<?php esc_html_e( 'Run Dry-Run Diff Preview', 'entropyanti-supplier-feed-sync' ); ?>
						</button>
						<button type="button" id="sgsync-btn-save" class="button button-secondary">
							<?php esc_html_e( 'Save Default Settings', 'entropyanti-supplier-feed-sync' ); ?>
						</button>
					</div>
				</section>

				<!-- Step 3: Dry-Run Preview & Apply -->
				<section id="sgsync-preview-card" class="sgsync-card" hidden>
					<div class="sgsync-card-head">
						<span class="sgsync-step-num">3</span>
						<div>
							<h2><?php esc_html_e( 'Dry-Run Diff Preview & Apply', 'entropyanti-supplier-feed-sync' ); ?></h2>
							<p><?php esc_html_e( 'No store data has changed yet. Review the before/after values below before applying.', 'entropyanti-supplier-feed-sync' ); ?></p>
						</div>
					</div>

					<div id="sgsync-kpis" class="sgsync-kpis"></div>

					<div id="sgsync-guard-banner" class="sgsync-guard-banner" hidden></div>

					<div id="sgsync-unmatched-note" class="sgsync-meta-bar" hidden></div>

					<div class="sgsync-table-wrap">
						<table class="widefat striped sgsync-diff-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'SKU', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Product', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Stock Qty', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Stock Status', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Regular Price', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Sale Price', 'entropyanti-supplier-feed-sync' ); ?></th>
								</tr>
							</thead>
							<tbody id="sgsync-diff-tbody"></tbody>
						</table>
					</div>

					<div id="sgsync-override-wrap" class="sgsync-override-wrap" hidden>
						<label class="sgsync-checkbox">
							<input type="checkbox" id="sgsync-override-check" />
							<span><?php esc_html_e( 'I reviewed the Anomaly Guard alerts above and intentionally want to apply these changes.', 'entropyanti-supplier-feed-sync' ); ?></span>
						</label>
					</div>

					<div id="sgsync-progress-wrap" class="sgsync-progress-wrap" hidden>
						<div class="sgsync-progress-bar">
							<div id="sgsync-progress-fill" class="sgsync-progress-fill" style="width:0%"></div>
						</div>
						<p id="sgsync-progress-text" class="description"></p>
					</div>

					<div class="sgsync-actions-row">
						<button type="button" id="sgsync-btn-apply" class="button button-primary button-large" disabled>
							<?php esc_html_e( 'Apply Verified Sync', 'entropyanti-supplier-feed-sync' ); ?>
						</button>
					</div>
				</section>
			</div>

			<!-- TAB 2: AUDIT LOG -->
			<div id="sgsync-panel-log" class="sgsync-panel" hidden>
				<section class="sgsync-card">
					<div class="sgsync-card-head sgsync-card-head-split">
						<div>
							<h2><?php esc_html_e( 'Recent Sync Runs', 'entropyanti-supplier-feed-sync' ); ?></h2>
							<p><?php esc_html_e( 'Stores the last 20 completed sync runs with matched, updated, and Anomaly Guard status.', 'entropyanti-supplier-feed-sync' ); ?></p>
						</div>
						<button type="button" id="sgsync-btn-clear-log" class="button button-secondary">
							<?php esc_html_e( 'Clear Log', 'entropyanti-supplier-feed-sync' ); ?>
						</button>
					</div>

					<div class="sgsync-table-wrap">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Time (UTC)', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'User', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Source', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Scanned', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Updated', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Unchanged', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Unmatched', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Guard', 'entropyanti-supplier-feed-sync' ); ?></th>
									<th><?php esc_html_e( 'Duration', 'entropyanti-supplier-feed-sync' ); ?></th>
								</tr>
							</thead>
							<tbody id="sgsync-log-tbody"></tbody>
						</table>
					</div>
				</section>
			</div>
		</div>
		<?php
	}
}
