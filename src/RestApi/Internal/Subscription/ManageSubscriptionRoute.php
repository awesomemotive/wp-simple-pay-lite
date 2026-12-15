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
 * Registers admin-only routes to pause and resume payment collection for
 * a Stripe Subscription without canceling it, and to cancel it. Used by the
 * Pause, Resume and Cancel actions on the Subscriptions admin page.
 *
 * @since 4.17.8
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
	 * Registers the `POST /wpsp/__internal__/subscription/pause`,
	 * `POST /wpsp/__internal__/subscription/resume` and
	 * `POST /wpsp/__internal__/subscription/cancel` routes.
	 *
	 * @since 4.17.8
	 *
	 * @return void
	 */
	public function register_route() {
		$args = array(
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

		register_rest_route(
			$this->namespace,
			'subscription/pause',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'pause_subscription' ),
					'permission_callback' => array( $this, 'can_pause_subscription' ),
					'args'                => $args,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'subscription/resume',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'resume_subscription' ),
					'permission_callback' => array( $this, 'can_pause_subscription' ),
					'args'                => $args,
				),
			)
		);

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
	 * Determines if the current user can pause or resume a Subscription.
	 *
	 * Pausing payment collection needs the Plus plan or higher: below that
	 * the admin only shows the upgrade modal, and the routes refuse the
	 * request.
	 *
	 * @since {next}
	 *
	 * @return bool|\WP_Error
	 */
	public function can_pause_subscription() {
		if ( false === $this->can_manage_subscription() ) {
			return false;
		}

		if ( false === SubscriptionStatus::is_pause_available() ) {
			return new \WP_Error(
				'simpay_pause_requires_upgrade',
				__( 'Pausing subscriptions requires WP Simple Pay Pro on the Plus plan or higher.', 'stripe' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Pauses payment collection for a Subscription.
	 *
	 * @since 4.17.8
	 *
	 * @param \WP_REST_Request $request The pause subscription request.
	 * @return \WP_REST_Response
	 */
	public function pause_subscription( $request ) {
		/** @var string $subscription_id */
		$subscription_id = $request->get_param( 'subscription_id' );

		try {
			$api_request_args = $this->get_api_request_args( $request );

			$subscription = API\Subscriptions\retrieve(
				$subscription_id,
				$api_request_args
			);

			if ( 'canceled' === $subscription->status ) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'A canceled subscription cannot be paused.',
							'stripe'
						),
					),
					400
				);
			}

			if ( null !== $subscription->pause_collection ) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'Payment collection for this subscription is already paused.',
							'stripe'
						),
					),
					400
				);
			}

			// Pass the Subscription retrieved above so `pause()` does not
			// repeat the same request just to re-check its status.
			$subscription = API\Subscriptions\pause(
				$subscription_id,
				'void',
				$api_request_args,
				$subscription
			);

			return new WP_REST_Response(
				array(
					'id'               => $subscription->id,
					'status'           => $subscription->status,
					'pause_collection' => $subscription->pause_collection,
					'message'          => __(
						'Payment collection for this subscription has been paused. No invoices will be generated until it is resumed.',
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
	 * Resumes payment collection for a paused Subscription.
	 *
	 * @since 4.17.8
	 *
	 * @param \WP_REST_Request $request The resume subscription request.
	 * @return \WP_REST_Response
	 */
	public function resume_subscription( $request ) {
		/** @var string $subscription_id */
		$subscription_id = $request->get_param( 'subscription_id' );

		try {
			$api_request_args = $this->get_api_request_args( $request );

			$subscription = API\Subscriptions\retrieve(
				$subscription_id,
				$api_request_args
			);

			if ( 'canceled' === $subscription->status ) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'A canceled subscription cannot be resumed.',
							'stripe'
						),
					),
					400
				);
			}

			if ( null === $subscription->pause_collection ) {
				return new WP_REST_Response(
					array(
						'message' => __(
							'Payment collection for this subscription is not paused.',
							'stripe'
						),
					),
					400
				);
			}

			$subscription = API\Subscriptions\resume(
				$subscription_id,
				$api_request_args
			);

			return new WP_REST_Response(
				array(
					'id'               => $subscription->id,
					'status'           => $subscription->status,
					'pause_collection' => $subscription->pause_collection,
					'message'          => __(
						'Payment collection for this subscription has been resumed.',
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
			$api_request_args = $this->get_api_request_args( $request );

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
	 * Returns the API request arguments for the Subscription's payment mode.
	 *
	 * Uses the request's `livemode` when it is sent, so a Subscription can be
	 * managed from the Subscriptions page whichever mode the site is in.
	 * Otherwise the current payment mode's key is used. Either way the key
	 * goes through the `simpay_stripe_api_secret_key` filter, which is where
	 * some sites keep their keys.
	 *
	 * @since 4.17.8
	 *
	 * @param \WP_REST_Request $request The route request.
	 * @throws \Exception If there is no secret key for the payment mode.
	 * @return array<string, string>
	 */
	private function get_api_request_args( $request ) {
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
