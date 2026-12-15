<?php
/**
 * Subscriptions: BerlinDB database table
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.4
 */

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:disable PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore

namespace SimplePay\Core\Subscription\Database;

use SimplePay\Core\Database\TableUpgradeTrait;
use SimplePay\Vendor\BerlinDB\Database\Table as BerlinDBTable;

/**
 * Table class.
 *
 * @since 4.17.4
 */
class Table extends BerlinDBTable {

	use TableUpgradeTrait;

	/**
	 * {@inheritdoc}
	 *
	 * @var string
	 */
	protected $prefix = 'wpsp';

	/**
	 * {@inheritdoc}
	 *
	 * @var string
	 */
	protected $name = 'subscriptions';

	/**
	 * {@inheritdoc}
	 *
	 * @var int
	 */
	protected $version = 202612020002;

	/**
	 * {@inheritdoc}
	 *
	 * @var string
	 */
	protected $schema = __NAMESPACE__ . '\\Schema';

	/**
	 * {@inheritdoc}
	 *
	 * @var array<string, int>
	 */
	protected $upgrades = array( // @phpstan-ignore-line
		'202608180002' => 202608180002,
		'202610160002' => 202610160002,
		'202612020002' => 202612020002,
	);

	/**
	 * {@inheritdoc}
	 *
	 * @return void
	 */
	protected function set_schema() {
		$this->schema = '
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			_object_id varchar(255) DEFAULT NULL,
			customer_id varchar(255) DEFAULT NULL,
			stripe_account_id varchar(255) DEFAULT NULL,
			email varchar(255) DEFAULT NULL,
			livemode tinyint(1) NOT NULL DEFAULT 0,
			status varchar(50) NOT NULL,
			amount bigint(20) NOT NULL DEFAULT 0,
			currency varchar(3) NOT NULL,
			billing_interval varchar(20) DEFAULT NULL,
			interval_count int(11) NOT NULL DEFAULT 1,
			current_period_end datetime DEFAULT NULL,
			cancel_at_period_end tinyint(1) NOT NULL DEFAULT 0,
			canceled_at datetime DEFAULT NULL,
			trial_end datetime DEFAULT NULL,
			collection_paused tinyint(1) NOT NULL DEFAULT 0,
			paused_at datetime DEFAULT NULL,
			application_fee tinyint(1) NOT NULL DEFAULT false,
			date_created datetime NOT NULL DEFAULT CURRENT_TIMESTAMP(),
			date_modified datetime NOT NULL DEFAULT CURRENT_TIMESTAMP(),
			uuid varchar(100) NOT NULL,

			PRIMARY KEY (id),
			KEY form_id (form_id),
			KEY object_id (_object_id),
			KEY customer_id (customer_id),
			KEY stripe_account_id (stripe_account_id),
			KEY email (email),
			KEY status (status(50)),
			KEY collection_paused (collection_paused),
			KEY date_created (date_created)
			';
	}

	/**
	 * Upgrade to version 202608180002.
	 *  - Add a `stripe_account_id` column so records can be scoped to the
	 *    connected Stripe account (#3533).
	 *
	 * @since 4.17.4
	 *
	 * @return bool
	 */
	protected function __202608180002() {
		return (
			$this->add_column_if_missing(
				'stripe_account_id',
				'varchar(255) DEFAULT NULL AFTER `customer_id`'
			) &&
			$this->add_index_if_missing( 'stripe_account_id', '(`stripe_account_id`)' )
		);
	}

	/**
	 * Upgrade to version 202610160002.
	 *  - Repair sites where the 202608180002 upgrade was recorded as done even
	 *    though its ALTER failed, leaving no `stripe_account_id` column (#3582).
	 *
	 * @since 4.17.6
	 *
	 * @return bool
	 */
	protected function __202610160002() {
		return $this->__202608180002();
	}

	/**
	 * Upgrade to version 202612020002.
	 *  - Add a `collection_paused` column, so subscriptions whose payment
	 *    collection is paused can be listed and filtered without asking
	 *    Stripe. Their Stripe status stays `active` (#3498).
	 *  - Add a `paused_at` column for when the pause started.
	 *
	 * @since 4.17.8
	 *
	 * @return bool
	 */
	protected function __202612020002() {
		return (
			$this->add_column_if_missing(
				'collection_paused',
				'tinyint(1) NOT NULL DEFAULT 0 AFTER `trial_end`'
			) &&
			$this->add_column_if_missing(
				'paused_at',
				'datetime DEFAULT NULL AFTER `collection_paused`'
			) &&
			$this->add_index_if_missing( 'collection_paused', '(`collection_paused`)' )
		);
	}
}
