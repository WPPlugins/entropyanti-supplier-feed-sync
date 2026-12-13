<?php
/**
 * Safe deterministic price formula parser and evaluator (no dynamic code execution).
 *
 * Supports expressions referencing `price` with +, -, *, /, parentheses, and numeric literals.
 * Examples:
 *   - "price * 1.4"
 *   - "price * 1.25 + 2.50"
 *   - "(price + 3) * 1.2"
 *
 * @package EntropyAntiSupplierFeedSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SGSYNC_Price_Formula
 */
class SGSYNC_Price_Formula {

	/**
	 * Parse a supplier numeric price string (handles currency symbols and commas).
	 *
	 * @param string $raw Raw price cell value.
	 * @return float|null Parsed float or null if blank/invalid.
	 */
	public static function parse_number( $raw ) {
		$str = trim( (string) $raw );
		if ( '' === $str ) {
			return null;
		}

		// Strip currency symbols and whitespace.
		$str = preg_replace( '/[^0-9,.\-]/', '', $str );
		if ( '' === $str || '-' === $str ) {
			return null;
		}

		// Handle European format like "1.299,50" vs US "1,299.50".
		if ( false !== strpos( $str, ',' ) && false !== strpos( $str, '.' ) ) {
			if ( strrpos( $str, ',' ) > strrpos( $str, '.' ) ) {
				$str = str_replace( '.', '', $str );
				$str = str_replace( ',', '.', $str );
			} else {
				$str = str_replace( ',', '', $str );
			}
		} elseif ( false !== strpos( $str, ',' ) ) {
			// Single comma with 1-2 digits after it -> decimal separator; otherwise thousands.
			if ( preg_match( '/,\d{1,2}$/', $str ) ) {
				$str = str_replace( ',', '.', $str );
			} else {
				$str = str_replace( ',', '', $str );
			}
		}

		if ( ! is_numeric( $str ) ) {
			return null;
		}

		return (float) $str;
	}

	/**
	 * Validate a formula string safely.
	 *
	 * @param string $formula Formula expression.
	 * @return true|WP_Error
	 */
	public static function validate( $formula ) {
		$formula = trim( (string) $formula );
		if ( '' === $formula ) {
			return true;
		}

		$result = self::evaluate( 10.0, $formula, 'none' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Evaluate a price formula safely using a shunting-yard RPN evaluator.
	 *
	 * @param float  $base_price Base supplier price.
	 * @param string $formula    Optional formula (e.g. "price * 1.4 + 2").
	 * @param string $rounding   Rounding mode: none, nearest_cent, end_99, end_95, whole.
	 * @return float|WP_Error
	 */
	public static function evaluate( $base_price, $formula = '', $rounding = 'none' ) {
		$formula = trim( (string) $formula );
		$value   = (float) $base_price;

		if ( '' !== $formula ) {
			$tokens = self::tokenize( $formula, $value );
			if ( is_wp_error( $tokens ) ) {
				return $tokens;
			}

			$rpn = self::to_rpn( $tokens );
			if ( is_wp_error( $rpn ) ) {
				return $rpn;
			}

			$computed = self::eval_rpn( $rpn );
			if ( is_wp_error( $computed ) ) {
				return $computed;
			}

			$value = $computed;
		}

		return self::apply_rounding( $value, $rounding );
	}

	/**
	 * Apply optional psychological or standard rounding.
	 *
	 * @param float  $value    Calculated price.
	 * @param string $rounding Rounding mode.
	 * @return float
	 */
	public static function apply_rounding( $value, $rounding ) {
		switch ( $rounding ) {
			case 'end_99':
				return $value > 0 ? floor( $value ) + 0.99 : round( $value, 2 );
			case 'end_95':
				return $value > 0 ? floor( $value ) + 0.95 : round( $value, 2 );
			case 'whole':
				return round( $value, 0 );
			case 'nearest_cent':
			case 'none':
			default:
				return round( $value, 2 );
		}
	}

	/**
	 * Tokenize a formula string into numbers, operators, and parentheses.
	 *
	 * @param string $formula    Raw formula.
	 * @param float  $base_price Value substituted for `price`.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function tokenize( $formula, $base_price ) {
		$expr   = strtolower( preg_replace( '/\s+/', '', $formula ) );
		$length = strlen( $expr );
		$pos    = 0;
		$tokens = array();

		while ( $pos < $length ) {
			$char = $expr[ $pos ];

			if ( 'price' === substr( $expr, $pos, 5 ) ) {
				$tokens[] = array(
					'type'  => 'num',
					'value' => $base_price,
				);
				$pos += 5;
				continue;
			}

			if ( ctype_digit( $char ) || '.' === $char ) {
				if ( preg_match( '/^\d+(?:\.\d+)?|^\.\d+/', substr( $expr, $pos ), $match ) ) {
					$tokens[] = array(
						'type'  => 'num',
						'value' => (float) $match[0],
					);
					$pos += strlen( $match[0] );
					continue;
				}
				return new WP_Error(
					'sgsync_bad_formula',
					__( 'Invalid number in price formula.', 'entropyanti-supplier-feed-sync' )
				);
			}

			if ( in_array( $char, array( '+', '-', '*', '/' ), true ) ) {
				// Support unary minus at start or after another operator / open paren.
				$prev = empty( $tokens ) ? null : $tokens[ count( $tokens ) - 1 ];
				if ( '-' === $char && ( null === $prev || 'op' === $prev['type'] || 'lparen' === $prev['type'] ) ) {
					$tokens[] = array(
						'type'  => 'num',
						'value' => 0.0,
					);
				}
				$tokens[] = array(
					'type'  => 'op',
					'value' => $char,
				);
				$pos++;
				continue;
			}

			if ( '(' === $char ) {
				$tokens[] = array(
					'type'  => 'lparen',
					'value' => '(',
				);
				$pos++;
				continue;
			}

			if ( ')' === $char ) {
				$tokens[] = array(
					'type'  => 'rparen',
					'value' => ')',
				);
				$pos++;
				continue;
			}

			return new WP_Error(
				'sgsync_bad_formula',
				sprintf(
					/* translators: %s: unsupported character */
					__( 'Unsupported character "%s" in price formula. Use only "price", numbers, +, -, *, /, and parentheses.', 'entropyanti-supplier-feed-sync' ),
					$char
				)
			);
		}

		return $tokens;
	}

	/**
	 * Convert token stream to Reverse Polish Notation (Shunting-Yard).
	 *
	 * @param array<int, array<string, mixed>> $tokens Token list.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function to_rpn( $tokens ) {
		$output     = array();
		$ops        = array();
		$precedence = array(
			'+' => 1,
			'-' => 1,
			'*' => 2,
			'/' => 2,
		);

		foreach ( $tokens as $token ) {
			if ( 'num' === $token['type'] ) {
				$output[] = $token;
			} elseif ( 'op' === $token['type'] ) {
				while ( ! empty( $ops ) ) {
					$top = $ops[ count( $ops ) - 1 ];
					if ( 'op' === $top['type'] && $precedence[ $top['value'] ] >= $precedence[ $token['value'] ] ) {
						$output[] = array_pop( $ops );
					} else {
						break;
					}
				}
				$ops[] = $token;
			} elseif ( 'lparen' === $token['type'] ) {
				$ops[] = $token;
			} elseif ( 'rparen' === $token['type'] ) {
				$found = false;
				while ( ! empty( $ops ) ) {
					$top = array_pop( $ops );
					if ( 'lparen' === $top['type'] ) {
						$found = true;
						break;
					}
					$output[] = $top;
				}
				if ( ! $found ) {
					return new WP_Error(
						'sgsync_bad_formula',
						__( 'Mismatched parentheses in price formula.', 'entropyanti-supplier-feed-sync' )
					);
				}
			}
		}

		while ( ! empty( $ops ) ) {
			$top = array_pop( $ops );
			if ( 'lparen' === $top['type'] ) {
				return new WP_Error(
					'sgsync_bad_formula',
					__( 'Mismatched parentheses in price formula.', 'entropyanti-supplier-feed-sync' )
				);
			}
			$output[] = $top;
		}

		return $output;
	}

	/**
	 * Evaluate RPN token list.
	 *
	 * @param array<int, array<string, mixed>> $rpn RPN tokens.
	 * @return float|WP_Error
	 */
	private static function eval_rpn( $rpn ) {
		$stack = array();

		foreach ( $rpn as $token ) {
			if ( 'num' === $token['type'] ) {
				$stack[] = (float) $token['value'];
			} elseif ( 'op' === $token['type'] ) {
				if ( count( $stack ) < 2 ) {
					return new WP_Error(
						'sgsync_bad_formula',
						__( 'Incomplete expression in price formula.', 'entropyanti-supplier-feed-sync' )
					);
				}
				$b = array_pop( $stack );
				$a = array_pop( $stack );

				switch ( $token['value'] ) {
					case '+':
						$stack[] = $a + $b;
						break;
					case '-':
						$stack[] = $a - $b;
						break;
					case '*':
						$stack[] = $a * $b;
						break;
					case '/':
						if ( 0.0 === $b ) {
							return new WP_Error(
								'sgsync_div_zero',
								__( 'Division by zero in price formula.', 'entropyanti-supplier-feed-sync' )
							);
						}
						$stack[] = $a / $b;
						break;
				}
			}
		}

		if ( 1 !== count( $stack ) ) {
			return new WP_Error(
				'sgsync_bad_formula',
				__( 'Invalid price formula syntax.', 'entropyanti-supplier-feed-sync' )
			);
		}

		return (float) $stack[0];
	}
}
