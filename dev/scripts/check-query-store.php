<?php
/**
 * Moves the site's orders to one store for check-query: WooCommerce refuses to change the authoritative table while
 * orders are out of sync, so it syncs first. Arguments: hpos yes|no, sync yes|no.
 *
 * @package YayMatik
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

$sync_option  = DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION;
$hpos_option  = 'woocommerce_custom_orders_table_enabled';
$synchronizer = wc_get_container()->get( DataSynchronizer::class );
$synchronizer->create_database_tables();
update_option( $sync_option, 'yes' );
for ( $i = 0; $i < 200; $i++ ) {
    $batch = $synchronizer->get_current_orders_pending_sync_count() > 0 ? $synchronizer->get_next_batch_to_process( 100 ) : [];
    if ( ! $batch ) {
        break;
    }
    $synchronizer->process_batch( $batch );
}
update_option( $hpos_option, (string) $args[0] );
update_option( $sync_option, (string) $args[1] );
echo 'hpos=', get_option( $hpos_option ), ' sync=', get_option( $sync_option ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
