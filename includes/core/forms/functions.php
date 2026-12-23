<?php
/**
 * Payment Form: Functions
 *
 * @package SimplePay\Core\Payment_Form
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SimplePay\Core\PaymentForm\PriceOptions;

/**
 * Returns a list of prices associated with a Payment Form's Payment Mode.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return \SimplePay\Core\PaymentForm\PriceOption[]
 */
function simpay_get_payment_form_prices( $form ) {
	if ( false === $form ) {
		return array();
	}

	$price_options = ( new PriceOptions( $form ) )->get_prices();

	/**
	 * Filters the price options for a specific Payment Form.
	 *
	 * @since 4.1.1
	 *
	 * @param \SimplePay\Core\PaymentForm\PriceOption[] $price_options Price option.
	 * @param \SimplePay\Core\Abstracts\Form            $form Payment Form.
	 */
	$price_options = apply_filters(
		'simpay_get_payment_form_price_options',
		$price_options,
		$form
	);

	return $price_options;
}

/**
 * Retrieves a specific price option.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @param string                         $price_id Price option ID.
 * @return false|\SimplePay\Core\PaymentForm\PriceOption Price option. False if
 *                                                       not found.
 */
function simpay_payment_form_prices_get_price_by_id( $form, $price_id ) {
	$prices = simpay_get_payment_form_prices( $form );
	$prices = array_filter(
		$prices,
		function ( $price ) use ( $price_id ) {
			return $price->id === $price_id;
		}
	);

	if ( empty( $prices ) ) {
		return false;
	}

	return current( $prices );
}

/**
 * Retrieves a specific price option by instance ID.
 *
 * @since 4.11.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @param string                         $instance_id Price option Instance ID.
 * @return false|\SimplePay\Core\PaymentForm\PriceOption Price option. False if
 *                                                       not found.
 */
function simpay_payment_form_prices_get_price_by_instance_id( $form, $instance_id ) {
	$prices = simpay_get_payment_form_prices( $form );
	$prices = array_filter(
		$prices,
		function ( $price ) use ( $instance_id ) {
			return $price->instance_id === $instance_id;
		}
	);

	if ( empty( $prices ) ) {
		return false;
	}

	return current( $prices );
}

/**
 * Determines if the stored price has been defined in Stripe.
 *
 * @since 4.1.0
 *
 * @param string $price_id Price option ID.
 * @return bool
 */
function simpay_payment_form_prices_is_defined_price( $price_id ) {
	if ( null === $price_id ) {
		return false;
	}

	return strpos( $price_id, 'simpay_' ) !== 0;
}

/**
 * Determines if a list of Prices includes a recurring Price.
 *
 * @since 4.1.0
 *
 * @param array array<\SimplePay\Core\PaymentForm\PriceOption> $prices Price options.
 * @return bool
 */
function simpay_payment_form_prices_has_subscription_price( $prices ) {
	$has_subscription = false;

	foreach ( $prices as $price ) {
		if ( null !== $price->recurring ) {
			$has_subscription = true;
			break;
		}
	}

	return $has_subscription;
}

/**
 * Retrieves the first recurring price option.
 *
 * This is only used to fill legacy Payment Form properties and should not be
 * extended.
 *
 * @since 4.1.0
 * @access private
 *
 * @param \SimplePay\Core\PaymentForm\PriceOption[] $prices Price options.
 * @return \SimplePay\Core\PaymentForm\PriceOption[]|array
 */
function __unstable_simpay_get_payment_form_prices_subscription_price( $prices ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	$has_subscription = simpay_payment_form_prices_has_subscription_price( $prices );

	if ( false === $has_subscription ) {
		return array();
	}

	foreach ( $prices as $price ) {
		if ( null !== $price->recurring ) {
			return $price;
			break;
		}
	}

	return array();
}

/**
 * Returns the default price option for a Payment FOrm.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\PaymentForm\PriceOption[] $prices Prices list.
 * @return false|\SimplePay\Core\PaymentForm\PriceOption Default price, or first price.
 *                                                       False if no prices are found.
 */
function simpay_get_payment_form_default_price( $prices ) {
	$price = current(
		array_filter(
			$prices,
			function ( $price ) {
				return null !== $price->default && true === $price->default;
			}
		)
	);

	// Fallback to the first price.
	if ( false === $price ) {
		$price = current( $prices );
	}

	return $price;
}

/**
 * Determines if a list of prices includes the ability to set a custom amount.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\PaymentForm\PriceOption[] $prices Price options.
 * @return bool
 */
function simpay_payment_form_prices_has_custom_price( $prices ) {
	$prices = array_filter(
		$prices,
		function ( $price ) {
			return false === $price->is_defined_amount();
		}
	);

	return ! empty( $prices );
}

/**
 * Retrieves the first custom price option.
 *
 * This is only used to fill legacy Payment Form properties and should not be
 * extended.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\PaymentForm\PriceOption[] $prices Price options.
 * @return \SimplePay\Core\PaymentForm\PriceOption[]|false Price option or false if no custom
 *                                                         amounts are allowed.
 */
function __unstable_simpay_get_payment_form_custom_price( $prices ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	$has_custom_price = simpay_payment_form_prices_has_custom_price( $prices );

	if ( false === $has_custom_price ) {
		return false;
	}

	$prices = array_filter(
		$prices,
		function ( $price ) {
			return false === $price->is_defined_amount();
		}
	);

	if ( empty( $prices ) ) {
		return false;
	}

	return current( $prices );
}

/**
 * Determines if a list of prices includes the ability to optionally recur.
 *
 * @since 4.1.0
 *
 * @param \SimplePay\Core\PaymentForm\PriceOption[] $prices Price options.
 * @return bool
 */
function simpay_payment_form_prices_has_recurring_price( $prices ) {
	$prices = array_filter(
		$prices,
		function ( $price ) {
			return true === $price->can_recur;
		}
	);

	return ! empty( $prices );
}

/**
 * Determines whether a Stripe Elements payment method is enabled on a form.
 *
 * @since 4.17.2
 *
 * @param array  $payment_methods Payment methods meta from `_payment_methods`.
 * @param string $method_id Stripe Element payment method id (e.g. `klarna`).
 * @return bool
 */
function simpay_payment_form_has_stripe_element_payment_method( $payment_methods, $method_id ) {
	return isset( $payment_methods['stripe-elements'][ $method_id ]['id'] );
}

/**
 * Determines if a form's payment methods force the Address field to collect a
 * shipping address.
 *
 * Afterpay/Clearpay requires a shipping address, so the Address Type is locked
 * to Shipping in the form builder and force-set on save while it is enabled.
 *
 * "Enabled" matches how the builder renders the Afterpay/Clearpay toggle: the
 * saved entry only counts while the payment method is registered, available
 * and supported in the Stripe account's country. A stale entry (for example
 * after the account country changed) renders the toggle unchecked, so it must
 * not lock the Address Type or force Shipping either.
 *
 * @since 4.17.5
 *
 * @param mixed $payment_methods Payment methods meta (`_payment_methods`).
 * @return bool
 */
function simpay_payment_form_requires_shipping_address( $payment_methods ) {
	if ( ! is_array( $payment_methods ) ) {
		return false;
	}

	if (
		! simpay_payment_form_has_stripe_element_payment_method(
			$payment_methods,
			'afterpay-clearpay'
		)
	) {
		return false;
	}

	if ( ! function_exists( '\SimplePay\Core\PaymentMethods\get_payment_method' ) ) {
		return false;
	}

	$payment_method = \SimplePay\Core\PaymentMethods\get_payment_method( 'afterpay-clearpay' );

	if ( false === $payment_method ) {
		return false;
	}

	return $payment_method->is_available() && $payment_method->is_country_supported();
}

/**
 * Determines if a form's Address field collects a shipping address.
 *
 * @since 4.17.5
 *
 * @param mixed $fields  Custom fields (`_custom_fields`).
 * @param bool  $fallback Returned when there are no fields or no Address field.
 * @return bool
 */
function simpay_payment_form_address_collects_shipping( $fields, $fallback = false ) {
	if ( ! is_array( $fields ) || empty( $fields['address'] ) || ! is_array( $fields['address'] ) ) {
		return $fallback;
	}

	$address_field = current( $fields['address'] );

	return is_array( $address_field )
		&& isset( $address_field['collect-shipping'] )
		&& 'yes' === $address_field['collect-shipping'];
}

/**
 * Ensures the Address and Amount Breakdown fields are present and configured
 * correctly when required by enabled payment methods or location-based taxes.
 *
 * Shared between the `overlay` and `embedded` form display types. The Address
 * field is required for Klarna, Afterpay/Clearpay, and automatic taxes;
 * Afterpay additionally requires shipping collection. The Amount Breakdown
 * (`total_amount`) is required when automatic taxes are enabled.
 *
 * @since 4.17.2
 *
 * @param array  $fields          Current custom fields.
 * @param int    $form_id         Form ID.
 * @param array  $payment_methods Payment methods meta.
 * @param string $tax_status      Tax status meta.
 * @param int    $count           Field count, mutated when fields are added.
 * @param array  $changes         Notice strings, mutated when fields are added.
 * @param mixed  $saved_fields    Optional. Custom fields saved before the current
 *                                request, used to tell when the Address Type
 *                                actually changes. Default null (compare against
 *                                `$fields` only).
 * @return array Updated fields.
 */
function simpay_payment_form_ensure_address_and_total_fields(
	$fields,
	$form_id,
	$payment_methods,
	$tax_status,
	&$count,
	&$changes,
	$saved_fields = null
) {
	$has_klarna         = simpay_payment_form_has_stripe_element_payment_method( $payment_methods, 'klarna' );
	$has_afterpay_entry = simpay_payment_form_has_stripe_element_payment_method( $payment_methods, 'afterpay-clearpay' );
	$is_auto_tax        = 'automatic' === $tax_status;

	// Shipping is only forced while Afterpay/Clearpay can actually be used,
	// matching the builder's lock. A saved entry still requires the Address
	// field, as it did before the lock was introduced.
	$has_afterpay = simpay_payment_form_requires_shipping_address( $payment_methods );

	$needs_required_address = ( $has_klarna || $has_afterpay_entry || $is_auto_tax );

	$shipping_notice = __(
		'The Address field has been set to collect a Shipping Address, which is required by Afterpay/Clearpay.',
		'stripe'
	);

	if ( $needs_required_address ) {
		if ( ! isset( $fields['address'] ) ) {
			$fields['address'][] = array(
				'uid'              => $count,
				'id'               => 'simpay_' . $form_id . '_address',
				'collect-shipping' => $has_afterpay ? 'yes' : 'no',
				'required'         => 'yes',
			);

			$changes[] = __(
				'Address field is required, and has been added to the payment form.',
				'stripe'
			);

			// Explain why the new field is a Shipping Address rather than
			// leaving the merchant to discover it in the builder.
			if ( $has_afterpay ) {
				$changes[] = $shipping_notice;
			}

			++$count;
		} else {
			$current_address_field = current( $fields['address'] );

			$args = array(
				'required' => 'yes',
			);

			if ( $has_afterpay ) {
				$already_shipping = simpay_payment_form_address_collects_shipping( $fields )
					&& simpay_payment_form_address_collects_shipping( $saved_fields, true );

				// Only notify when the value actually changes, so the notice
				// does not repeat on every save once shipping is enabled. The
				// builder locks the control to Shipping before it submits, so
				// the submitted value alone cannot show a Billing -> Shipping
				// switch; the value saved before this request can.
				if ( ! $already_shipping ) {
					$changes[] = $shipping_notice;
				}

				$args['collect-shipping'] = 'yes';
			}

			$fields['address'] = array(
				array_merge(
					$current_address_field,
					$args
				),
			);
		}
	}

	if ( $is_auto_tax && ! isset( $fields['total_amount'] ) ) {
		$fields['total_amount'][] = array();

		++$count;
	}

	return $fields;
}

/**
 * Returns the position a payment form field is displayed at.
 *
 * Matches the order the front end outputs fields in
 * (`SimplePay\Core\Post_Types\Simple_Pay\Edit_Form\get_custom_fields_flat()`):
 * the Payment and Checkout buttons come last, and a field without a saved
 * `order` (one added automatically, before the form is saved in the builder)
 * takes its field type's position.
 *
 * @since 4.17.9
 *
 * @param string               $type       Field type.
 * @param array<string, mixed> $field      Field settings.
 * @param int                  $type_index Position of the field type in the saved fields.
 * @return float
 */
function simpay_payment_form_get_field_display_order( $type, $field, $type_index ) {
	if ( in_array( (string) $type, array( 'payment_button', 'checkout_button' ), true ) ) {
		return 9999.0;
	}

	if ( isset( $field['order'] ) && is_scalar( $field['order'] ) ) {
		return floatval( $field['order'] );
	}

	return (float) $type_index;
}

/**
 * Returns the next free field ID for a field added to a payment form.
 *
 * Fields are keyed by type, so the number of field types is not the number
 * of fields, and a field added with that count could reuse an existing
 * field's ID (e.g. the Checkout Button's). Fields with the same ID render
 * elements with the same HTML `id`, which breaks their labels and scripts.
 *
 * @since 4.17.7
 *
 * @param mixed $fields Payment form custom fields, keyed by field type.
 * @return int Next free field ID.
 */
function simpay_payment_form_get_next_field_uid( $fields ) {
	if ( ! is_array( $fields ) ) {
		return 0;
	}

	$next = count( $fields );

	foreach ( $fields as $type_fields ) {
		if ( ! is_array( $type_fields ) ) {
			continue;
		}

		foreach ( $type_fields as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['uid'] ) ) {
				continue;
			}

			if ( ! is_numeric( $field['uid'] ) ) {
				continue;
			}

			$next = max( $next, (int) $field['uid'] + 1 );
		}
	}

	return $next;
}

/**
 * Gives every payment form field a unique, non-zero ID.
 *
 * Before 4.17.7 a field added automatically (such as a required Price
 * Selector) could take an ID another field already used. Two fields with the
 * same ID collapse into one in the conditional logic field list, so one of
 * them can no longer be picked as a rule's source (#3630).
 *
 * In each group of fields that share an ID, one field keeps it and the others
 * get the next free IDs. The field that keeps it is the first, in display
 * order, whose input name is built from its ID (so its saved metadata key does
 * not change), or else the first field. Fields with a missing, empty, or zero
 * ID also get a new one. Non-numeric IDs are left as they are.
 *
 * A conditional logic rule that pointed at a shared ID keeps pointing at the
 * field it was evaluated against, the first one in display order (as the
 * front end reads it), whichever ID that field ends up with. If the rule's
 * operator does not fit that field, the rule follows the next field it fits
 * (e.g. a "Price equals" rule follows the Price Selector). If no field in the
 * group fits the operator (or the operator is unknown), the rule is left as it
 * is, so it points at whichever field kept the shared ID.
 *
 * Running the repair again on its own result changes nothing.
 *
 * @since 4.17.9
 *
 * @param mixed $fields Payment form custom fields, keyed by field type.
 * @return mixed The repaired fields, or the value as given if it is not an array.
 */
function simpay_payment_form_repair_field_uids( $fields ) {
	if ( ! is_array( $fields ) ) {
		return $fields;
	}

	// Field types whose input name falls back to `simpay-form-{id}-field-{uid}`.
	// Not Custom Amount: its input is always `simpay_custom_price_amount`, so
	// keeping the shared ID on it would renumber a field whose name uses it.
	$uid_keyed_types = array(
		'text',
		'dropdown',
		'radio',
		'checkbox',
		'number',
		'date',
		'hidden',
		'file_upload',
	);

	// List the fields in display order.
	$refs       = array();
	$type_index = -1;

	foreach ( $fields as $type => $type_fields ) {
		++$type_index;

		if ( ! is_array( $type_fields ) ) {
			continue;
		}

		foreach ( $type_fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$refs[] = array(
				'type'  => (string) $type,
				'key'   => $key,
				'order' => simpay_payment_form_get_field_display_order( $type, $field, $type_index ),
				'index' => count( $refs ),
			);
		}
	}

	usort(
		$refs,
		function ( $a, $b ) {
			if ( $a['order'] === $b['order'] ) {
				return $a['index'] - $b['index'];
			}

			return $a['order'] < $b['order'] ? -1 : 1;
		}
	);

	// Group the fields by ID.
	$groups  = array();
	$missing = array();

	foreach ( $refs as $ref ) {
		$field = $fields[ $ref['type'] ][ $ref['key'] ];
		$uid   = isset( $field['uid'] ) ? $field['uid'] : '';

		if ( '' === $uid || ( is_numeric( $uid ) && (int) $uid < 1 ) ) {
			$missing[] = $ref;
			continue;
		}

		if ( ! is_numeric( $uid ) ) {
			continue;
		}

		$groups[ (string) (int) $uid ][] = $ref;
	}

	$next = max( 1, simpay_payment_form_get_next_field_uid( $fields ) );

	// The fields that shared each ID, in display order, with their new IDs.
	$shared = array();

	foreach ( $groups as $uid => $group ) {
		if ( count( $group ) < 2 ) {
			continue;
		}

		$keeper = 0;

		foreach ( $group as $i => $ref ) {
			$field = $fields[ $ref['type'] ][ $ref['key'] ];

			if ( in_array( $ref['type'], $uid_keyed_types, true ) && empty( $field['metadata'] ) ) {
				$keeper = $i;
				break;
			}
		}

		foreach ( $group as $i => $ref ) {
			$new_uid = (string) $uid;

			if ( $i !== $keeper ) {
				$new_uid = (string) $next;
				++$next;

				$fields[ $ref['type'] ][ $ref['key'] ]['uid'] = $new_uid;
			}

			$shared[ $uid ][] = array(
				'type' => $ref['type'],
				'uid'  => $new_uid,
			);
		}
	}

	foreach ( $missing as $ref ) {
		$fields[ $ref['type'] ][ $ref['key'] ]['uid'] = (string) $next;
		++$next;
	}

	// Without Pro there is no conditional logic to update.
	if (
		empty( $shared ) ||
		! function_exists( '\SimplePay\Pro\Post_Types\Simple_Pay\Util\get_conditional_logic_operators_by_type' )
	) {
		return $fields;
	}

	$operators = \SimplePay\Pro\Post_Types\Simple_Pay\Util\get_conditional_logic_operators_by_type();

	$supports = function ( $type, $operator ) use ( $operators ) {
		return isset( $operators[ $type ] ) && in_array( $operator, $operators[ $type ], true );
	};

	foreach ( $fields as $type => $type_fields ) {
		if ( ! is_array( $type_fields ) ) {
			continue;
		}

		foreach ( $type_fields as $key => $field ) {
			if (
				! is_array( $field ) ||
				! isset( $field['conditional_logic']['rules'] ) ||
				! is_array( $field['conditional_logic']['rules'] )
			) {
				continue;
			}

			foreach ( $field['conditional_logic']['rules'] as $rule_key => $rule ) {
				if ( ! is_array( $rule ) || ! isset( $rule['field'] ) || ! is_numeric( $rule['field'] ) ) {
					continue;
				}

				$rule_uid = (string) (int) $rule['field'];

				if ( ! isset( $shared[ $rule_uid ] ) ) {
					continue;
				}

				$operator = isset( $rule['operator'] ) ? $rule['operator'] : 'equals';

				// The front end and the builder read the first field with a
				// shared ID, so the rule keeps pointing at that field. If the
				// rule's operator does not fit it, the rule follows the next
				// field that it fits (e.g. "Price equals" follows the Price
				// Selector). If no field fits, the rule is left as it is.
				foreach ( $shared[ $rule_uid ] as $shared_field ) {
					if ( $supports( $shared_field['type'], $operator ) ) {
						$fields[ $type ][ $key ]['conditional_logic']['rules'][ $rule_key ]['field'] = $shared_field['uid'];
						break;
					}
				}
			}
		}
	}

	return $fields;
}

/**
 * Ensures Payment Forms have required fields and remove unnecessary fields.
 *
 * @since 4.1.0
 *
 * @param array  $fields Payment Form custom fields.
 * @param int    $form_id Payment Form ID.
 * @param string $form_display_type Payment Form display type.
 * @param mixed  $saved_fields Optional. Custom fields saved before the current
 *                             request. Since 4.17.5. Default null.
 * @return array{fields: array<string, mixed>, changes: array<string>}
 */
function simpay_payment_form_add_missing_custom_fields(
	$fields,
	$form_id,
	$form_display_type = 'embedded',
	$saved_fields = null
) {
	$form = simpay_get_form( $form_id );

	if ( false === $form ) {
		return $fields;
	}

	$prices = simpay_get_payment_form_prices( $form );

	$count = simpay_payment_form_get_next_field_uid( $fields );

	$payment_methods  = get_post_meta( $form_id, '_payment_methods', true );
	$tax_status       = get_post_meta( $form_id, '_tax_status', true );
	$allow_line_items = get_post_meta( $form_id, '_allow_purchasing_multiple_line_items', true );

	$changes = array();

	// Form display type-specific.

	switch ( $form_display_type ) {
		case 'overlay':
			if ( ! isset( $fields['payment_button'] ) ) {
				$fields['payment_button'][] = array(
					'uid' => $count,
					'id'  => 'simpay_' . $form_id . '_payment_button',
				);

				$changes[] = __(
					'Payment Button field is required, and has been added to the payment form.',
					'stripe'
				);
				++$count;
			}

			// Ensure "Customer Email" exists.
			if ( ! isset( $fields['email'] ) ) {
				$fields['email'][] = array(
					'uid'   => $count,
					'id'    => 'simpay_' . $form_id . '_email',
					'label' => 'Email Address',
				);

				$changes[] = __(
					'Customer Email field is required, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			$fields = simpay_payment_form_ensure_address_and_total_fields(
				$fields,
				$form_id,
				is_array( $payment_methods ) ? $payment_methods : array(),
				$tax_status,
				$count,
				$changes,
				$saved_fields
			);
			break;
		case 'stripe_checkout':
			if ( isset( $fields['coupon'] ) ) {
				unset( $fields['coupon'] );
				$changes[] = __( 'The coupon field has been removed since you selected Off-site Stripe Checkout. ', 'stripe' );
			}

			break;
		case 'embedded':
			$pm_methods = is_array( $payment_methods ) ? $payment_methods : array();

			$customer_name_methods = array(
				'bancontact',
				'p24',
				'sepa-debit',
				'klarna',
				'afterpay-clearpay',
				'ach-debit',
			);

			$needs_customer_name = false;

			foreach ( $customer_name_methods as $_pm ) {
				if ( simpay_payment_form_has_stripe_element_payment_method( $pm_methods, $_pm ) ) {
					$needs_customer_name = true;
					break;
				}
			}

			// Ensure "Customer Name" exists if using a payment method that requires it.
			if ( ! isset( $fields['customer_name'] ) && $needs_customer_name ) {
				$fields['customer_name'][] = array(
					'uid'      => $count,
					'id'       => 'simpay_' . $form_id . '_customer_name',
					'label'    => 'Full Name',
					'required' => 'yes',
				);

				$changes[] = __(
					'Customer Name field is required for one or more payment methods, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			// Ensure "Customer Email" exists.
			if ( ! isset( $fields['email'] ) ) {
				$fields['email'][] = array(
					'uid'   => $count,
					'id'    => 'simpay_' . $form_id . '_email',
					'label' => 'Email Address',
				);

				$changes[] = __(
					'Customer Email field is required, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			$fields = simpay_payment_form_ensure_address_and_total_fields(
				$fields,
				$form_id,
				is_array( $payment_methods ) ? $payment_methods : array(),
				$tax_status,
				$count,
				$changes,
				$saved_fields
			);

			// Set "Phone" to optional if using Payment Request Button.
			if (
				isset( $fields['payment_request_button'] ) &&
				isset( $fields['telephone'] )
			) {
				$fields['telephone'] = array(
					array_merge(
						current( $fields['telephone'] ),
						array(
							'required' => 'no',
						)
					),
				);
			}

			// Ensure "Payment Methods" exist.
			if ( ! isset( $fields['card'] ) ) {
				$fields['card'][] = array(
					'order' => 9998,
					'uid'   => $count,
					'id'    => 'simpay_' . $form_id . '_card',
					'label' => '',
				);

				$changes[] = __(
					'Payment Methods is required, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			// Ensure "Checkout" button exists.
			if ( ! isset( $fields['checkout_button'] ) ) {
				$fields['checkout_button'][] = array(
					'order' => 9999,
					'uid'   => $count,
					'id'    => 'simpay_' . $form_id . '_checkout_button',
				);

				$changes[] = __(
					'Checkout Button field is required, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			// Ensure "Payment Button" exists.
			if ( 'overlay' === $form_display_type ) {
				if ( ! isset( $fields['payment_button'] ) ) {
					$fields['payment_button'][] = array(
						'uid' => $count,
						'id'  => 'simpay_' . $form_id . '_payment_button',
					);

					$changes[] = __(
						'Payment Button field is required, and has been added to the payment form.',
						'stripe'
					);
					++$count;
				}
				// Remove "Payment Button".
			} elseif ( isset( $fields['payment_button'] ) ) {
					unset( $fields['payment_button'] );
					$changes[] = __(
						'Payment Button has been removed from the payment form.',
						'stripe'
					);
			}

			break;
		default:
			// Remove "Address" if using automatic taxes.
			if ( 'automatic' === $tax_status ) {
				unset( $fields['customer_name'] );
				unset( $fields['email'] );
				unset( $fields['telephone'] );
				unset( $fields['address'] );
				unset( $fields['tax_id'] );
			}

			// Ensure "Payment Button" exists.
			if ( ! isset( $fields['payment_button'] ) ) {
				$fields['payment_button'][] = array(
					'order' => 9999,
					'uid'   => $count,
					'id'    => 'simpay_' . $form_id . '_payment_button',
				);

				$changes[] = __(
					'Payment Button field is required, and has been added to the payment form.',
					'stripe'
				);

				++$count;
			}

			// Remove unnecessary fields.
			unset( $fields['card'] );
			unset( $fields['checkout_button'] );
			unset( $fields['payment_request_button'] );
			unset( $fields['fee_recovery_toggle'] );
	}

	// Ensure "Price Selector" is always present.
	if ( ! isset( $fields['plan_select'] ) ) {
		$fields['plan_select'][] = array(
			'uid'   => $count,
			'id'    => 'simpay_' . $form_id . '_plan_select_' . $count,
			'label' => 'Choose an amount',
		);

		$changes[] = __( 'Price Selector is required, and has been added to the payment form. ', 'stripe' );
		++$count;
	}

	if ( 'yes' === $allow_line_items ) {
		if ( isset( $fields['custom_amount'] ) ) {
			unset( $fields['custom_amount'] );
			$changes[] = __( 'Custom Amount Input has been removed from the payment form. This field is automatically displayed with multiple line items.', 'stripe' );
		}

		if ( isset( $fields['recurring_amount_toggle'] ) ) {
			unset( $fields['recurring_amount_toggle'] );
			$changes[] = __( 'Recurring Amount Toggle has been removed from the payment form. This field is automatically displayed with multiple line items.', 'stripe' );
		}

		if ( isset( $fields['number'] ) ) {
			foreach ( $fields['number'] as $number_field_index => $number_field ) {
				if ( isset( $number_field['quantity'] ) && 'yes' === $number_field['quantity'] ) {
					unset( $fields['number'][ $number_field_index ] );
					$changes[] = __( 'Quantity Input has been removed from the payment form. This field is automatically displayed with multiple line items.', 'stripe' );
				}
			}
		}

		if ( isset( $fields['radio'] ) || isset( $fields['dropdown'] ) ) {
			foreach ( array( 'radio', 'dropdown' ) as $field_type ) {
				if ( isset( $fields[ $field_type ] ) ) {
					foreach ( $fields[ $field_type ] as $field_index => $field ) {
						if ( isset( $field['amount_quantity'] ) && 'yes' === $field['amount_quantity'] ) {
							unset( $fields[ $field_type ][ $field_index ] );
							$changes[] = __( 'Quantity Input has been removed from the payment form. This field is automatically displayed with multiple line items.', 'stripe' );
						}
					}
				}
			}
		}
	} else {
		// Ensure "Custom Amount" field exists if using a custom amount, and no Subscription.
		$has_custom_amount = simpay_payment_form_prices_has_custom_price( $prices );

		if ( true === $has_custom_amount && ! isset( $fields['custom_amount'] ) ) {
			$fields['custom_amount'][] = array(
				'uid'   => $count,
				'id'    => 'simpay_' . $form_id . '_custom_amount_' . $count,
				'label' => 'Custom Amount',
			);

			$changes[] = __(
				'The Custom Amount Input field is required because you have set a custom amount on your price list, and has been added to the payment form.',
				'stripe'
			);

			++$count;
		} elseif ( false === $has_custom_amount ) {
			if ( isset( $fields['custom_amount'] ) ) {
				unset( $fields['custom_amount'] );
				$changes[] = __( 'Custom Amount Input has been removed from the payment form. A price option that allows user-defined amounts is required. ', 'stripe' );
			}
		}
	}

	// Ensure "Recurring Amount Toggle" field exists if using an optional recurring price.
	$can_recur = simpay_payment_form_prices_has_recurring_price( $prices );

	if (
		'yes' !== $allow_line_items &&
		true === $can_recur && ! isset( $fields['recurring_amount_toggle'] )
	) {
		$fields['recurring_amount_toggle'][] = array(
			'uid'   => $count,
			'id'    => 'simpay_' . $form_id . '_recurring_amount_toggle_' . $count,
			'label' => 'Make this a recurring amount',
		);

		$changes[] = __(
			'Recurring Amount Toggle is required, and has been added to the payment form.',
			'stripe'
		);

		++$count;
	} elseif (
		'yes' !== $allow_line_items &&
		false === $can_recur
	) {
		if ( isset( $fields['recurring_amount_toggle'] ) ) {
			unset( $fields['recurring_amount_toggle'] );
			$changes[] = __(
				'Recurring Amount Toggle has been removed from the payment form. An optionally recurring price option is required.',
				'stripe'
			);
		}
	}

	// Remove "Coupon" field if using Fee Recovery.
	if ( isset( $fields['coupon'] ) ) {
		// Fee recovery toggle exists, remove Coupon.
		if ( isset( $fields['fee_recovery_toggle'] ) ) {
			unset( $fields['coupon'] );
			$changes[] = __(
				'Coupon field has been removed from the payment form because it is incompatible with Fee Recovery.',
				'stripe'
			);
		}

		// Fee recovery exists in Payment Method configuration.
		if ( isset( $payment_methods['stripe-elements'] ) ) {
			foreach ( $payment_methods['stripe-elements'] as $payment_method ) {
				if (
					isset(
						$payment_method['fee_recovery'],
						$payment_method['fee_recovery']['enabled']
					) &&
					'yes' === $payment_method['fee_recovery']['enabled']
				) {
					unset( $fields['coupon'] );
					$changes[] = __(
						'Coupon field has been removed from the payment form because it is incompatible with Fee Recovery.',
						'stripe'
					);
					break;
				}
			}
		}
	}

	// Remove "1-Click Payment Methods" (Payment Request Button).
	unset( $fields['payment_request_button'] );

	// General sorting template for auto-added fields.
	$fields = array_merge(
		array_flip(
			array(
				'customer_name',
				'email',
				'address',
				'plan_select',
				'custom_amount',
				'recurring_amount_toggle',
				'total_amount',
				'card',
				'checkout_button',
			)
		),
		$fields
	);

	// "Checkout Button" and "Payment Button" should always be last.
	if ( isset( $fields['payment_button'] ) ) {
		$payment_button = $fields['payment_button'];
		unset( $fields['payment_button'] );

		$fields['payment_button'] = $payment_button;
	}

	if ( isset( $fields['checkout_button'] ) ) {
		$checkout_button = $fields['checkout_button'];
		unset( $fields['checkout_button'] );

		$fields['checkout_button'] = $checkout_button;
	}

	// Remove empty/invalid fields after sorting.

	$fields = array_filter(
		$fields,
		function ( $field ) {
			return true === is_array( $field );
		}
	);

	return array(
		'fields'  => $fields,
		'changes' => $changes,
	);
}

/**
 * Sanitizes a comma-separated list of email addresses, discarding any
 * addresses that are not valid.
 *
 * Used to sanitize the per-price/product "Payment Notification" recipient
 * override, as well as any other setting that accepts a comma-separated
 * list of email addresses.
 *
 * @since 4.17.8
 *
 * @param mixed $value Comma-separated list of email addresses.
 * @return string Comma-separated list of valid, sanitized email addresses.
 *                Empty string if no valid email addresses are found.
 */
function simpay_sanitize_email_list( $value ) {
	if ( ! is_string( $value ) || '' === trim( $value ) ) {
		return '';
	}

	$emails = array_map( 'trim', explode( ',', $value ) );

	$emails = array_filter(
		$emails,
		function ( $email ) {
			return is_email( $email );
		}
	);

	$emails = array_map( 'sanitize_email', $emails );

	// Deduplicate case-insensitively, since mailbox comparison is not
	// case-sensitive in practice: without this, "Admin@example.com,
	// admin@example.com" would list the same mailbox twice in the `To` header.
	// The first-seen casing is preserved rather than lowercasing the address.
	$unique = array();

	foreach ( $emails as $email ) {
		$key = strtolower( $email );

		if ( isset( $unique[ $key ] ) ) {
			continue;
		}

		$unique[ $key ] = $email;
	}

	return implode( ', ', $unique );
}

/**
 * Determines if a Payment Form sends its "Payment Notification" email to
 * different recipients depending on the purchased price.
 *
 * The behavior is controlled by the "Send to different recipients per price"
 * setting in the form's "Email Notifications" tab. Forms that have no value
 * for that setting but already have a recipient saved on one of their price
 * options (saved before the setting existed) are treated as enabled, so
 * recipients that are already configured keep working.
 *
 * @since 4.17.8
 *
 * @param \SimplePay\Core\Abstracts\Form|false           $form Payment Form.
 * @param \SimplePay\Core\PaymentForm\PriceOption[]|null $prices Optional. The form's price options, if
 *                                                             already retrieved. Avoids retrieving
 *                                                             them a second time.
 * @return bool
 */
function simpay_is_per_price_notification_recipients_enabled( $form, $prices = null ) {
	if ( ! $form instanceof \SimplePay\Core\Abstracts\Form ) {
		return false;
	}

	$setting = get_post_meta(
		$form->id,
		'_email_notification_per_price_recipients',
		true
	);

	if ( 'yes' === $setting ) {
		return true;
	}

	if ( 'no' === $setting ) {
		return false;
	}

	// No saved setting: enabled only if a recipient is already saved.
	if ( ! is_array( $prices ) ) {
		$prices = simpay_get_payment_form_prices( $form );
	}

	foreach ( $prices as $price ) {
		if ( ! empty( $price->notification_recipients ) ) {
			return true;
		}
	}

	return false;
}
