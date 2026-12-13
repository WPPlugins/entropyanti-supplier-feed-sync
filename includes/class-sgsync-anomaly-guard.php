<?php
/**
 * Anomaly Guard: blocks corrupted supplier feeds from zeroing stock or breaking prices.
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_Anomaly_Guard
 */
class SGSYNC_Anomaly_Guard {

	/**
	 * Evaluate a computed dry-run diff against configured safety guardrails.
	 *
	 * @param array<int, array<string, mixed>> $changes  Planned product changes.
	 * @param array<string, mixed>             $metrics  Aggregate counts from the dry-run scan.
	 * @param array<string, mixed>             $settings Plugin safety settings.
	 * @return array<string, mixed>
	 */
	public static function evaluate( $changes, $metrics, $settings ) {
		$max_zero_stock_pct = isset( $settings['max_zero_stock_pct'] ) ? (float) $settings['max_zero_stock_pct'] : 30.0;
		$block_zero_price   = ! isset( $settings['block_zero_price'] ) || (bool) $settings['block_zero_price'];
		$max_price_drop_pct = isset( $settings['max_price_drop_pct'] ) ? (float) $settings['max_price_drop_pct'] : 50.0;

		$alerts             = array();
		$flagged_skus       = array();
		$zero_price_skus    = array();
		$steep_drop_skus    = array();
		$dropped_to_zero    = 0;
		$in_stock_baseline  = isset( $metrics['in_stock_baseline'] ) ? (int) $metrics['in_stock_baseline'] : 0;

		foreach ( $changes as $item ) {
			$sku = isset( $item['sku'] ) ? (string) $item['sku'] : '';

			// 1. Check mass-zero stock drop (was in stock -> now 0 or outofstock).
			$was_in_stock = ! empty( $item['was_in_stock'] );
			$becomes_zero = false;

			if ( array_key_exists( 'new_stock_qty', $item ) && null !== $item['new_stock_qty'] && (int) $item['new_stock_qty'] <= 0 ) {
				$becomes_zero = true;
			}
			if ( array_key_exists( 'new_stock_status', $item ) && 'outofstock' === $item['new_stock_status'] ) {
				$becomes_zero = true;
			}

			if ( $was_in_stock && $becomes_zero ) {
				$dropped_to_zero++;
			}

			// 2. Check zero or negative regular/sale prices.
			if ( $block_zero_price ) {
				if ( array_key_exists( 'new_regular_price', $item ) && null !== $item['new_regular_price'] && (float) $item['new_regular_price'] <= 0.0 ) {
					$zero_price_skus[] = $sku;
					$flagged_skus[]    = $sku;
				}
				if ( array_key_exists( 'new_sale_price', $item ) && null !== $item['new_sale_price'] && '' !== $item['new_sale_price'] && (float) $item['new_sale_price'] <= 0.0 ) {
					$zero_price_skus[] = $sku;
					$flagged_skus[]    = $sku;
				}
			}

			// 3. Check extreme single-SKU price drops.
			if ( $max_price_drop_pct > 0 && array_key_exists( 'new_regular_price', $item ) && null !== $item['new_regular_price'] ) {
				$old_price = isset( $item['old_regular_price'] ) && '' !== $item['old_regular_price'] ? (float) $item['old_regular_price'] : 0.0;
				$new_price = (float) $item['new_regular_price'];

				if ( $old_price > 0.0 && $new_price > 0.0 && $new_price < $old_price ) {
					$drop_pct = ( ( $old_price - $new_price ) / $old_price ) * 100.0;
					if ( $drop_pct >= $max_price_drop_pct ) {
						$steep_drop_skus[] = sprintf(
							'%s (-%d%%)',
							$sku,
							(int) round( $drop_pct )
						);
						$flagged_skus[]    = $sku;
					}
				}
			}
		}

		// Rule 1 evaluation: mass zero-stock drop.
		$zero_stock_pct = 0.0;
		if ( $in_stock_baseline > 0 && $dropped_to_zero > 0 ) {
			$zero_stock_pct = round( ( $dropped_to_zero / $in_stock_baseline ) * 100.0, 1 );
			if ( $max_zero_stock_pct > 0 && $zero_stock_pct >= $max_zero_stock_pct ) {
				$alerts[] = array(
					'code'    => 'mass_zero_stock',
					'message' => sprintf(
						/* translators: 1: dropped count, 2: baseline count, 3: percent, 4: threshold percent */
						__( 'Mass zero-stock detected: %1$d of %2$d in-stock SKUs (%3$s%%) would drop to 0/out-of-stock (limit: %4$s%%).', 'entropyanti-supplier-feed-sync' ),
						$dropped_to_zero,
						$in_stock_baseline,
						$zero_stock_pct,
						$max_zero_stock_pct
					),
				);
			}
		}

		// Rule 2 evaluation: zero or negative price.
		$zero_price_skus = array_values( array_unique( $zero_price_skus ) );
		if ( ! empty( $zero_price_skus ) ) {
			$sample   = implode( ', ', array_slice( $zero_price_skus, 0, 5 ) );
			$more     = count( $zero_price_skus ) > 5 ? ' +' . ( count( $zero_price_skus ) - 5 ) . ' more' : '';
			$alerts[] = array(
				'code'    => 'zero_price',
				'message' => sprintf(
					/* translators: 1: count of SKUs, 2: sample SKU list */
					__( 'Zero or negative price detected on %1$d SKU(s): %2$s.', 'entropyanti-supplier-feed-sync' ),
					count( $zero_price_skus ),
					$sample . $more
				),
			);
		}

		// Rule 3 evaluation: steep price drop.
		if ( ! empty( $steep_drop_skus ) ) {
			$sample   = implode( ', ', array_slice( $steep_drop_skus, 0, 5 ) );
			$more     = count( $steep_drop_skus ) > 5 ? ' +' . ( count( $steep_drop_skus ) - 5 ) . ' more' : '';
			$alerts[] = array(
				'code'    => 'steep_price_drop',
				'message' => sprintf(
					/* translators: 1: count of SKUs, 2: threshold percent, 3: sample SKU list */
					__( 'Price drop of %2$s%% or more detected on %1$d SKU(s): %3$s.', 'entropyanti-supplier-feed-sync' ),
					count( $steep_drop_skus ),
					$max_price_drop_pct,
					$sample . $more
				),
			);
		}

		return array(
			'blocked'            => ! empty( $alerts ),
			'alerts'             => $alerts,
			'dropped_to_zero'    => $dropped_to_zero,
			'in_stock_baseline'  => $in_stock_baseline,
			'zero_stock_pct'     => $zero_stock_pct,
			'zero_price_count'   => count( $zero_price_skus ),
			'steep_drop_count'   => count( $steep_drop_skus ),
			'flagged_skus'       => array_values( array_unique( $flagged_skus ) ),
		);
	}
}
