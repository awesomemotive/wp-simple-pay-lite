<?php
/**
 * Admin: "Subscriptions" list view
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.4
 *
 * @var \SimplePay\Core\Admin\ListTable\SubscriptionsListTable $list_table
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div class="wrap">
	<h1 class="wp-heading-inline">
		<?php esc_html_e( 'Subscriptions', 'stripe' ); ?>
	</h1>

	<?php
	// Describes the mode being viewed, which is not necessarily the global
	// setting -- the mode filter can show the other one.
	if ( ! $list_table->is_viewing_livemode() ) :
		?>
		<span class="simpay-txn-test-badge"><?php esc_html_e( 'Test Mode', 'stripe' ); ?></span>
	<?php endif; ?>

	<hr class="wp-header-end">

	<?php $pause_notice = SimplePay\Core\AdminPage\SubscriptionsPage::get_pause_notice(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>

	<?php if ( '' !== $pause_notice ) : ?>
		<div class="notice notice-success inline simpay-subscription-pause-success">
			<p><?php echo esc_html( $pause_notice ); ?></p>
		</div>
	<?php endif; ?>

	<div class="notice notice-error inline simpay-subscription-pause-error" role="alert" hidden>
		<p></p>
	</div>

	<form method="get">
		<input type="hidden" name="post_type" value="simple-pay" />
		<input type="hidden" name="page" value="simpay-subscriptions" />

		<?php if ( ! empty( $_GET['sub_status'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>
			<input type="hidden" name="sub_status" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['sub_status'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>" />
		<?php endif; ?>

		<?php if ( ! empty( $_GET['orderby'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>
			<input type="hidden" name="orderby" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>" />
		<?php endif; ?>

		<?php if ( ! empty( $_GET['order'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>
			<input type="hidden" name="order" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter. ?>" />
		<?php endif; ?>

		<?php $list_table->views(); ?>
		<?php $list_table->search_box( __( 'Search Subscriptions', 'stripe' ), 'simpay-sub-search' ); ?>
		<?php $list_table->display(); ?>
	</form>
</div>
