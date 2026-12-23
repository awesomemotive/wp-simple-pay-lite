<?php
/**
 * Utils: Conditional logic
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.9
 */

namespace SimplePay\Core\RestApi\Internal\Payment\Utils;

use SimplePay\Core\Abstracts\Custom_Field;
use SimplePay\Core\PaymentForm\PriceOption;

/**
 * ConditionalLogicUtils class.
 *
 * Re-evaluates a payment form's conditional logic rules on the server, using
 * the submitted form values, so required-field validation can skip fields the
 * customer could not see.
 *
 * This mirrors `includes/pro/assets/js/src/frontend/upe/conditional-logic.js`.
 * The client disables the inputs of a hidden field, so the browser does not
 * submit them, and the server has to reach the same conclusion from the values
 * that were submitted.
 *
 * @since 4.17.9
 */
class ConditionalLogicUtils {

	/**
	 * Determines if a field is hidden by conditional logic, given the submitted
	 * form values.
	 *
	 * Returns true when the field is hidden, and also when visibility cannot be
	 * determined: a rule that decides the result depends on a value the
	 * browser did not submit (a hidden source field, a coupon the form cleared
	 * after applying it, or a recurring amount toggle). In both cases the
	 * server must not be stricter than the client, which never requires a
	 * hidden field.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed>           $field Field settings.
	 * @param string                         $field_type Field type.
	 * @param array<string, mixed>           $custom_fields All of the form's custom fields, keyed by type.
	 * @param \SimplePay\Core\Abstracts\Form $form Payment form.
	 * @param array<string, mixed>           $form_values Submitted form values.
	 * @return bool
	 */
	public static function is_field_hidden( $field, $field_type, $custom_fields, $form, $form_values ) {
		// Conditional logic is a Pro feature. Without it the client never hides
		// a field, so the server must not either.
		if ( ! static::is_conditional_logic_available() ) {
			return false;
		}

		$fields_by_uid = self::get_fields_by_uid( $custom_fields );

		return true !== self::is_field_visible(
			$field,
			$field_type,
			$fields_by_uid,
			$form,
			$form_values,
			array()
		);
	}

	/**
	 * Determines if conditional logic is available (Pro is loaded).
	 *
	 * @since 4.17.9
	 *
	 * @return bool
	 */
	protected static function is_conditional_logic_available() {
		return function_exists( '\SimplePay\Pro\Post_Types\Simple_Pay\Util\get_conditional_logic_excluded_field_types' );
	}

	/**
	 * Determines if a field is visible.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed>                    $field Field settings.
	 * @param string                                  $field_type Field type.
	 * @param array<int|string, array<string, mixed>> $fields_by_uid Fields keyed by UID, with a `type` key.
	 * @param \SimplePay\Core\Abstracts\Form          $form Payment form.
	 * @param array<string, mixed>                    $form_values Submitted form values.
	 * @param array<int|string, bool>                 $visiting UIDs already being evaluated, to stop rule cycles.
	 * @return bool|null True if visible, false if hidden, null if it cannot be determined.
	 */
	private static function is_field_visible( $field, $field_type, $fields_by_uid, $form, $form_values, $visiting ) {
		$excluded_types = \SimplePay\Pro\Post_Types\Simple_Pay\Util\get_conditional_logic_excluded_field_types();

		// These types are never conditionally hidden on the front end.
		if ( in_array( $field_type, $excluded_types, true ) ) {
			return true;
		}

		// Use the same sanitized settings the front end renders as data attributes.
		$attributes = Custom_Field::get_conditional_logic_data_attributes( $field );

		if ( 'yes' !== $attributes['data-conditional-enabled'] ) {
			return true;
		}

		$rules = json_decode( $attributes['data-conditional-rules'], true );

		// No valid rules means there is nothing to evaluate. The client keeps
		// the field visible in this case.
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return true;
		}

		$uid = isset( $field['uid'] ) && is_scalar( $field['uid'] )
			? (string) absint( $field['uid'] )
			: '';

		if ( '' !== $uid ) {
			// A cycle of rules cannot be resolved.
			if ( isset( $visiting[ $uid ] ) ) {
				return null;
			}

			$visiting[ $uid ] = true;
		}

		$evaluations = array();

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			/** @var array{field: string, operator: string, value: string} $rule */
			$source_uid = $rule['field'];

			// The client treats a rule whose source field is not on the form
			// (e.g. it was deleted) as not matching.
			if ( ! isset( $fields_by_uid[ $source_uid ] ) ) {
				$evaluations[] = false;
				continue;
			}

			$source      = $fields_by_uid[ $source_uid ];
			$source_type = is_string( $source['type'] ) ? $source['type'] : '';

			// A hidden source field's inputs are disabled, so its value was not
			// submitted. The client still reads the value from the page, so
			// the server cannot know what the client decided.
			$source_visible = self::is_field_visible(
				$source,
				$source_type,
				$fields_by_uid,
				$form,
				$form_values,
				$visiting
			);

			if ( true !== $source_visible ) {
				$evaluations[] = null;
				continue;
			}

			$source_value = self::get_field_value( $source, $source_type, $form, $form_values );

			// The submitted values do not show what the client read.
			if ( null === $source_value ) {
				$evaluations[] = null;
				continue;
			}

			$evaluations[] = self::evaluate_rule(
				$rule['operator'],
				$rule['value'],
				$source_value
			);
		}

		// A rule that cannot be evaluated only matters when the other rules
		// do not already decide the result.
		if ( 'any' === $attributes['data-conditional-logic'] ) {
			if ( in_array( true, $evaluations, true ) ) {
				$matches = true;
			} elseif ( in_array( null, $evaluations, true ) ) {
				return null;
			} else {
				$matches = false;
			}
		} elseif ( in_array( false, $evaluations, true ) ) {
			$matches = false;
		} elseif ( in_array( null, $evaluations, true ) ) {
			return null;
		} else {
			$matches = true;
		}

		return 'show' === $attributes['data-conditional-action']
			? $matches
			: ! $matches;
	}

	/**
	 * Returns the form's fields keyed by UID.
	 *
	 * When more than one field shares a UID, the first one in display order
	 * wins, matching the client, which reads the type of the first matching
	 * wrapper on the page. Fields are sorted the way the front end prints them
	 * (`SimplePay\Pro\Post_Types\Simple_Pay\Util\get_custom_fields()`): by
	 * `order`, defaulting to the type's position when it is missing, with the
	 * buttons last, and keeping saved order for ties.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed> $custom_fields All of the form's custom fields, keyed by type.
	 * @return array<int|string, array<string, mixed>>
	 */
	private static function get_fields_by_uid( $custom_fields ) {
		$sorted     = array();
		$type_index = 0;

		foreach ( $custom_fields as $type => $fields ) {
			if ( is_array( $fields ) ) {
				foreach ( $fields as $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}

					$field['type'] = (string) $type;

					$sorted[] = array(
						'order' => simpay_payment_form_get_field_display_order( $field['type'], $field, $type_index ),
						'index' => count( $sorted ),
						'field' => $field,
					);
				}
			}

			++$type_index;
		}

		// Keep saved order for ties, like the stable sort PHP 8 uses on the front end.
		usort(
			$sorted,
			function ( $a, $b ) {
				if ( $a['order'] === $b['order'] ) {
					return $a['index'] - $b['index'];
				}

				return $a['order'] < $b['order'] ? -1 : 1;
			}
		);

		$fields_by_uid = array();

		foreach ( $sorted as $entry ) {
			$field = $entry['field'];

			if ( ! isset( $field['uid'] ) || ! is_scalar( $field['uid'] ) ) {
				continue;
			}

			$uid = absint( $field['uid'] );

			// The front end does not output a UID of 0, so it cannot be a source.
			if ( 0 === $uid || isset( $fields_by_uid[ (string) $uid ] ) ) {
				continue;
			}

			$fields_by_uid[ (string) $uid ] = $field;
		}

		return $fields_by_uid;
	}

	/**
	 * Returns a source field's value from the submitted form values, in the
	 * same shape the client's `getFieldValue()` returns.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed>           $field Field settings.
	 * @param string                         $field_type Field type.
	 * @param \SimplePay\Core\Abstracts\Form $form Payment form.
	 * @param array<string, mixed>           $form_values Submitted form values.
	 * @return bool|string|array<int, array{id: string, unit_amount: int|null}>|null Null if the
	 *                                                                             submitted values
	 *                                                                             cannot show it.
	 */
	private static function get_field_value( $field, $field_type, $form, $form_values ) {
		$simpay_field = isset( $form_values['simpay_field'] ) && is_array( $form_values['simpay_field'] )
			? $form_values['simpay_field']
			: array();

		$uid       = isset( $field['uid'] ) && is_scalar( $field['uid'] ) ? (string) $field['uid'] : '';
		$field_key = 'simpay-form-' . $form->id . '-field-' . $uid;
		$meta_key  = isset( $field['metadata'] ) && is_string( $field['metadata'] ) && '' !== $field['metadata']
			? $field['metadata']
			: $field_key;

		switch ( $field_type ) {
			// Unchecked checkboxes are not submitted.
			case 'checkbox':
				return isset( $simpay_field[ $meta_key ] );

			case 'fee_recovery_toggle':
				return isset( $form_values['fee_recovery_toggle'] );

			// The toggle's input name ends in a random number, and the price
			// selector's own toggles use the same name, so the submitted
			// values cannot tell which toggle the client read.
			case 'recurring_amount_toggle':
				return null;

			case 'plan_select':
				return self::get_price_values( $form, $form_values );

			case 'email':
				return self::get_string_value( $form_values, 'simpay_email' );

			case 'customer_name':
				return self::get_string_value( $form_values, 'simpay_customer_name' );

			// The client reads the visible input, which is `simpay_telephone_intl`
			// when international formatting is on.
			case 'telephone':
				return isset( $form_values['simpay_telephone_intl'] )
					? self::get_string_value( $form_values, 'simpay_telephone_intl' )
					: self::get_string_value( $form_values, 'simpay_telephone' );

			// The client reads the field's first <select>, the Tax ID type.
			case 'tax_id':
				return self::get_string_value( $form_values, 'simpay_tax_id_type' );

			// The form clears the coupon input after applying (or failing to
			// apply) a coupon, without re-evaluating rules, so the submitted
			// value may not be the one the client read.
			case 'coupon':
				return null;

			case 'custom_amount':
				return isset( $form_values[ 'simpay_custom_price_amount_' . $field_key ] )
					? self::get_string_value( $form_values, 'simpay_custom_price_amount_' . $field_key )
					: self::get_string_value( $form_values, 'simpay_custom_price_amount' );

			// Dropdown, radio, text, number, and date fields.
			default:
				return self::get_string_value( $simpay_field, $meta_key );
		}
	}

	/**
	 * Returns a submitted value as a string.
	 *
	 * @since 4.17.9
	 *
	 * @param array<int|string, mixed> $values Submitted values.
	 * @param string                   $key Value key.
	 * @return string
	 */
	private static function get_string_value( $values, $key ) {
		if ( ! isset( $values[ $key ] ) || ! is_scalar( $values[ $key ] ) ) {
			return '';
		}

		return (string) $values[ $key ];
	}

	/**
	 * Returns the selected prices, with their unit amounts.
	 *
	 * When a form allows several prices, some prices are checked and disabled
	 * (see `Price_Select::get_price_option_atts()` and
	 * `get_price_selector_radio()`), so the browser does not submit them, but
	 * the client counts them as selected:
	 *
	 * - Required prices, in stock or not.
	 * - The only price of a single-price form, when it is the default and in stock.
	 *
	 * @since 4.17.9
	 *
	 * @param \SimplePay\Core\Abstracts\Form $form Payment form.
	 * @param array<string, mixed>           $form_values Submitted form values.
	 * @return array<int, array{id: string, unit_amount: int|null}>
	 */
	private static function get_price_values( $form, $form_values ) {
		$price_ids = array();

		if ( isset( $form_values['simpay_price'] ) ) {
			// Several checked prices are submitted as a list.
			$submitted = is_array( $form_values['simpay_price'] )
				? $form_values['simpay_price']
				: array( $form_values['simpay_price'] );

			foreach ( $submitted as $price_id ) {
				if ( is_scalar( $price_id ) && '' !== (string) $price_id ) {
					$price_ids[] = (string) $price_id;
				}
			}
		}

		if ( $form->allows_multiple_line_items() ) {
			$prices          = simpay_get_payment_form_prices( $form );
			$is_single_price = 1 === count( $prices );

			foreach ( $prices as $price ) {
				if ( ! is_string( $price->id ) ) {
					continue;
				}

				$is_disabled_and_checked = $price->required ||
					( $is_single_price && $price->default && $price->is_in_stock() );

				if ( $is_disabled_and_checked ) {
					$price_ids[] = $price->id;
				}
			}
		}

		$values = array();

		foreach ( array_unique( $price_ids ) as $price_id ) {
			$price = simpay_payment_form_prices_get_price_by_id( $form, $price_id );

			$values[] = array(
				'id'          => $price_id,
				'unit_amount' => $price instanceof PriceOption ? (int) $price->unit_amount : null,
			);
		}

		return $values;
	}

	/**
	 * Evaluates a single rule, mirroring the client's `evaluateRule()`.
	 *
	 * @since 4.17.9
	 *
	 * @param string                                                           $operator Rule operator.
	 * @param string                                                           $comparison Rule comparison value.
	 * @param bool|string|array<int, array{id: string, unit_amount: int|null}> $value Field value.
	 * @return bool
	 */
	private static function evaluate_rule( $operator, $comparison, $value ) {
		// Prices.
		if ( is_array( $value ) ) {
			foreach ( $value as $price ) {
				if ( 'price_equals' === $operator ) {
					$is_numeric = is_numeric( trim( $comparison ) );

					$matches = $is_numeric
						? null !== $price['unit_amount'] &&
							(int) round( (float) $comparison * 100 ) === $price['unit_amount']
						: $price['id'] === $comparison;
				} else {
					$matches = self::evaluate_rule( $operator, $comparison, $price['id'] );
				}

				if ( $matches ) {
					return true;
				}
			}

			return false;
		}

		// Checkbox and toggle values are booleans.
		if ( is_bool( $value ) ) {
			switch ( $operator ) {
				case 'is_checked':
					return $value;
				case 'is_not_checked':
					return ! $value;
				default:
					// Match the client's `String( true )`.
					$value = $value ? 'true' : 'false';
			}
		}

		switch ( $operator ) {
			case 'equals':
			case 'price_equals':
				return $value === $comparison;
			case 'not_equals':
				return $value !== $comparison;
			case 'contains':
				return '' === $comparison || false !== strpos( $value, $comparison );
			case 'greater_than':
			case 'less_than':
				$number  = self::parse_float( $value );
				$compare = self::parse_float( $comparison );

				// The client compares NaN, which is always false.
				if ( null === $number || null === $compare ) {
					return false;
				}

				return 'greater_than' === $operator
					? $number > $compare
					: $number < $compare;
			case 'is_empty':
				return '' === trim( $value );
			case 'is_not_empty':
				return '' !== trim( $value );
			default:
				return false;
		}
	}

	/**
	 * Parses the leading number of a string, like JavaScript's `parseFloat()`.
	 *
	 * @since 4.17.9
	 *
	 * @param string $value Value to parse.
	 * @return float|null Null if the value does not start with a number.
	 */
	private static function parse_float( $value ) {
		if ( ! preg_match( '/^\s*([+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)/', $value, $matches ) ) {
			return null;
		}

		return (float) $matches[1];
	}
}
