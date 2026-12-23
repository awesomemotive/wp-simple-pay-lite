<?php
/**
 * Utils: Payment request
 *
 * Utility methods for retrieving request data.
 *
 * Warning: These methods should only be called within a validated REST API
 * request. Do use these methods when validating the request, as not all parameters
 * can be guaranteed to be validated.
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2023, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.7.0
 */

namespace SimplePay\Core\RestApi\Internal\Payment\Utils;

use SimplePay\Core\Abstracts\Form;
use SimplePay\Core\PaymentMethods;

/**
 * PaymentRequestUtils class.
 *
 * @since 4.7.0
 */
class PaymentRequestUtils {

	/**
	 * Returns the payment form for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return \SimplePay\Core\Abstracts\Form
	 */
	public static function get_form( $request ) {
		static $payment_form = null;

		if ( $payment_form instanceof Form ) {
			return $payment_form;
		}

		/** @var int $form_id This has already been validated by the schema. IDE helper. */
		$form_id = $request->get_param( 'form_id' );

		/** @var \SimplePay\Core\Abstracts\Form $form This has already been validated by the schema. IDE helper. */
		$form = simpay_get_form( $form_id );

		return $form;
	}

	/**
	 * Returns the form values for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return array<string, string|array<string, string>>
	 */
	public static function get_form_values( $request ) {
		/** @var array<string, string|array<string, string>> $form_values */
		$form_values = $request->get_param( 'form_values' );

		return $form_values;
	}

	/**
	 * Returns the `PriceOption` for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return \SimplePay\Core\PaymentForm\PriceOption
	 */
	public static function get_price( $request ) {
		/** @var string $price_id This has already been validated by the schema. IDE helper. */
		$price_id = $request->get_param( 'price_id' );

		/** @var \SimplePay\Core\PaymentForm\PriceOption $price This has already been validated by the schema. IDE helper. */
		$price = simpay_payment_form_prices_get_price_by_id(
			self::get_form( $request ),
			$price_id
		);

		return $price;
	}

	/**
	 * Returns a list of selected price IDs for the given request.
	 *
	 * @since 4.11.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return array{
	 *     array{
	 *         custom_amount: int,
	 *         is_optionally_recurring: bool,
	 *         price_data: array{
	 *             can_recur: bool,
	 *             currency: string,
	 *             recurring: null|array{
	 *                 id: null|string,
	 *                 interval: string,
	 *                 interval_count: int,
	 *             },
	 *             label: string,
	 *             instance_id: string,
	 *             unit_amount: int,
	 *             product_id: string,
	 *         },
	 *         price_id: string,
	 *         quantity: int,
	 *     }
	 * }
	 */
	public static function get_price_ids( $request ) {
		/**
		 * @var array{
		 *     array{
		 *         custom_amount: int,
		 *         is_optionally_recurring: bool,
		 *         price_data: array{
		 *             can_recur: bool,
		 *             currency: string,
		 *             recurring: null|array{
		 *                 id: null|string,
		 *                 interval: string,
		 *                 interval_count: int,
		 *             },
		 *             label: string,
		 *             instance_id: string,
		 *             unit_amount: int,
		 *             product_id: string,
		 *         },
		 *         price_id: string,
		 *         quantity: int,
		 *     }
		 * }
		 */
		return $request->get_param( 'price_ids' );
	}

	/**
	 * Returns the currency for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_currency( $request ) {
		$price = self::get_price( $request );

		if ( ! $price ) {
			return '';
		}

		return $price->currency;
	}

	/**
	 * Returns the purchase quantity for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_quantity( $request ) {
		/** @var int $quantity This has already been validated by the schema. IDE helper. */
		$quantity = $request->get_param( 'quantity' );

		return $quantity;
	}

	/**
	 * Returns the custom amount for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_custom_unit_amount( $request ) {
		/** @var int $custom_amount This has already been validated by the schema. IDE helper. */
		$custom_amount = $request->get_param( 'custom_amount' );

		return $custom_amount;
	}

	/**
	 * Returns the coupon code for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_coupon_code( $request ) {
		/** @var string $coupon_code This has already been validated by the schema. IDE helper. */
		$coupon_code = $request->get_param( 'coupon_code' );

		return $coupon_code;
	}

	/**
	 * Returns the tax calculation ID for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_tax_calc_id( $request ) {
		/** @var string $tax_calc_id This has already been validated by the schema. IDE helper. */
		$tax_calc_id = $request->get_param( 'tax_calc_id' );

		return $tax_calc_id;
	}

	/**
	 * Determines if the payment is opted-in to optionally recurring.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return bool
	 */
	public static function is_optionally_recurring( $request ) {
		/** @var bool $is_optionally_recurring This has already been validated by the schema. IDE helper. */
		$is_optionally_recurring = $request->get_param(
			'is_optionally_recurring'
		);

		return $is_optionally_recurring;
	}

	/**
	 * Determines if the payment is opted-in to covering processing fees.
	 *
	 * Uses the customer's choice when the request sends one. If it does not, the
	 * payment form's default is used, so a request without the parameter is
	 * charged what the form shows before the customer changes anything.
	 *
	 * @since 4.7.0
	 * @since 4.17.6 Falls back to the payment form's default when the request does not send a choice.
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return bool
	 */
	public static function is_covering_fees( $request ) {
		/** @var bool|null $is_covering_fees This has already been validated by the schema. IDE helper. */
		$is_covering_fees = $request->get_param( 'is_covering_fees' );

		if ( null === $is_covering_fees ) {
			return self::get_form( $request )->is_covering_fees_by_default();
		}

		return (bool) $is_covering_fees;
	}

	/**
	 * Determines if the given request has a recurring price.
	 *
	 * @since 4.11.0
	 * @param \WP_REST_Request $request The payment request.
	 * @return bool
	 */
	public static function has_recurring_price( $request ) {
		$price_ids = self::get_price_ids( $request );
		if ( empty( $price_ids ) ) {
			return self::is_recurring( $request );
		}
		foreach ( $price_ids as $price_id ) {
			$price                   = (object) $price_id['price_data'];
			$is_optionally_recurring = $price_id['is_optionally_recurring'];

			// Price option can recur, and is, so it is recurring.
			if ( $price->can_recur && $is_optionally_recurring ) {
				return true;

				// Price can recur, but it is not opted in, so it's not.
			} elseif ( $price->can_recur && ! $is_optionally_recurring ) {
				return false;
			}

			// Price option is recurring, so it is recurring.
			if ( is_array( $price->recurring ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Determines if the payment is recurring.
	 *
	 * @phpcs:disable Squiz.Commenting.FunctionComment.MissingParamName
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @param null|array{
	 *     custom_amount: int,
	 *     is_optionally_recurring: bool,
	 *     price_data: array{
	 *         can_recur: bool,
	 *         currency: string,
	 *         recurring: null|array{
	 *             id: null|string,
	 *             interval: string,
	 *             interval_count: int,
	 *         },
	 *         label: string,
	 *         instance_id: string,
	 *         unit_amount: int,
	 *         product_id: string,
	 *     },
	 *     price_id: string,
	 *     quantity: int,
	 * } $price_data Optional price data to use instead of the request.
	 * @return bool
	 *
	 * @phpcs:enable Squiz.Commenting.FunctionComment.MissingParamName
	 */
	public static function is_recurring( $request, $price_data = null ) {
		if ( null !== $price_data ) {
			$form                    = self::get_form( $request );
			$price                   = simpay_payment_form_prices_get_price_by_id(
				$form,
				$price_data['price_id']
			);
			$is_optionally_recurring = isset( $price_data['is_optionally_recurring'] )
				? $price_data['is_optionally_recurring']
				: false;
		} else {
			$price                   = self::get_price( $request );
			$is_optionally_recurring = self::is_optionally_recurring( $request );
		}

		if ( ! $price ) {
			return false;
		}

		// Price option can recur.
		if ( $price->can_recur ) {
			return $is_optionally_recurring;
		}

		// Price option is recurring, so it is recurring.
		return is_array( $price->recurring );
	}

	/**
	 * Returns the unit amount for the given request.
	 *
	 * If a custom amount is being used, return that.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_unit_amount( $request ) {
		$price              = self::get_price( $request );
		$custom_unit_amount = self::get_custom_unit_amount( $request );

		if ( false === simpay_payment_form_prices_is_defined_price( $price->id ) ) {
			return $custom_unit_amount;
		}

		return $price->unit_amount;
	}

	/**
	 * Returns the unit amount for the given request.
	 *
	 * If a custom amount is being used, return that.
	 *
	 * @since 4.11.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_multiple_line_items_unit_amount( $request ) {
		$prices            = self::get_price_ids( $request );
		$final_unit_amount = 0;

		foreach ( $prices as $price ) {
			$unit_amount = $price['custom_amount'];
			$quantity    = $price['quantity'];
			$unit_amount = $unit_amount * $quantity;

			// Add setup fee(s).
			if ( isset( $price['price_data']['line_items'] ) ) {
				$unit_amount += array_reduce(
					$price['price_data']['line_items'],
					function ( $total, $line_item ) {
						return $total + (int) $line_item['unit_amount'];
					},
					0
				);
			}

			$final_unit_amount += $unit_amount;
		}

		return $final_unit_amount;
	}

	/**
	 * Returns the total amount for a given request. This accounts for quantity,
	 * discounts, fee recovery, and taxes.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_amount( $request ) {
		$form         = self::get_form( $request );
		$unit_amount  = self::get_unit_amount( $request );
		$quantity     = self::get_quantity( $request );
		$tax_status   = get_post_meta( $form->id, '_tax_status', true );
		$tax_behavior = get_post_meta( $form->id, '_tax_behavior', true );

		$unit_amount = $unit_amount * $quantity;

		if ( $form->allows_multiple_line_items() ) {
			$unit_amount = self::get_multiple_line_items_unit_amount( $request );
		}

		// Add the fee recovery amount, if needed.
		if ( $form->has_fee_recovery() ) {
			$fee_recovery = FeeRecoveryUtils::get_fee_recovery_unit_amount(
				$request,
				$unit_amount
			);
			$unit_amount  = $unit_amount + $fee_recovery;
		}

		// Remove the coupon amount, if needed.
		$discount = CouponUtils::get_discount_unit_amount(
			$request,
			$unit_amount,
			null
		);

		if ( 0 !== $discount ) {
			$unit_amount = $unit_amount - $discount;
		}

		// Add the tax amount, if needed.
		$tax = TaxUtils::get_tax_unit_amount( $request, $unit_amount );

		if ( 0 !== $tax ) {
			// Automatic tax, and exclusive, so add the amount.
			if ( 'automatic' === $tax_status && 'exclusive' === $tax_behavior ) {
				$unit_amount = $unit_amount + $tax;

				// Fixed global, add the amount (accounts for inclusive) in calculatinos.
			} elseif ( empty( $tax_behavior ) || 'fixed-global' === $tax_behavior ) {
				$unit_amount = $unit_amount + $tax;
			}
		}

		return $unit_amount;
	}

	/**
	 * Returns data for a PaymentIntent for the given request.
	 *
	 * This is generic data that applies to a base PaymentIntent, regardless
	 * of what creates it (Checkout Session, Subscription, etc).
	 * Additional arguments used just for the PaymentIntent API are added
	 * in `PaymentIntentTrait::create_payment_intent()`.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return array<string, array<string, string>|string>
	 */
	public static function get_payment_intent_data( $request ) {
		$payment_intent_data = array(
			'metadata' => self::get_payment_intent_metadata( $request ),
		);

		$description = self::get_transaction_description( $request );

		if ( ! empty( $description ) ) {
			$payment_intent_data['description'] = $description;
		}

		return $payment_intent_data;
	}

	/**
	 * Returns the transaction description for the given request based on
	 * the form's transaction description source setting.
	 *
	 * @since 4.17.1
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_transaction_description( $request ) {
		$form  = self::get_form( $request );
		$price = self::get_price( $request );

		switch ( $form->transaction_description_source ) {
			case 'form_title':
				return ! empty( $form->company_name )
					? $form->company_name
					: '';

			case 'form_description':
				return ! empty( $form->item_description )
					? $form->item_description
					: '';

			case 'price_label':
				return false !== $price && null !== $price->label
					? $price->get_display_label()
					: '';

			case 'custom':
				return ! empty( $form->transaction_description_custom )
					? $form->transaction_description_custom
					: '';

			default:
				// Auto: preserve existing behavior.
				if ( $form->allows_multiple_line_items() && ! empty( $form->company_name ) ) {
					return $form->company_name;
				} elseif ( false !== $price && null !== $price->label ) {
					return $price->get_display_label();
				} elseif ( ! empty( $form->company_name ) ) {
					return $form->company_name;
				}

				return '';
		}
	}

	/**
	 * Returns metadata for the primary payment object for the given request.
	 *
	 * This is generic data that applies can be applied to the primary payment
	 * object, i.e Checkout Session, Subscription, or PaymentIntent.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return array<string, string>
	 */
	public static function get_payment_metadata( $request ) {
		$form        = self::get_form( $request );
		$form_values = self::get_form_values( $request );
		$metadata    = array(
			'simpay_form_id' => $form->id,
		);

		if ( $form->allows_multiple_line_items() ) {
			$price_instances = array();
			$items           = self::get_price_ids( $request );

			foreach ( $items as $item ) {
				$price_instances[] = sprintf(
					'%s:%d:%d',
					$item['price_data']['instance_id'],
					$item['quantity'],
					simpay_payment_form_prices_is_defined_price( $item['price_id'] )
						? $item['price_data']['unit_amount']
						: $item['custom_amount']
				);
			}

			$price_instances = implode( '|', $price_instances );

			$subtotal = self::get_multiple_line_items_unit_amount( $request );

			$metadata['simpay_price_instances'] = $price_instances;

			// Retrieve a single price option.
		} else {
			$price = self::get_price( $request );

			$unit_amount = self::get_unit_amount( $request );
			$quantity    = self::get_quantity( $request );
			$subtotal    = $unit_amount * $quantity;

			$price_instances = sprintf(
				'%s:%d:%d',
				$price->instance_id,
				$quantity,
				$unit_amount
			);

			$metadata['simpay_unit_amount']     = $unit_amount;
			$metadata['simpay_quantity']        = $quantity;
			$metadata['simpay_price_instances'] = $price_instances;
		}

		$license = simpay_get_license();

		// Add additional metadata for non-lite licenses.
		if ( false === $license->is_lite() ) {
			// Custom fields.
			/** @var array<string, string> $custom_fields Custom fields. */
			$custom_fields = isset( $form_values['simpay_field'] )
			? $form_values['simpay_field']
			: array();

			foreach ( $custom_fields as $key => $value ) {
				// Skip empty.
				if ( '' === trim( $value ) ) {
					continue;
				}

				$metadata[ $key ] = $value;
			}

			// Fee recovery.
			$fee_recovery = FeeRecoveryUtils::get_fee_recovery_unit_amount(
				$request,
				$subtotal // Safe to use subtotal here because fee recovery does not support taxes or coupons.
			);

			if ( 0 !== $fee_recovery ) {
				$metadata['simpay_fee_recovery_unit_amount'] = $fee_recovery;
			}

			// Tax.
			$total = self::get_amount( $request );

			$tax_status      = get_post_meta( $form->id, '_tax_status', true );
			$tax_behavior    = get_post_meta( $form->id, '_tax_behavior', true );
			$tax_unit_amount = TaxUtils::get_tax_unit_amount(
				$request,
				$subtotal
			);

			switch ( $tax_status ) {
				case 'automatic':
					// Find the tax percent based on the total amount, and tax amount.
					$tax_percent = ( $tax_unit_amount / ( $total - $tax_unit_amount ) ) * 100;
					$tax_percent = round( $tax_percent );

					if ( 'exclusive' === $tax_behavior ) {
						$metadata['simpay_tax_percent_exclusive']     = $tax_percent;
						$metadata['simpay_tax_unit_amount_exclusive'] = $tax_unit_amount;
					} else {
						$metadata['simpay_tax_percent_inclusive']     = $tax_percent;
						$metadata['simpay_tax_unit_amount_inclusive'] = $tax_unit_amount;
					}

					break;
				case 'fixed-global':
					$metadata['simpay_tax_percent_exclusive'] = simpay_get_payment_form_tax_percentage(
						$form,
						'exclusive'
					);

					$discount_amount = CouponUtils::get_discount_unit_amount(
						$request,
						$subtotal,
						null
					);

					$metadata['simpay_tax_unit_amount_exclusive'] = (
						round( $subtotal - $discount_amount ) *
						( $metadata['simpay_tax_percent_exclusive'] / 100 )
					);

					$metadata['simpay_tax_percent_inclusive'] = simpay_get_payment_form_tax_percentage(
						$form,
						'inclusive'
					);

					$metadata['simpay_tax_unit_amount_inclusive'] = 0;

					if ( 0 !== $metadata['simpay_tax_percent_inclusive'] ) {
						$metadata['simpay_tax_unit_amount_inclusive'] = round(
							( $total - $subtotal ) - ( $metadata['simpay_tax_percent_inclusive'] / 100 )
						);
					}

					break;
			}

			// Coupon.
			$coupon_data = CouponUtils::get_coupon_data(
				$request,
				self::get_coupon_code( $request ),
				$subtotal,
				self::get_currency( $request )
			);

			if ( ! isset( $coupon_data['error'] ) ) {
				/** @var array<string, \SimplePay\Vendor\Stripe\Coupon> $coupon_data  */
				$metadata['simpay_coupon_code']          = $coupon_data['coupon']->id;
				$metadata['simpay_discount_unit_amount'] = $coupon_data['discount'];
			}
		}

		// Fill in unchecked checkboxes with "off" value.
		/** @var array<string, array<array<int, string>>> $custom_fields */
		$custom_fields = simpay_get_saved_meta(
			$form->id,
			'_custom_fields',
			array()
		);

		// Checkboxes that aren't checked aren't included in the request.
		// We need to add them in manually with a value of "off".
		$checkboxes = isset( $custom_fields['checkbox'] )
		? $custom_fields['checkbox']
		: array();

		foreach ( $checkboxes as $checkbox ) {
			$id = isset( $checkbox['uid'] )
			? $checkbox['uid']
			: '';

			$key = isset( $checkbox['metadata'] ) && ! empty( $checkbox['metadata'] )
			? $checkbox['metadata']
			: sprintf(
				'simpay-form-%s-field-%s',
				$form->id,
				$id
			);

			if ( ! isset( $metadata[ $key ] ) ) {
				$metadata[ $key ] = 'off';
			}
		}

		// Sanitize all keys and values.
		$_metadata = array();

		foreach ( $metadata as $key => $value ) {
			/** @var string $key */
			/** @var string $value */

			$key   = sanitize_text_field( stripslashes( $key ) );
			$value = sanitize_text_field( stripslashes( $value ) );

			$key   = simpay_truncate_metadata( 'title', $key );
			$value = simpay_truncate_metadata( 'description', $value );

			$_metadata[ $key ] = $value;
		}

		/** @var array<string, string> $_metadata */
		return $_metadata;
	}

	/**
	 * Returns payment intent metadata with additional required fields.
	 *
	 * @since 4.16.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return array<string, string>
	 */
	public static function get_payment_intent_metadata( $request ) {
		$metadata = self::get_payment_metadata( $request );

		// Add simpay_payment_receipt_viewed for payment intents.
		$metadata['simpay_payment_receipt_viewed'] = empty( $metadata['simpay_payment_receipt_viewed'] ) ? '' : $metadata['simpay_payment_receipt_viewed'];

		return $metadata;
	}

	/**
	 * Returns the payment method types available for the given request.
	 *
	 * @since 4.7.0
	 * @since 4.17.5 Accepts the already calculated payment amount, to avoid
	 *               calculating it (which can require Stripe API requests for
	 *               coupons and taxes) again.
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @param int|null         $amount Optional. The total amount returned by `get_amount()`
	 *                                 for this request. Calculated if needed and not
	 *                                 numeric. Default null.
	 * @return array<string>
	 * @throws \Exception If no payment method type accepts the payment amount, or if
	 *                    the payment method type submitted with an on-site form does not.
	 */
	public static function get_payment_method_types( $request, $amount = null ) {
		$form     = self::get_form( $request );
		$currency = self::get_currency( $request );

		if ( ! $form->allows_multiple_line_items() ) {
			$price = self::get_price( $request );

			$is_recurring = (
				( null !== $price->recurring && false === $price->can_recur ) ||
				self::is_optionally_recurring( $request )
			);

			// Multiple line items should always be considered "recurring" when determining
			// which payment methods to display. This is because the Invoices API does not
			// support non-recurring payment methods.
		} else {
			$is_recurring = true;
		}

		/** @var array<\SimplePay\Core\PaymentMethods\PaymentMethod> */
		$payment_methods = PaymentMethods\get_form_payment_methods( $form );

		// Remove Payment Methods that do not support the current currency.
		$payment_methods = array_filter(
			$payment_methods,
			function ( $payment_method ) use ( $currency ) {
				return in_array( $currency, $payment_method->currencies, true );
			}
		);

		// Remove Payment Methods that do not support the current recurring options
		// if recurring is being used.
		if ( $is_recurring ) {
			$payment_methods = array_filter(
				$payment_methods,
				/**
				* Determines if the given Payment Method supports recurring payments.
				*
				* @since unknown
				*
				* @param \SimplePay\Core\PaymentMethods\PaymentMethod $payment_method The Payment Method.
				* @return bool
				*/
				function ( $payment_method ) {
					// Check for Stripe Checkout-specific overrides first.
					if (
						is_array( $payment_method->stripe_checkout ) &&
						isset( $payment_method->stripe_checkout['recurring'] )
					) {
						return true === $payment_method->stripe_checkout['recurring'];
					}

					// Check general recurring capabilities.
					return true === $payment_method->recurring;
				}
			);
		}

		$payment_methods = array_map(
			array( self::class, 'get_stripe_payment_method_type' ),
			array_keys( $payment_methods )
		);

		// Remove Alipay, Klarna, Afterpay, Affirm, Zip, and Alma if using
		// multiple line items. These are not supported by the Invoices API.
		if ( $form->allows_multiple_line_items() ) {
			$payment_methods = array_diff(
				$payment_methods,
				array( 'alipay', 'klarna', 'afterpay_clearpay', 'affirm', 'zip', 'alma' )
			);
		}

		// Remove bank transfers if the Stripe account can't accept one in the
		// payment currency. Stripe rejects the whole intent otherwise.
		if (
			in_array( PaymentMethods\AsyncPaymentMethods::BANK_TRANSFER_TYPE, $payment_methods, true ) &&
			null === self::get_bank_transfer_options( $currency )
		) {
			$payment_methods = array_diff(
				$payment_methods,
				array( PaymentMethods\AsyncPaymentMethods::BANK_TRANSFER_TYPE )
			);
		}

		// Remove Payment Methods whose amount limits (e.g. Affirm's minimum,
		// Afterpay/Clearpay's maximum) do not include the payment amount.
		// Stripe rejects the whole intent otherwise.
		$payment_methods = self::remove_payment_method_types_outside_amount_limits(
			$request,
			$payment_methods,
			$currency,
			$amount
		);

		// Add Link by Stripe when the form's Email field offers Link sign-up
		// and bank payments, and card is available. Link must be in
		// payment_method_types for the Payment Element to offer Link sign-up,
		// and for the PaymentIntent to accept a Link payment method. It also
		// makes Stripe offer Link's bank funding source (a "Bank" tab), and
		// Stripe has no setting that keeps one without the other, so the
		// Email field setting is off by default. With only "Offer Saved
		// Payment Methods", returning Link customers still pay with their
		// saved cards as `card`.
		// @see https://github.com/awesomemotive/wp-simple-pay-pro/issues/3656.
		// @see https://github.com/awesomemotive/wp-simple-pay-pro/issues/3402.
		// @see https://github.com/awesomemotive/wp-simple-pay-pro/issues/3319.
		if (
			in_array( 'card', $payment_methods, true ) &&
			! in_array( 'link', $payment_methods, true ) &&
			PaymentMethods\is_form_link_payment_method_enabled( $form )
		) {
			$payment_methods[] = 'link';
		}

		return array_values( $payment_methods );
	}

	/**
	 * Returns the Stripe payment method type for a WP Simple Pay payment
	 * method ID, e.g. `afterpay_clearpay` for `afterpay-clearpay`.
	 *
	 * @since 4.17.5
	 *
	 * @param string $payment_method_id WP Simple Pay payment method ID.
	 * @return string
	 */
	private static function get_stripe_payment_method_type( $payment_method_id ) {
		switch ( $payment_method_id ) {
			case 'ach-debit':
				return 'us_bank_account';
			default:
				return str_replace( '-', '_', $payment_method_id );
		}
	}

	/**
	 * Removes payment method types whose per-currency amount limits do not
	 * include the payment amount of the given request.
	 *
	 * Amounts are only calculated when a payment method type with limits is
	 * present, and at most once per amount basis.
	 *
	 * @since 4.17.5
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @param array<string>    $payment_method_types Stripe payment method types.
	 * @param string           $currency Currency code.
	 * @param int|null         $amount Optional. The already calculated total amount. Default null.
	 * @return array<string>
	 * @throws \Exception If the limits remove every payment method type, or the
	 *                    payment method type submitted with an on-site form.
	 */
	private static function remove_payment_method_types_outside_amount_limits(
		$request,
		$payment_method_types,
		$currency,
		$amount = null
	) {
		// Read (and filter) the limits once for the whole pass.
		$limits        = PaymentMethods\get_payment_method_amount_limits();
		$limited_types = array_intersect(
			$payment_method_types,
			array_keys( $limits )
		);

		if ( empty( $limited_types ) ) {
			return $payment_method_types;
		}

		/** @var array<string, int> $amounts */
		$amounts = array();

		if ( is_numeric( $amount ) ) {
			$amounts['amount'] = (int) $amount;
		}

		foreach ( $limited_types as $payment_method_type ) {
			$basis = PaymentMethods\get_payment_method_amount_limit_basis(
				$payment_method_type,
				$limits
			);

			if ( ! isset( $amounts[ $basis ] ) ) {
				$amounts[ $basis ] = 'unit_amount' === $basis
					? (int) self::get_unit_amount( $request )
					: (int) self::get_amount( $request );
			}

			$is_within_limits = PaymentMethods\is_amount_within_payment_method_limits(
				$payment_method_type,
				$currency,
				$amounts[ $basis ],
				$limits
			);

			if ( ! $is_within_limits ) {
				$payment_method_types = array_diff(
					$payment_method_types,
					array( $payment_method_type )
				);
			}
		}

		// Stripe rejects an empty list, so explain why the payment can't be
		// made instead of returning a generic Stripe error.
		if ( empty( $payment_method_types ) ) {
			throw new \Exception(
				esc_html__(
					'This payment amount is outside the range accepted by the available payment methods. Please change the amount and try again.',
					'stripe'
				)
			);
		}

		// On-site forms confirm the payment with the payment method type the
		// customer selected on the page. If the limits removed it (the page and
		// the server can calculate different totals, e.g. with fee recovery or
		// automatic tax), Stripe rejects the payment with a generic error, so
		// explain why instead. Off-site Checkout forms let the customer choose
		// from the remaining types on Stripe's page, so they are not affected.
		$submitted_type = $request->get_param( 'payment_method_type' );

		if (
			is_string( $submitted_type ) &&
			'' !== $submitted_type &&
			'stripe_checkout' !== self::get_form( $request )->get_display_type()
		) {
			// The type is validated against the form's Stripe payment method
			// types, but normalize a WP Simple Pay ID (e.g. `afterpay-clearpay`)
			// defensively.
			$submitted_type = self::get_stripe_payment_method_type( $submitted_type );

			if (
				in_array( $submitted_type, $limited_types, true ) &&
				! in_array( $submitted_type, $payment_method_types, true )
			) {
				throw new \Exception(
					esc_html__(
						'This payment amount is outside the range accepted by the selected payment method. Please choose a different payment method or change the amount and try again.',
						'stripe'
					)
				);
			}
		}

		return $payment_method_types;
	}

	/**
	 * Removes `link` from the given payment method types when the form has
	 * Stripe Link explicitly disabled via the `_disable_stripe_link` meta.
	 * Used for Stripe Checkout (off-site) forms whose Stripe Connect payment
	 * method configuration includes Link by default.
	 *
	 * The meta follows an override-only model: it is only set to `'yes'` when
	 * the seller has actively chosen to hide Link. Absence of meta (or `'no'`)
	 * means "no override" — Link stays enabled, matching Stripe's default.
	 *
	 * @since 4.17.3
	 *
	 * @param array<string>                  $payment_method_types Payment method type ids.
	 * @param \SimplePay\Core\Abstracts\Form $form Form instance.
	 * @return array<string>
	 */
	public static function maybe_remove_stripe_link( array $payment_method_types, $form ) {
		// Defensive guard: bail with the input list unchanged if the form
		// is not a valid Form instance (e.g. an unexpected filter returned
		// something else).
		if ( ! $form instanceof Form ) {
			return $payment_method_types;
		}

		if ( ! PaymentMethods\is_form_stripe_link_disabled( $form ) ) {
			return $payment_method_types;
		}

		return array_values(
			array_diff( $payment_method_types, array( 'link' ) )
		);
	}

	/**
	 * Returns the configuration for available payment method types for the given request.
	 *
	 * @since 4.7.0
	 * @since 4.17.5 Accepts the already calculated payment method types, to
	 *               avoid calculating the payment amount (which can require
	 *               Stripe API requests for coupons and taxes) again.
	 *
	 * @param \WP_REST_Request   $request The payment request.
	 * @param array<string>|null $payment_method_types Optional. Payment method types returned by
	 *                                                 `get_payment_method_types()` for this request.
	 *                                                 Calculated if not an array. Default null.
	 * @return array<string, array<string, mixed>>
	 * @throws \Exception If the payment method types are calculated and no payment
	 *                    method type accepts the payment amount.
	 */
	public static function get_payment_method_options( $request, $payment_method_types = null ) {
		$form = self::get_form( $request );

		if ( ! is_array( $payment_method_types ) ) {
			$payment_method_types = self::get_payment_method_types( $request );
		}

		// Determine if the request being made should be considered "recurring"
		// in the context of how Stripe handles payment methods.
		$is_recurring = (
			// Recurring prices use the Subscription API.
			self::has_recurring_price( $request ) ||
			// Multiple line items use the Subscription or Invoice API.
			$form->allows_multiple_line_items()
		);

		$payment_method_options = array(
			'card'            => array(
				'setup_future_usage' => 'off_session',
			),
			// Only applied when Link is in the payment method types.
			'link'            => array(
				'setup_future_usage' => 'off_session',
			),
			'sepa_debit'      => array(
				'setup_future_usage' => 'off_session',
			),
			'us_bank_account' => array(
				'setup_future_usage' => 'off_session',
			),
		);

		// If ach-debit is enabled, check if the verification_method.instant
		// flag is set. If it is not, force instant verification.
		/** @var array<\SimplePay\Core\PaymentMethods\PaymentMethod> */
		$payment_methods = PaymentMethods\get_form_payment_methods( $form );

		$ach_direct_debit = array_filter(
			$payment_methods,
			function ( $payment_method ) {
				return 'ach-debit' === $payment_method->id;
			}
		);

		if ( ! empty( $ach_direct_debit ) ) {
			$pm     = current( $ach_direct_debit );
			$manual = isset( $pm->config['verification_method'] ) && 'manual' === $pm->config['verification_method'];

			$payment_method_options['us_bank_account']['verification_method'] = $manual
			? 'automatic'
			: 'instant';
		}

		// Bank transfers need the funding type (and the bank transfer type
		// for the account country and currency) to be charged.
		// @see https://github.com/awesomemotive/wp-simple-pay-pro/issues/3456.
		if ( in_array( PaymentMethods\AsyncPaymentMethods::BANK_TRANSFER_TYPE, $payment_method_types, true ) ) {
			$bank_transfer_options = self::get_bank_transfer_options(
				self::get_currency( $request )
			);

			if ( null !== $bank_transfer_options ) {
				$payment_method_options[ PaymentMethods\AsyncPaymentMethods::BANK_TRANSFER_TYPE ] = $bank_transfer_options;
			}
		}

		// Remove `setup_future_usage` if the form is recurring. This gets set
		// at the Subscription's top level `off_session=true` parameter instead.
		$payment_method_options = array_map(
			function ( $payment_method_options ) use ( $is_recurring ) {
				if ( true === $is_recurring ) {
					unset( $payment_method_options['setup_future_usage'] );
				}

				return $payment_method_options;
			},
			$payment_method_options
		);

		// Filter out payment methods that are not available for the given request.
		return array_filter(
			$payment_method_options,
			function ( $payment_method_type ) use ( $payment_method_types ) {
				return in_array( $payment_method_type, $payment_method_types, true );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Returns the `payment_method_options[customer_balance]` value needed to
	 * charge a bank transfer in the given currency with the connected Stripe
	 * account.
	 *
	 * @since 4.17.9
	 *
	 * @param string $currency Payment currency.
	 * @return array<string, mixed>|null Options, or null if the Stripe account
	 *                                   can't accept a bank transfer in the currency.
	 */
	public static function get_bank_transfer_options( $currency ) {
		return PaymentMethods\AsyncPaymentMethods::get_bank_transfer_options(
			simpay_get_setting( 'account_country', 'us' ),
			$currency
		);
	}

	/**
	 * Returns the payment method type for the given request.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_payment_method_type( $request ) {
		/** @var string $payment_method_type */
		$payment_method_type = $request->get_param( 'payment_method_type' );

		return $payment_method_type;
	}

	/**
	 * Returns the URL to redirect to after a successful payment.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_return_url( $request ) {
		$form = self::get_form( $request );

		return self::get_valid_url_or_fallback(
			$form->payment_success_page,
			add_query_arg(
				array(
					'form_id' => $form->id,
				),
				esc_url_raw( home_url() )
			)
		);
	}

	/**
	 * Returns the URL to redirect to if a payment is cancelled.
	 *
	 * @since 4.7.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return string
	 */
	public static function get_cancel_url( $request ) {
		$form = self::get_form( $request );

		return self::get_valid_url_or_fallback(
			$form->payment_cancelled_page,
			esc_url_raw( home_url() )
		);
	}

	/**
	 * Returns the given URL if it is an absolute http(s) URL, otherwise the
	 * fallback URL.
	 *
	 * Shared by the return and cancel URL helpers so an empty, relative, or
	 * otherwise malformed confirmation page URL is never sent to Stripe.
	 *
	 * The check is purely structural. The URL is only ever a browser redirect
	 * target and the server never requests it, so `wp_http_validate_url()`
	 * (an outbound-request guard) is not used: it performs a DNS lookup and
	 * rejects valid redirect targets on non-standard ports or private hosts.
	 *
	 * @since 4.17.5
	 *
	 * @param mixed  $url      The URL to validate.
	 * @param string $fallback The URL to use when `$url` is not valid.
	 * @return string
	 */
	private static function get_valid_url_or_fallback( $url, $fallback ) {
		if ( ! is_string( $url ) ) {
			return $fallback;
		}

		$url   = esc_url_raw( $url );
		$parts = wp_parse_url( $url );

		if (
			! is_array( $parts ) ||
			! isset( $parts['scheme'], $parts['host'] ) ||
			! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
		) {
			return $fallback;
		}

		// Credentials in a redirect URL are never legitimate here.
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $fallback;
		}

		$host = $parts['host'];

		// A bracketed host must be a real IPv6 address, e.g. not `[:::]` or
		// `[1.2.3.4]`.
		if ( 0 === strpos( $host, '[' ) ) {
			if (
				']' !== substr( $host, -1 ) ||
				false === filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
			) {
				return $fallback;
			}

			return $url;
		}

		// Otherwise the host must be a hostname. This rejects values
		// `esc_url_raw()` turned into a pseudo-host, e.g. the plain text
		// "thank you page" becomes `http://thank%20you%20page`.
		if ( 1 !== preg_match( '/^[^\s%\/?#\[\]@:]+$/', $host ) ) {
			return $fallback;
		}

		return $url;
	}

	/**
	 * Returns the trial period days for the given request.
	 *
	 * @since 4.11.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return int
	 */
	public static function get_trial_period_days_from_price_ids( $request ) {
		$prices            = self::get_price_ids( $request );
		$trial_period_days = array( 0 );

		foreach ( $prices as $price_data ) {

			$price = (object) $price_data['price_data'];
			if ( $price->recurring && isset( $price->recurring['trial_period_days'] ) ) {
				array_push( $trial_period_days, $price->recurring['trial_period_days'] );
			}
		}

		return max( $trial_period_days );
	}

	/**
	 * Determines if the form has a trial period.
	 *
	 * @since 4.11.0
	 *
	 * @param \WP_REST_Request $request The payment request.
	 * @return bool
	 */
	public function has_trial_period( $request ) {
		$trial_period_days = self::get_trial_period_days_from_price_ids( $request );

		return $trial_period_days > 0;
	}
}
