<?php
/**
 * HPOS-native WooCommerce SKU matching, Dry-Run Diff Preview, and batched Apply engine.
 *
 * Uses strictly WooCommerce CRUD APIs (wc_get_product_id_by_sku, wc_get_product, $product->save())
 * and never overwrites product titles, descriptions, categories, or images.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_Sync_Engine
 */
class SGSYNC_Sync_Engine {

	/**
	 * Normalize a supplier stock status string into a valid WooCommerce stock status.
	 *
	 * @param string $raw Raw status text from CSV.
	 * @return string|null One of 'instock', 'outofstock', 'onbackorder', or null if unrecognized/blank.
	 */
	public static function normalize_stock_status( $raw ) {
		$val = strtolower( trim( (string) $raw ) );
		if ( '' === $val ) {
			return null;
		}

		$in_stock     = array( 'instock', 'in stock', 'in_stock', 'available', 'yes', 'true', '1', 'y' );
		$out_of_stock = array( 'outofstock', 'out of stock', 'out_of_stock', 'unavailable', 'no', 'false', '0', 'n', 'sold out', 'soldout' );
		$backorder    = array( 'onbackorder', 'on backorder', 'backorder', 'preorder', 'pre-order' );

		if ( in_array( $val, $in_stock, true ) ) {
			return 'instock';
		}
		if ( in_array( $val, $out_of_stock, true ) ) {
			return 'outofstock';
		}
		if ( in_array( $val, $backorder, true ) ) {
			return 'onbackorder';
		}

		return null;
	}

	/**
	 * Format a numeric price cleanly for WooCommerce storage/comparison.
	 *
	 * @param float $price Numeric price.
	 * @return string Formatted decimal string (2 decimals).
	 */
	public static function format_price( $price ) {
		return number_format( (float) $price, 2, '.', '' );
	}

	/**
	 * Build a Dry-Run Diff without mutating any WooCommerce products.
	 *
	 * @param array<int, array<string, string>> $rows     Parsed CSV rows.
	 * @param array<string, mixed>              $settings Mapping and safety settings.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function build_dry_run( $rows, $settings ) {
		$map_sku           = isset( $settings['map_sku'] ) ? (string) $settings['map_sku'] : '';
		$map_stock_qty     = isset( $settings['map_stock_qty'] ) ? (string) $settings['map_stock_qty'] : '';
		$map_stock_status  = isset( $settings['map_stock_status'] ) ? (string) $settings['map_stock_status'] : '';
		$map_regular_price = isset( $settings['map_regular_price'] ) ? (string) $settings['map_regular_price'] : '';
		$map_sale_price    = isset( $settings['map_sale_price'] ) ? (string) $settings['map_sale_price'] : '';
		$price_formula     = isset( $settings['price_formula'] ) ? trim( (string) $settings['price_formula'] ) : '';
		$price_rounding    = isset( $settings['price_rounding'] ) ? (string) $settings['price_rounding'] : 'none';
		$auto_stock_status = ! isset( $settings['auto_stock_status'] ) || (bool) $settings['auto_stock_status'];

		if ( '' === $map_sku ) {
			return new WP_Error(
				'sgsync_missing_sku_col',
				__( 'Please select which CSV column contains the SKU.', 'entropyanti-supplier-feed-sync' )
			);
		}

		if ( '' === $map_stock_qty && '' === $map_stock_status && '' === $map_regular_price && '' === $map_sale_price ) {
			return new WP_Error(
				'sgsync_missing_target_col',
				__( 'Map at least one field to update (Stock Quantity, Stock Status, Regular Price, or Sale Price).', 'entropyanti-supplier-feed-sync' )
			);
		}

		if ( '' !== $price_formula ) {
			$valid = SGSYNC_Price_Formula::validate( $price_formula );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		$changes           = array();
		$unmatched_sample  = array();
		$matched_count     = 0;
		$unchanged_count   = 0;
		$unmatched_count   = 0;
		$in_stock_baseline = 0;
		$seen_skus         = array();

		foreach ( $rows as $row ) {
			$sku = isset( $row[ $map_sku ] ) ? trim( (string) $row[ $map_sku ] ) : '';
			if ( '' === $sku ) {
				continue;
			}

			// Keep last row per duplicate SKU cleanly by skipping earlier duplicates? Better: deduplicate by keeping latest row.
			$seen_skus[ $sku ] = $row;
		}

		foreach ( $seen_skus as $sku => $row ) {
			$product_id = wc_get_product_id_by_sku( $sku );
			if ( ! $product_id ) {
				$unmatched_count++;
				if ( count( $unmatched_sample ) < 15 ) {
					$unmatched_sample[] = $sku;
				}
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				$unmatched_count++;
				continue;
			}

			$matched_count++;

			$old_manage_stock  = (bool) $product->get_manage_stock();
			$old_stock_qty     = $product->get_stock_quantity();
			$old_stock_status  = (string) $product->get_stock_status();
			$old_regular_price = (string) $product->get_regular_price();
			$old_sale_price    = (string) $product->get_sale_price();

			$was_in_stock = ( 'instock' === $old_stock_status ) || ( $old_manage_stock && null !== $old_stock_qty && (int) $old_stock_qty > 0 );
			if ( $was_in_stock ) {
				$in_stock_baseline++;
			}

			$item = array(
				'product_id'        => (int) $product_id,
				'sku'               => $sku,
				'name'              => (string) $product->get_name(),
				'was_in_stock'      => $was_in_stock,
				'old_stock_qty'     => null !== $old_stock_qty ? (int) $old_stock_qty : null,
				'new_stock_qty'     => null,
				'old_stock_status'  => $old_stock_status,
				'new_stock_status'  => null,
				'old_regular_price' => $old_regular_price,
				'new_regular_price' => null,
				'old_sale_price'    => $old_sale_price,
				'new_sale_price'    => null,
				'changed_fields'    => array(),
			);

			// 1. Stock Quantity.
			if ( '' !== $map_stock_qty && isset( $row[ $map_stock_qty ] ) && '' !== trim( (string) $row[ $map_stock_qty ] ) ) {
				$parsed_qty = SGSYNC_Price_Formula::parse_number( $row[ $map_stock_qty ] );
				if ( null !== $parsed_qty ) {
					$new_qty = max( 0, (int) round( $parsed_qty ) );
					if ( ! $old_manage_stock || (int) $old_stock_qty !== $new_qty ) {
						$item['new_stock_qty']    = $new_qty;
						$item['changed_fields'][] = 'stock_qty';
					}
					if ( $auto_stock_status && '' === $map_stock_status ) {
						$derived_status = $new_qty > 0 ? 'instock' : 'outofstock';
						if ( $derived_status !== $old_stock_status ) {
							$item['new_stock_status'] = $derived_status;
							$item['changed_fields'][] = 'stock_status';
						}
					}
				}
			}

			// 2. Explicit Stock Status.
			if ( '' !== $map_stock_status && isset( $row[ $map_stock_status ] ) ) {
				$normalized_status = self::normalize_stock_status( $row[ $map_stock_status ] );
				if ( null !== $normalized_status && $normalized_status !== $old_stock_status ) {
					$item['new_stock_status'] = $normalized_status;
					if ( ! in_array( 'stock_status', $item['changed_fields'], true ) ) {
						$item['changed_fields'][] = 'stock_status';
					}
				}
			}

			// 3. Regular Price.
			if ( '' !== $map_regular_price && isset( $row[ $map_regular_price ] ) && '' !== trim( (string) $row[ $map_regular_price ] ) ) {
				$base_price = SGSYNC_Price_Formula::parse_number( $row[ $map_regular_price ] );
				if ( null !== $base_price ) {
					$evaluated = SGSYNC_Price_Formula::evaluate( $base_price, $price_formula, $price_rounding );
					if ( is_wp_error( $evaluated ) ) {
						return $evaluated;
					}
					$new_price_str = self::format_price( $evaluated );
					$old_price_cmp = '' !== $old_regular_price ? self::format_price( (float) $old_regular_price ) : '';
					if ( $new_price_str !== $old_price_cmp ) {
						$item['new_regular_price'] = $new_price_str;
						$item['changed_fields'][]  = 'regular_price';
					}
				}
			}

			// 4. Sale Price.
			if ( '' !== $map_sale_price && isset( $row[ $map_sale_price ] ) && '' !== trim( (string) $row[ $map_sale_price ] ) ) {
				$base_sale = SGSYNC_Price_Formula::parse_number( $row[ $map_sale_price ] );
				if ( null !== $base_sale ) {
					$evaluated_sale = SGSYNC_Price_Formula::evaluate( $base_sale, $price_formula, $price_rounding );
					if ( is_wp_error( $evaluated_sale ) ) {
						return $evaluated_sale;
					}
					$new_sale_str = self::format_price( $evaluated_sale );
					$old_sale_cmp = '' !== $old_sale_price ? self::format_price( (float) $old_sale_price ) : '';
					if ( $new_sale_str !== $old_sale_cmp ) {
						$item['new_sale_price']   = $new_sale_str;
						$item['changed_fields'][] = 'sale_price';
					}
				}
			}

			if ( empty( $item['changed_fields'] ) ) {
				$unchanged_count++;
			} else {
				$changes[] = $item;
			}
		}

		$metrics = array(
			'rows_scanned'      => count( $rows ),
			'unique_skus'       => count( $seen_skus ),
			'matched'           => $matched_count,
			'will_update'       => count( $changes ),
			'unchanged'         => $unchanged_count,
			'unmatched'         => $unmatched_count,
			'in_stock_baseline' => $in_stock_baseline,
		);

		$guard = SGSYNC_Anomaly_Guard::evaluate( $changes, $metrics, $settings );

		return array(
			'metrics'          => $metrics,
			'guard'            => $guard,
			'changes'          => $changes,
			'unmatched_sample' => $unmatched_sample,
		);
	}

	/**
	 * Apply a batch of pre-computed dry-run changes using WooCommerce CRUD APIs.
	 *
	 * @param array<int, array<string, mixed>> $batch Slice of change items to apply.
	 * @return array<string, mixed>
	 */
	public static function apply_batch( $batch ) {
		$updated = 0;
		$errors  = array();

		foreach ( $batch as $item ) {
			$product_id = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
			$sku        = isset( $item['sku'] ) ? (string) $item['sku'] : '';

			if ( ! $product_id ) {
				$errors[] = sprintf(
					/* translators: %s: SKU */
					__( 'Skipped SKU %s: invalid product ID.', 'entropyanti-supplier-feed-sync' ),
					$sku
				);
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				$errors[] = sprintf(
					/* translators: %s: SKU */
					__( 'Skipped SKU %s: product no longer exists.', 'entropyanti-supplier-feed-sync' ),
					$sku
				);
				continue;
			}

			try {
				if ( array_key_exists( 'new_stock_qty', $item ) && null !== $item['new_stock_qty'] ) {
					$product->set_manage_stock( true );
					$product->set_stock_quantity( (int) $item['new_stock_qty'] );
				}

				if ( array_key_exists( 'new_stock_status', $item ) && null !== $item['new_stock_status'] ) {
					$product->set_stock_status( (string) $item['new_stock_status'] );
				}

				if ( array_key_exists( 'new_regular_price', $item ) && null !== $item['new_regular_price'] ) {
					$product->set_regular_price( (string) $item['new_regular_price'] );
				}

				if ( array_key_exists( 'new_sale_price', $item ) && null !== $item['new_sale_price'] ) {
					$product->set_sale_price( (string) $item['new_sale_price'] );
				}

				$product->save();
				$updated++;
			} catch ( \Exception $e ) {
				$errors[] = sprintf(
					/* translators: 1: SKU, 2: error message */
					__( 'Failed to save SKU %1$s: %2$s', 'entropyanti-supplier-feed-sync' ),
					$sku,
					$e->getMessage()
				);
			}
		}

		return array(
			'updated' => $updated,
			'errors'  => $errors,
		);
	}
}
