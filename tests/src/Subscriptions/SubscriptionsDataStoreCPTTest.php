<?php
/**
 * Subscriptions data store CPT test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Subscriptions
 */

namespace Pronamic\WordPress\Pay\Subscriptions;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Subscriptions data store CPT test.
 *
 * Every data store instance has its own subscription objects, so two instances
 * are used to simulate two concurrent requests.
 *
 * @link https://github.com/pronamic/wp-pay-core/issues/257
 */
class SubscriptionsDataStoreCPTTest extends TestCase {
	/**
	 * Create subscription.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	private function create_subscription( $status ) {
		$subscription = new Subscription();

		$subscription->set_status( $status );

		( new SubscriptionsDataStoreCPT() )->save( $subscription );

		return (int) $subscription->get_id();
	}

	/**
	 * Assert that the status is stored in the post meta, post status and JSON.
	 *
	 * @param string $status      Expected status.
	 * @param string $post_status Expected post status.
	 * @param int    $id          Subscription ID.
	 * @return void
	 */
	private function assert_stored_status( $status, $post_status, $id ) {
		\clean_post_cache( $id );

		$post = \get_post( $id );

		$this->assertSame( $status, \get_post_meta( $id, '_pronamic_subscription_status', true ) );
		$this->assertSame( $post_status, $post->post_status );
		$this->assertSame( $status, \json_decode( $post->post_content )->status );
	}

	/**
	 * Test that saving a stale subscription does not revert the status.
	 *
	 * @dataProvider stale_status_provider
	 * @param string $stale_status  Status in the stale subscription.
	 * @param string $actual_status Status saved by the other request.
	 * @param string $post_status   Expected post status.
	 * @return void
	 */
	public function test_stale_status_is_not_saved( $stale_status, $actual_status, $post_status ) {
		$id = $this->create_subscription( $stale_status );

		$data_store_1 = new SubscriptionsDataStoreCPT();
		$data_store_2 = new SubscriptionsDataStoreCPT();

		$subscription_1 = $data_store_1->get_subscription( $id );
		$subscription_2 = $data_store_2->get_subscription( $id );

		$subscription_1->set_status( $actual_status );

		$data_store_1->save( $subscription_1 );

		$number_updates = \did_action( 'pronamic_subscription_status_update' );

		$subscription_2->set_meta( 'mollie_mandate_id', 'mdt_test' );

		$data_store_2->save( $subscription_2 );

		$this->assertSame( $actual_status, $subscription_2->get_status() );
		$this->assertSame( $number_updates, \did_action( 'pronamic_subscription_status_update' ) );
		$this->assert_stored_status( $actual_status, $post_status, $id );

		// Other changes of the stale subscription should be saved.
		$subscription = ( new SubscriptionsDataStoreCPT() )->get_subscription( $id );

		$this->assertSame( 'mdt_test', $subscription->get_meta( 'mollie_mandate_id' ) );
	}

	/**
	 * Stale status provider.
	 *
	 * @return array
	 */
	public static function stale_status_provider() {
		return [
			'open, activated by other request'   => [ SubscriptionStatus::OPEN, SubscriptionStatus::ACTIVE, 'subscr_active' ],
			'active, cancelled by other request' => [ SubscriptionStatus::ACTIVE, SubscriptionStatus::CANCELLED, 'subscr_cancelled' ],
		];
	}

	/**
	 * Test that a stale object cache is bypassed.
	 *
	 * @return void
	 */
	public function test_stale_object_cache() {
		global $wpdb;

		$id = $this->create_subscription( SubscriptionStatus::OPEN );

		$data_store = new SubscriptionsDataStoreCPT();

		$subscription = $data_store->get_subscription( $id );

		// Update the database without touching the object cache, like another PHP process does.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->postmeta,
			[ 'meta_value' => SubscriptionStatus::ACTIVE ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			[
				'post_id'  => $id,
				'meta_key' => '_pronamic_subscription_status',
			]
		);

		$this->assertSame( SubscriptionStatus::OPEN, \get_post_meta( $id, '_pronamic_subscription_status', true ) );

		$data_store->save( $subscription );

		$this->assertSame( SubscriptionStatus::ACTIVE, $subscription->get_status() );
		$this->assert_stored_status( SubscriptionStatus::ACTIVE, 'subscr_active', $id );
	}

	/**
	 * Test that a deliberate change back to open is saved.
	 *
	 * @return void
	 */
	public function test_deliberate_change_to_open() {
		$id = $this->create_subscription( SubscriptionStatus::ACTIVE );

		$data_store = new SubscriptionsDataStoreCPT();

		$subscription = $data_store->get_subscription( $id );

		$number_updates = \did_action( 'pronamic_subscription_status_update' );

		$subscription->set_status( SubscriptionStatus::OPEN );

		$data_store->save( $subscription );
		$data_store->save( $subscription );

		$this->assertSame( $number_updates + 1, \did_action( 'pronamic_subscription_status_update' ) );
		$this->assert_stored_status( SubscriptionStatus::OPEN, 'subscr_pending', $id );
	}

	/**
	 * Test that a status set via the public property is saved, also in succession.
	 *
	 * @return void
	 */
	public function test_status_property() {
		$subscription = new Subscription();

		$data_store = new SubscriptionsDataStoreCPT();

		$subscription->status = SubscriptionStatus::OPEN;

		$data_store->save( $subscription );

		$subscription->status = SubscriptionStatus::ACTIVE;

		$data_store->save( $subscription );

		$subscription->status = SubscriptionStatus::COMPLETED;

		$data_store->save( $subscription );

		$this->assert_stored_status( SubscriptionStatus::COMPLETED, 'subscr_completed', (int) $subscription->get_id() );
	}

	/**
	 * Test that saving again within the status update action keeps the new status.
	 *
	 * @return void
	 */
	public function test_nested_save() {
		$id = $this->create_subscription( SubscriptionStatus::OPEN );

		$data_store = new SubscriptionsDataStoreCPT();

		$subscription = $data_store->get_subscription( $id );

		$number_updates = \did_action( 'pronamic_subscription_status_update' );

		$callback = function ( $subscription ) use ( $data_store ) {
			$data_store->save( $subscription );
		};

		\add_action( 'pronamic_subscription_status_update', $callback );

		$subscription->set_status( SubscriptionStatus::ACTIVE );

		$data_store->save( $subscription );

		\remove_action( 'pronamic_subscription_status_update', $callback );

		$this->assertSame( $number_updates + 1, \did_action( 'pronamic_subscription_status_update' ) );
		$this->assert_stored_status( SubscriptionStatus::ACTIVE, 'subscr_active', $id );
	}
}
