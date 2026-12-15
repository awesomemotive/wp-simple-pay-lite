<?php
/**
 * Telemetry: Transactions
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2023, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.7.10
 */

namespace SimplePay\Core\CustomerSuccess\TelemetryData;

/**
 * TransactionTelemetryData class.
 *
 * @since 4.7.10
 */
class StatTelemetryData extends AbstractTransactionTelemetryData {

	/**
	 * {@inheritdoc}
	 */
	public function get() {
		$lifetime = $this->get_transaction_amount_by_pm_by_date_range();

		/** @var string $currency */
		$currency = simpay_get_setting( 'currency', 'usd' );
		$currency = strtolower( $currency );

		return array(
			sprintf( 'transaction_average_%s', $currency ) => $this->get_average_transaction_amount(),
			sprintf( 'transaction_total_%s', $currency )   => array_reduce(
				$lifetime,
				function ( $carry, $amount ) {
					return (int) $carry + (int) $amount['total'];
				},
				0
			),
			sprintf( 'transaction_count_%s', $currency )   => array_reduce(
				$lifetime,
				function ( $carry, $amount ) {
					return (int) $carry + (int) $amount['count'];
				},
				0
			),

			'form_count'                                   => $this->get_form_count(),
			'form_price_options_average'                   => $this->get_price_options_average(),
			'form_custom_fields_average'                   => $this->get_custom_fields_average(),
			'form_payment_methods_average'                 => $this->get_payment_methods_average(),
		);
	}

	/**
	 * Returns the number of `simple-pay` post_type posts that are not auto drafts.
	 *
	 * @since 4.7.10
	 *
	 * @return int
	 */
	private function get_form_count() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( ID ) FROM $wpdb->posts WHERE post_type = %s AND post_status != %s",
				'simple-pay',
				'auto-draft'
			)
		);
	}

	/**
	 * Returns the average transaction amount for the site's default currency.
	 *
	 * @since 4.7.10
	 *
	 * @return int
	 */
	private function get_average_transaction_amount() {
		global $wpdb;

		/** @var string $currency */
		$currency = simpay_get_setting( 'currency', 'usd' );
		$currency = strtolower( $currency );

		$select_value = simpay_is_zero_decimal( $currency )
			? 'AVG(amount_total)'
			: 'AVG(amount_total / 100)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$average = $wpdb->get_var(
			// @phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT {$select_value} AS average_amount
				FROM {$wpdb->prefix}wpsp_transactions
				WHERE status = 'succeeded'
				AND currency = %s;",
				$currency
			)
			// @phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return (int) round( (float) $average );
	}

	/**
	 * Returns the average number of price options on each payment form.
	 *
	 * @since 4.7.10
	 *
	 * @return int
	 */
	private function get_price_options_average() {
		global $wpdb;

		$payment_mode = simpay_is_test_mode() ? 'test' : 'live';

		$price_option_meta = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = %s",
				sprintf( '_simpay_prices_%s', $payment_mode )
			)
		);

		$total = 0;

		foreach ( $price_option_meta as $price_option ) {
			$price_option_data = maybe_unserialize( $price_option );

			if ( ! is_array( $price_option_data ) ) {
				continue;
			}

			$total += count( $price_option_data );
		}

		return $this->get_average( $total, count( $price_option_meta ) );
	}

	/**
	 * Returns the average number of payment methods on each payment form.
	 *
	 * @since 4.7.10
	 *
	 * @return int
	 */
	private function get_payment_methods_average() {
		global $wpdb;

		$payment_methods_meta = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = %s",
				'_payment_methods'
			)
		);

		$total = 0;

		foreach ( $payment_methods_meta as $payment_methods ) {
			$payment_methods = maybe_unserialize( $payment_methods );

			if ( ! is_array( $payment_methods ) ) {
				continue;
			}

			// Payment methods are stored under a single (legacy) context key.
			$payment_methods = current( $payment_methods );

			if ( ! is_array( $payment_methods ) ) {
				continue;
			}

			$total += count( $payment_methods );
		}

		return $this->get_average( $total, count( $payment_methods_meta ) );
	}

	/**
	 * Returns the average number of custom fields per form.
	 *
	 * @since 4.7.10
	 *
	 * @return int
	 */
	private function get_custom_fields_average() {
		global $wpdb;

		$custom_fields_meta = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = %s",
				'_custom_fields'
			)
		);

		$total = 0;

		foreach ( $custom_fields_meta as $custom_field ) {
			$custom_field_data = maybe_unserialize( $custom_field );

			if ( ! is_array( $custom_field_data ) ) {
				continue;
			}

			foreach ( $custom_field_data as $custom_field_children ) {
				if ( ! is_array( $custom_field_children ) ) {
					continue;
				}

				$total += count( $custom_field_children );
			}
		}

		return $this->get_average( $total, count( $custom_fields_meta ) );
	}

	/**
	 * Returns a floored average, or 0 when there is nothing to average.
	 *
	 * @since 4.17.8
	 *
	 * @param int $total Sum of the values.
	 * @param int $count Number of values.
	 * @return int
	 */
	private function get_average( $total, $count ) {
		if ( 0 === $count ) {
			return 0;
		}

		return (int) floor( $total / $count );
	}
}
