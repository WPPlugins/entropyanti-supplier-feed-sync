<?php
/**
 * Safe CSV fetching and parsing for supplier URLs, Google Sheets, and uploaded files.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_CSV_Fetcher
 */
class SGSYNC_CSV_Fetcher {

	/**
	 * Maximum allowed CSV payload size in bytes (10 MB).
	 */
	const MAX_BYTES = 10485760;

	/**
	 * Maximum rows processed per sync to keep memory predictable.
	 */
	const MAX_ROWS = 25000;

	/**
	 * Normalize a public Google Sheets link into a direct CSV export URL.
	 *
	 * Supports standard /spreadsheets/d/{ID}/edit?gid={GID} links and passes
	 * already-exported or non-Google URLs through unchanged.
	 *
	 * @param string $url Raw input URL.
	 * @return string Normalized URL.
	 */
	public static function normalize_feed_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$host = strtolower( $parts['host'] );
		$path = isset( $parts['path'] ) ? $parts['path'] : '';

		// Convert standard Google Sheets editor URLs to CSV export endpoints.
		if ( 'docs.google.com' === $host && preg_match( '#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $path, $matches ) ) {
			// If it is already a /pub?output=csv or /export?format=csv link, keep it.
			if ( false !== strpos( $path, '/export' ) || false !== strpos( $path, '/pub' ) ) {
				return $url;
			}

			$sheet_id = $matches[1];
			$gid      = '';

			if ( ! empty( $parts['query'] ) ) {
				parse_str( $parts['query'], $query_args );
				if ( isset( $query_args['gid'] ) && '' !== $query_args['gid'] ) {
					$gid = preg_replace( '/[^0-9]/', '', (string) $query_args['gid'] );
				}
			}

			if ( '' === $gid && ! empty( $parts['fragment'] ) ) {
				if ( preg_match( '/gid=([0-9]+)/', $parts['fragment'], $frag_match ) ) {
					$gid = $frag_match[1];
				}
			}

			$export_url = 'https://docs.google.com/spreadsheets/d/' . $sheet_id . '/export?format=csv';
			if ( '' !== $gid ) {
				$export_url .= '&gid=' . $gid;
			}
			return $export_url;
		}

		return $url;
	}

	/**
	 * Fetch a remote CSV feed using WordPress's SSRF-safe HTTP client.
	 *
	 * @param string $raw_url Remote CSV or Google Sheets URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function fetch_url( $raw_url ) {
		$url = self::normalize_feed_url( $raw_url );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error(
				'sgsync_invalid_url',
				__( 'Please enter a valid http:// or https:// CSV URL or public Google Sheet link.', 'entropyanti-supplier-feed-sync' )
			);
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error(
				'sgsync_invalid_scheme',
				__( 'Only HTTP and HTTPS URLs are allowed.', 'entropyanti-supplier-feed-sync' )
			);
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 25,
				'redirection'         => 5,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array(
					'Accept' => 'text/csv, text/plain, */*;q=0.5',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'sgsync_fetch_failed',
				sprintf(
					/* translators: %s: HTTP error message */
					__( 'Could not fetch supplier feed: %s', 'entropyanti-supplier-feed-sync' ),
					$response->get_error_message()
				)
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error(
				'sgsync_http_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Supplier feed returned HTTP %d. If this is a Google Sheet, make sure sharing is set to "Anyone with the link can view".', 'entropyanti-supplier-feed-sync' ),
					$status_code
				)
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $body ) ) {
			return new WP_Error(
				'sgsync_empty_feed',
				__( 'The fetched feed is empty.', 'entropyanti-supplier-feed-sync' )
			);
		}

		// Guard against HTML login walls (common with private Google Sheets).
		$trimmed_start = ltrim( substr( $body, 0, 256 ) );
		if ( 0 === stripos( $trimmed_start, '<!DOCTYPE html' ) || 0 === stripos( $trimmed_start, '<html' ) ) {
			return new WP_Error(
				'sgsync_html_response',
				__( 'The URL returned an HTML webpage instead of a CSV file. For Google Sheets, confirm the sheet is publicly viewable.', 'entropyanti-supplier-feed-sync' )
			);
		}

		return array(
			'normalized_url' => $url,
			'raw_csv'        => $body,
			'bytes'          => strlen( $body ),
		);
	}

	/**
	 * Auto-detect the most likely CSV delimiter from the first non-empty line.
	 *
	 * @param string $raw_csv Raw CSV string.
	 * @return string Single-character delimiter.
	 */
	public static function detect_delimiter( $raw_csv ) {
		$first_line = strtok( str_replace( array( "\r\n", "\r" ), "\n", $raw_csv ), "\n" );
		if ( ! is_string( $first_line ) || '' === $first_line ) {
			return ',';
		}

		$candidates = array( ',', ';', "\t", '|' );
		$best       = ',';
		$best_count = 0;

		foreach ( $candidates as $delim ) {
			$count = substr_count( $first_line, $delim );
			if ( $count > $best_count ) {
				$best_count = $count;
				$best       = $delim;
			}
		}

		return $best;
	}

	/**
	 * Parse a raw CSV string into headers and associative row arrays.
	 *
	 * @param string $raw_csv   Raw CSV text.
	 * @param string $delimiter Delimiter character or 'auto'.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_csv( $raw_csv, $delimiter = 'auto' ) {
		if ( ! is_string( $raw_csv ) || '' === trim( $raw_csv ) ) {
			return new WP_Error(
				'sgsync_empty_csv',
				__( 'The CSV content is empty.', 'entropyanti-supplier-feed-sync' )
			);
		}

		if ( strlen( $raw_csv ) > self::MAX_BYTES ) {
			return new WP_Error(
				'sgsync_too_large',
				__( 'CSV exceeds the 10 MB safety limit.', 'entropyanti-supplier-feed-sync' )
			);
		}

		// Strip UTF-8 BOM if present.
		if ( 0 === strncmp( $raw_csv, "\xEF\xBB\xBF", 3 ) ) {
			$raw_csv = substr( $raw_csv, 3 );
		}

		// Normalize line endings.
		$raw_csv = str_replace( array( "\r\n", "\r" ), "\n", $raw_csv );

		$allowed_delims = array( ',', ';', "\t", '|' );
		if ( 'auto' === $delimiter || ! in_array( $delimiter, $allowed_delims, true ) ) {
			$delimiter = self::detect_delimiter( $raw_csv );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory php://temp stream, no disk writes.
		$stream = fopen( 'php://temp', 'r+' );
		if ( false === $stream ) {
			return new WP_Error(
				'sgsync_stream_error',
				__( 'Could not allocate memory stream to parse CSV.', 'entropyanti-supplier-feed-sync' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $stream, $raw_csv );
		rewind( $stream );

		$headers = array();
		while ( false !== ( $row = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) ) {
			$non_empty = array_filter(
				$row,
				static function ( $cell ) {
					return '' !== trim( (string) $cell );
				}
			);
			if ( ! empty( $non_empty ) ) {
				$headers = array_map(
					static function ( $h ) {
						return trim( (string) $h );
					},
					$row
				);
				break;
			}
		}

		if ( empty( $headers ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );
			return new WP_Error(
				'sgsync_no_headers',
				__( 'Could not find a header row in the CSV.', 'entropyanti-supplier-feed-sync' )
			);
		}

		// Ensure unique non-empty header names.
		$clean_headers = array();
		$seen          = array();
		foreach ( $headers as $index => $header ) {
			$name = '' !== $header ? $header : 'column_' . ( $index + 1 );
			if ( isset( $seen[ $name ] ) ) {
				$seen[ $name ]++;
				$name = $name . '_' . $seen[ $name ];
			} else {
				$seen[ $name ] = 1;
			}
			$clean_headers[] = $name;
		}

		$header_count = count( $clean_headers );
		$rows         = array();
		$truncated    = false;

		while ( false !== ( $data = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) ) {
			$non_empty = array_filter(
				$data,
				static function ( $cell ) {
					return '' !== trim( (string) $cell );
				}
			);
			if ( empty( $non_empty ) ) {
				continue;
			}

			if ( count( $rows ) >= self::MAX_ROWS ) {
				$truncated = true;
				break;
			}

			$assoc = array();
			for ( $i = 0; $i < $header_count; $i++ ) {
				$assoc[ $clean_headers[ $i ] ] = isset( $data[ $i ] ) ? trim( (string) $data[ $i ] ) : '';
			}
			$rows[] = $assoc;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream );

		if ( empty( $rows ) ) {
			return new WP_Error(
				'sgsync_no_rows',
				__( 'The CSV has a header row but zero data rows.', 'entropyanti-supplier-feed-sync' )
			);
		}

		return array(
			'headers'    => $clean_headers,
			'rows'       => $rows,
			'delimiter'  => $delimiter,
			'row_count'  => count( $rows ),
			'truncated'  => $truncated,
			'guessed'    => self::guess_column_mapping( $clean_headers ),
		);
	}

	/**
	 * Auto-guess common supplier CSV column names for faster setup.
	 *
	 * @param array<int, string> $headers Parsed CSV headers.
	 * @return array<string, string>
	 */
	public static function guess_column_mapping( $headers ) {
		$map = array(
			'map_sku'           => '',
			'map_stock_qty'     => '',
			'map_stock_status'  => '',
			'map_regular_price' => '',
			'map_sale_price'    => '',
		);

		$patterns = array(
			'map_sku'           => array( 'sku', 'product_sku', 'item_sku', 'variant_sku', 'item_code', 'part_number', 'mpn' ),
			'map_stock_qty'     => array( 'stock_qty', 'stock_quantity', 'qty', 'quantity', 'stock', 'inventory', 'available', 'on_hand' ),
			'map_stock_status'  => array( 'stock_status', 'availability', 'in_stock', 'status' ),
			'map_regular_price' => array( 'regular_price', 'price', 'unit_price', 'cost', 'wholesale_price', 'msrp', 'retail_price' ),
			'map_sale_price'    => array( 'sale_price', 'promo_price', 'discount_price', 'special_price' ),
		);

		foreach ( $patterns as $field => $candidates ) {
			foreach ( $candidates as $candidate ) {
				foreach ( $headers as $header ) {
					$normalized = preg_replace( '/[^a-z0-9]+/', '_', strtolower( trim( $header ) ) );
					$normalized = trim( $normalized, '_' );
					if ( $normalized === $candidate ) {
						$map[ $field ] = $header;
						break 2;
					}
				}
			}
		}

		return $map;
	}
}
