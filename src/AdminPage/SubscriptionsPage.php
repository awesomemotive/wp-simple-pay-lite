<?php
/**
 * Admin: "Subscriptions" page
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.4
 */

namespace SimplePay\Core\AdminPage;

use SimplePay\Core\Admin\ListTable\SubscriptionsListTable;
use SimplePay\Core\RestApi\Internal\Subscription\ManageSubscriptionRoute;
use SimplePay\Core\Subscription\Subscription;
use SimplePay\Core\Subscription\SubscriptionStatus;
use SimplePay\Core\Utils\AccountScope;

/**
 * SubscriptionsPage class.
 *
 * @since 4.17.4
 */
class SubscriptionsPage extends AbstractAdminPage implements AdminSecondaryPageInterface {

	/**
	 * {@inheritdoc}
	 */
	public function get_position() {
		return 2;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_capability_requirement() {
		return 'manage_options';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_menu_title() {
		return __( 'Subscriptions', 'stripe' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_page_title() {
		return __( 'Subscriptions', 'stripe' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_page_slug() {
		return 'simpay-subscriptions';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_parent_slug() {
		return 'edit.php?post_type=simple-pay';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_block_editor() {
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function render() {
		// The list and detail views reuse the Transactions stylesheet -- the
		// `.simpay-txn-*` classes are generic to both pages.
		wp_enqueue_style(
			'simpay-admin-page-transactions',
			SIMPLE_PAY_INC_URL . 'core/assets/css/simpay-admin-page-transactions.css',
			array(),
			SIMPLE_PAY_VERSION
		);

		$this->enqueue_pause_actions();

		// Detail view.
		if ( ! empty( $_GET['subscription_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->render_detail_view();
			return;
		}

		// List view.
		$this->render_list_view();
	}

	/**
	 * Renders the list view.
	 *
	 * @since 4.17.4
	 *
	 * @return void
	 */
	private function render_list_view() {
		$list_table = new SubscriptionsListTable();
		$list_table->prepare_items();

		// @todo use a ViewLoader
		// `include`, not `include_once`: a template renders wherever it is
		// asked to, and rendering one twice in a process must not silently
		// produce nothing the second time.
		include SIMPLE_PAY_DIR . '/views/admin-page-subscriptions.php';
	}

	/**
	 * Renders the detail view for a single subscription.
	 *
	 * Scoped to the connected Stripe account, like every other read this page
	 * performs (#3533). Without it a subscription belonging to a previously
	 * connected account stayed reachable by ID, through the one query where
	 * the ID was the whole of the lookup.
	 *
	 * The payment mode is deliberately not part of the scope. A payment form
	 * can override the global mode, so both modes' rows coexist and this view
	 * is meant to open either one -- the back link derives the list's mode
	 * from the row itself rather than from the request.
	 *
	 * @since 4.17.4
	 *
	 * @return void
	 */
	private function render_detail_view() {
		global $wpdb;

		$subscription_id = absint( $_GET['subscription_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$account_scope   = AccountScope::get_where_fragment();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $account_scope is itself a prepared fragment; only the table name is interpolated.
				"SELECT * FROM {$wpdb->prefix}wpsp_subscriptions WHERE id = %d{$account_scope}",
				$subscription_id
			)
		);

		if ( ! $row ) {
			wp_die( esc_html__( 'Subscription not found.', 'stripe' ) );
		}

		$subscription = new Subscription( (array) $row );

		// Powers the detail view's copy-to-clipboard buttons.
		wp_enqueue_script(
			'simpay-admin-transactions',
			SIMPLE_PAY_INC_URL . 'core/assets/js/simpay-admin-transactions.js',
			array(),
			SIMPLE_PAY_VERSION,
			true
		);

		// @todo use a ViewLoader
		include SIMPLE_PAY_DIR . '/views/admin-page-subscription-detail.php';
	}

	/**
	 * Enqueues the script behind the Pause and Resume actions, on both the
	 * list and the detail view, and the Cancel action on the detail view.
	 *
	 * @since 4.17.8
	 *
	 * @return void
	 */
	private function enqueue_pause_actions() {
		wp_enqueue_script(
			'simpay-admin-subscriptions',
			SIMPLE_PAY_INC_URL . 'core/assets/js/simpay-admin-subscriptions.js',
			array( 'wp-api-fetch' ),
			SIMPLE_PAY_VERSION,
			true
		);

		wp_localize_script(
			'simpay-admin-subscriptions',
			'simpayAdminSubscriptions',
			array(
				'paths' => array(
					'pause'  => '/wpsp/__internal__/subscription/pause',
					'resume' => '/wpsp/__internal__/subscription/resume',
					'cancel' => '/wpsp/__internal__/subscription/cancel',
				),
				'i18n'  => array(
					'confirmCancel' => 'immediately' === ManageSubscriptionRoute::get_cancel_schedule()
						? __(
							'Cancel this subscription now? It ends right away and cannot be resumed.',
							'stripe'
						)
						: __(
							'Cancel this subscription at the end of the current billing period? The customer will not be charged again.',
							'stripe'
						),
					'confirmPause'  => __(
						'Pause payment collection for this subscription? The customer will not be charged until it is resumed.',
						'stripe'
					),
					'confirmResume' => __(
						'Resume payment collection for this subscription? The customer will be charged again at the next renewal.',
						'stripe'
					),
					'working'       => __( 'Please wait…', 'stripe' ),
					'error'         => __(
						'Unable to update the subscription. Please try again.',
						'stripe'
					),
				),
			)
		);
	}

	/**
	 * Returns the upgrade modal attributes for the Pause and Resume actions.
	 *
	 * Pausing and resuming payment collection needs the Plus plan or higher.
	 * Without it (Lite, or a Personal license) the buttons stay visible and
	 * open the upgrade modal instead of calling Stripe.
	 *
	 * @since {next}
	 *
	 * @return string Escaped attributes, or an empty string when pausing is
	 *                available.
	 */
	public static function get_pause_upsell_attributes() {
		if ( SubscriptionStatus::is_pause_available() ) {
			return '';
		}

		$is_lite = simpay_get_license()->is_lite();

		$attributes = array(
			'data-available'             => 'no',
			'data-upgrade-title'         => __( 'Unlock Subscription Pausing', 'stripe' ),
			'data-upgrade-description'   => $is_lite
				? __(
					'Pause payment collection for a subscription and resume it later with <strong>WP Simple Pay Pro</strong>.',
					'stripe'
				)
				: sprintf(
					/* translators: %s License level required, wrapped in <strong> tags. */
					__(
						'Pause payment collection for a subscription and resume it later on the %s plan and higher.',
						'stripe'
					),
					'<strong>' . __( 'Plus', 'stripe' ) . '</strong>'
				),
			'data-upgrade-url'           => simpay_pro_upgrade_url(
				'subscriptions',
				'Pause subscriptions'
			),
			'data-upgrade-purchased-url' => simpay_docs_link(
				'Pause subscriptions (already purchased)',
				$is_lite
					? 'upgrading-wp-simple-pay-lite-to-pro'
					: 'activate-wp-simple-pay-pro-license',
				'subscriptions',
				true
			),
		);

		$html = array();

		foreach ( $attributes as $name => $value ) {
			$html[] = sprintf(
				'%s="%s"',
				$name,
				in_array( $name, array( 'data-upgrade-url', 'data-upgrade-purchased-url' ), true )
					? esc_url( $value )
					: esc_attr( $value )
			);
		}

		return implode( ' ', $html );
	}

	/**
	 * Returns the notice to show after a subscription was paused, resumed or
	 * canceled.
	 *
	 * The script reloads the page with a `sub_notice` query variable once the
	 * request succeeds.
	 *
	 * @since 4.17.8
	 *
	 * @return string Notice text, or an empty string when there is none.
	 */
	public static function get_pause_notice() {
		$notice = isset( $_GET['sub_notice'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag.
			? sanitize_key( wp_unslash( $_GET['sub_notice'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only display flag.
			: '';

		switch ( $notice ) {
			case 'paused':
				return __(
					'Subscription paused. The customer will not be charged until it is resumed.',
					'stripe'
				);
			case 'resumed':
				return __(
					'Subscription resumed. The customer will be charged again at the next renewal.',
					'stripe'
				);
			case 'canceled':
				return __(
					'Subscription canceled.',
					'stripe'
				);
			case 'cancel_scheduled':
				return __(
					'Subscription set to cancel at the end of the current billing period. The customer will not be charged again.',
					'stripe'
				);
			default:
				return '';
		}
	}
}
