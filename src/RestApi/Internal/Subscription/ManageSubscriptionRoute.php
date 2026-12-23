<?php
/**
 * Subscription management route
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.8
 */

namespace SimplePay\Core\RestApi\Internal\Subscription;

use Exception;
use SimplePay\Core\API;
use SimplePay\Core\EventManagement\SubscriberInterface;
use SimplePay\Core\RestApi\Internal\Payment\Utils\SchemaUtils;
use SimplePay\Core\Subscription\SubscriptionStatus;
use WP_REST_Response;
use WP_REST_Server;

/**
 * ManageSubscriptionRoute class.
 *
 * Registers the admin-only route that cancels a Stripe Subscription, used by
 * the Cancel action on the Subscriptions admin page. Pausing and resuming
 * are a Pro feature, registered from `includes/pro/rest-api/subscription-pause.php`.
 *
 * @since 4.17.8
 * @since 4.17.9 Pause and resume moved to Pro.
 */
class ManageSubscriptionRoute implements SubscriberInterface {

	/**
	 * Route namespace.
	 *
	 * @var non-falsy-string
	 */
	protected $namespace = 'wpsp/__internal__';

	/**
	 * {@inheritdoc}
	 */
	public function get_subscribed_events() {
		return array(
			'rest_api_init' => 'register_route',
		);
	}

	/**
	 * Registers the `POST /wpsp/__internal__/subscription/cancel` route.
	 *
	 * The pause and resume routes are a Pro feature, registered from
	 * `includes/pro/rest-api/subscription-pause.php`.
	 *
	 * @since 4.17.8
	 * @since 4.17.9 Pause and resume moved to Pro.
	 *
	 * @return void
	 */
	public function register_route() {
		$args = self::get_route_args();

		register_rest_route(
			$this->namespace,
			'subscription/cancel',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'cancel_subscription' ),
					'permission_callback' => array( $this, 'can_manage_subscription' ),
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * Determines if the current user can manage the subscription.
	 *
	 * @since 4.17.8
	 *
	 * @return bool
	 */
	public function can_manage_subscription() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Cancels a Subscription.
	 *
	 * Follows the site's "Cancel Subscriptions" schedule setting, the same one
	 * the customer's cancel link uses: at the end of the billing period by
	 * default, or immediately.
	 *
	 * @since 4.17.8
	 *
	 * @param \WP_REST_Request $request The cancel subscription request.
	 * @return \WP_REST_Response
	 */
	public function cancel_subscription( $request ) {
		/** @var string $subscription_id */
		$subscription_id = $request->get_param( 'subscription_id' );
		$schedule        = self::get_cancel_schedule();

		try {
			$api_request_args = self::get_api_request_args( $request );

			$subscription = API\Subscriptions\retrieve(
				$subscription_id,
				$api_request_args
			);

			if ( in_array( $subscription->status, SubscriptionStatus::ENDED, true ) ) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'This subscription has already been canceled.',
							'stripe'
						),
					),
					400
				);
			}

			if (
				'at_period_end' === $schedule &&
				true === $subscription->cancel_at_period_end
			) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'This subscription is already set to cancel at the end of the current billing period.',
							'stripe'
						),
					),
					400
				);
			}

			$subscription = API\Subscriptions\cancel(
				$subscription_id,
				$schedule,
				$api_request_args
			);

			$at_period_end = 'canceled' !== $subscription->status;

			return new WP_REST_Response(
				array(
					'id'                   => $subscription->id,
					'status'               => $subscription->status,
					'cancel_at_period_end' => $at_period_end,
					'message'              => $at_period_end
						? __(
							'The subscription will be canceled at the end of the current billing period.',
							'stripe'
						)
						: __(
							'The subscription has been canceled.',
							'stripe'
						),
				)
			);
		} catch ( Exception $e ) {
			return new WP_REST_Response(
				array(
					'message' => $e->getMessage(),
				),
				400
			);
		}
	}

	/**
	 * Returns when a cancellation takes effect, from the "Cancel Subscriptions"
	 * schedule setting.
	 *
	 * @since 4.17.8
	 *
	 * @return string `at_period_end` (the default) or `immediately`.
	 */
	public static function get_cancel_schedule() {
		$schedule = simpay_get_setting(
			'cancel_subscription_schedule',
			'at_period_end'
		);

		return 'immediately' === $schedule ? 'immediately' : 'at_period_end';
	}

	/**
	 * Returns the arguments shared by the subscription management routes.
	 *
	 * @since 4.17.9
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_route_args() {
		return array(
			'subscription_id' => SchemaUtils::get_subscription_id_schema(),
			// The Subscriptions page lists both payment modes, so a row can
			// belong to the mode the site is not currently in.
			'livemode'        => array(
				'description' => __(
					'Payment mode the Subscription belongs to. Defaults to the current payment mode.',
					'stripe'
				),
				'type'        => 'boolean',
				'required'    => false,
			),
		);
	}

	/**
	 * Returns the API request arguments for the Subscription's payment mode.
	 *
	 * Uses the request's `livemode` when it is sent, so a Subscription can be
	 * managed from the Subscriptions page whichever mode the site is in.
	 * Otherwise the current payment mode's key is used. Either way the key
	 * goes through the `simpay_stripe_api_secret_key` filter, which is where
	 * some sites keep their keys.
	 *
	 * @since 4.17.8
	 * @since 4.17.9 Public and static, so the Pro pause routes can use it.
	 *
	 * @param \WP_REST_Request $request The route request.
	 * @throws \Exception If there is no secret key for the payment mode.
	 * @return array<string, string>
	 */
	public static function get_api_request_args( $request ) {
		$livemode = $request->get_param( 'livemode' );

		// Already validated and sanitized as a boolean by the route's schema.
		$is_live = null === $livemode || ! is_scalar( $livemode )
			? null
			: rest_sanitize_boolean( (string) $livemode );

		$api_key = trim( (string) simpay_get_secret_key( $is_live ) );

		// Without this the Stripe SDK's own error names its PHP constants.
		if ( '' === $api_key ) {
			throw new Exception(
				false === $is_live || ( null === $is_live && simpay_is_test_mode() )
					? __( 'No test mode Stripe secret key is set. Connect Stripe in test mode to manage this subscription.', 'stripe' )
					: __( 'No live mode Stripe secret key is set. Connect Stripe in live mode to manage this subscription.', 'stripe' )
			);
		}

		return array(
			'api_key' => $api_key,
		);
	}
}
