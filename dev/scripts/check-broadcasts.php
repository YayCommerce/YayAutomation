<?php
/**
 * Broadcasts (wp-cli), through REST as the app calls it. check-broadcasts.sh runs it. Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

use YayMatik\Pro\Workflow\Core\Broadcasts\Broadcasts;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev check on a wp-env site.

global $wpdb;
wp_set_current_user( 1 );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
if ( ! class_exists( Broadcasts::class ) || ! isset( rest_get_server()->get_routes()['/yaymatik/v1/broadcasts'] ) ) {
    $ok( false, 'broadcasts need YayMatik Pro with a license' );
    exit( 1 );
}
$rest   = function ( string $method, string $route, ?array $body = null ) {
    $request = new WP_REST_Request( $method, '/yaymatik/v1/' . $route );
    if ( 'GET' === $method ) {
        $request->set_query_params( (array) $body );
    } elseif ( null !== $body ) {
        $request->set_header( 'content-type', 'application/json' );
        $request->set_body( (string) wp_json_encode( (object) $body ) );
    }
    $response = rest_do_request( $request );
    $response->set_data( json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
    return $response;
};
$token  = 'check-broadcast-' . wp_rand();
$emails = [
    'ok'    => "{$token}.ok@example.test",
    'fail'  => "{$token}.fail@example.test",
    'unsub' => "{$token}.unsub@example.test",
];
// No mail leaves the site; the "fail" address is refused as a mail server would.
$mail       = fn( $sent, array $atts ) => false === strpos( implode( ',', (array) $atts['to'] ), $token . '.fail' );
add_filter( 'pre_wp_mail', $mail, 10, 2 );
$orders     = [];
$segment    = 0;
$broadcasts = [];
try {
    foreach ( $emails as $email ) {
        $wc_order = wc_create_order();
        $wc_order->set_billing_email( $email );
        $wc_order->set_total( '10.00' );
        $wc_order->set_status( 'processing' );
        $wc_order->save();
        $orders[] = $wc_order->get_id();
    }
    $wpdb->insert(
        Schema::table( Schema::UNSUBSCRIBES ),
        [
            'email'      => $emails['unsub'],
            'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
        ]
    );
    $segment  = SegmentStore::create(
        'check-broadcasts (temporary)',
        [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => 'customer.email',
                    'operator'  => 'starts_with',
                    'value'     => $token,
                    'valueType' => 'value',
                ],
            ],
        ],
        ''
    );
    $triggers = WorkflowStore::active_trigger_ids();
    $email    = [
        'subject'   => 'Check broadcast for {{ customer.email }}',
        'preheader' => 'Preview $5',
        'heading'   => '',
        'message'   => '<p>Hello</p>',
    ];

    $created      = $rest(
        'POST',
        'broadcasts',
        [
            'segmentId' => $segment,
            'email'     => $email,
        ]
    );
    $broadcast_id = (int) ( $created->get_data()['id'] ?? 0 );
    $workflow     = $broadcast_id ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT workflow_id FROM %i WHERE id = %d', Schema::table( Schema::BROADCASTS ), $broadcast_id ) ) : 0;
    $broadcasts[] = $broadcast_id;
    $ok( 200 === $created->get_status() && 'draft' === $created->get_data()['status'] && $workflow > 0, 'create: a draft with its own workflow' );
    $listed = array_column( (array) $rest( 'GET', 'workflows' )->get_data(), 'id' );
    $ok( ! in_array( (string) $workflow, $listed, true ), 'the hidden workflow is not in the workflow list' );
    $ok( 404 === $rest( 'GET', "workflows/{$workflow}" )->get_status() && 404 === $rest( 'POST', "workflows/{$workflow}/activate" )->get_status(), 'the workflow routes answer 404 for it' );

    $audience = $rest( 'GET', 'broadcasts/audience', [ 'segment' => $segment ] )->get_data();
    $ok( 3 === ( $audience['total'] ?? null ) && 1 === ( $audience['unsubscribed'] ?? null ), 'audience: 3 in the segment, 1 unsubscribed' );

    $previewed = $rest(
        'POST',
        'broadcasts/preview',
        [
            'segmentId' => $segment,
            'email'     => $email,
        ]
    )->get_data();
    $ok( false === ( $previewed['sample'] ?? null ) && false !== strpos( (string) ( $previewed['subject'] ?? '' ), $token ) && false !== strpos( (string) ( $previewed['html'] ?? '' ), 'Preview $5' ), 'preview: the first customer\'s data, with the preview text in the body' );

    $later = $rest( 'POST', "broadcasts/{$broadcast_id}/send", [ 'sendAt' => wp_date( 'Y-m-d H:i', time() + DAY_IN_SECONDS ) ] );
    $ok( 'scheduled' === ( $later->get_data()['status'] ?? '' ) && as_has_scheduled_action( Broadcasts::SEND_HOOK, [ $broadcast_id ], 'yaymatik' ), 'schedule: scheduled, with its job' );
    $saved = $rest(
        'PUT',
        "broadcasts/{$broadcast_id}",
        [
            'segmentId' => $segment,
            'email'     => $email,
        ]
    );
    $ok( 'draft' === ( $saved->get_data()['status'] ?? '' ) && ! as_has_scheduled_action( Broadcasts::SEND_HOOK, [ $broadcast_id ], 'yaymatik' ), 'save: back to a draft, its job gone' );
    $ok( 400 === $rest( 'POST', "broadcasts/{$broadcast_id}/send", [ 'sendAt' => wp_date( 'Y-m-d H:i', time() - HOUR_IN_SECONDS ) ] )->get_status(), 'schedule in the past: refused' );

    $now    = $rest( 'POST', "broadcasts/{$broadcast_id}/send" );
    $run_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT run_id FROM %i WHERE id = %d', Schema::table( Schema::BROADCASTS ), $broadcast_id ) );
    $ok( 'sending' === ( $now->get_data()['status'] ?? '' ) && $run_id > 0, 'send now: sending, with its run' );
    $ok( 409 === $rest( 'PUT', "broadcasts/{$broadcast_id}", [ 'segmentId' => $segment ] )->get_status() && 409 === $rest( 'POST', "broadcasts/{$broadcast_id}/send" )->get_status(), 'lock: no change and no second send once sending' );
    $ok( 409 === $rest( 'DELETE', "broadcasts/{$broadcast_id}" )->get_status(), 'delete while sending: refused' );
    $ok( WorkflowStore::active_trigger_ids() === $triggers, 'the active trigger list is unchanged' );
    $ok( ! in_array( (string) $workflow, array_column( (array) $rest( 'GET', 'workflows' )->get_data(), 'id' ), true ), 'the active hidden workflow is still not listed' );

    for ( $i = 0; $i < 50; $i++ ) {
        if ( ! in_array( RunStore::find( $run_id )['status'] ?? '', [ 'queued', 'running' ], true ) ) {
            break;
        }
        Runtime::worker()->run( $run_id );
    }
    $detail = $rest( 'GET', "broadcasts/{$broadcast_id}" )->get_data();
    $report = $detail['report'] ?? [];
    $ok( 'sent' === ( $detail['status'] ?? '' ), 'the run ended: sent' );
    $ok( 3 === ( $report['total'] ?? null ) && 1 === ( $report['sent'] ?? null ) && 1 === ( $report['failed'] ?? null ) && 1 === ( $report['skipped'] ?? null ), 'report: 3 in the segment, 1 sent, 1 failed (the run went on), 1 unsubscribed skipped ' . wp_json_encode( array_diff_key( $report, [ 'failures' => 1 ] ) ) );
    $ok( array_column( $report['failures'] ?? [], 'email' ) === [ $emails['fail'] ], 'report: the failed address is listed' );
    $listed = array_values( array_filter( (array) $rest( 'GET', 'segments' )->get_data(), fn( array $row ) => $segment === $row['id'] ) );
    $ok( 1 === ( $listed[0]['broadcasts'] ?? null ), 'segments: used by 1 broadcast' );

    $copy         = $rest( 'POST', "broadcasts/{$broadcast_id}/copy" )->get_data();
    $broadcasts[] = (int) ( $copy['id'] ?? 0 );
    $ok( 'draft' === ( $copy['status'] ?? '' ) && ( $copy['email']['subject'] ?? '' ) === $email['subject'], 'copy: a new draft with the same email' );

    $deleted = $rest( 'DELETE', "broadcasts/{$broadcast_id}" );
    $ok( 200 === $deleted->get_status() && ! WorkflowStore::find( $workflow, true ) && ! RunStore::find( $run_id ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', Schema::table( Schema::RUN_STEPS ), $run_id ) ), 'delete: the broadcast, its workflow, its run and its steps go' );
} catch ( Throwable $e ) {
    $ok( false, 'a step threw: ' . $e->getMessage() );
} finally {
    remove_filter( 'pre_wp_mail', $mail );
    foreach ( array_filter( $broadcasts ) as $broadcast ) {
        Broadcasts::delete( $broadcast );
    }
    if ( $segment ) {
        SegmentStore::delete( $segment );
    }
    foreach ( $orders as $order_id ) {
        $made = wc_get_order( $order_id );
        if ( $made ) {
            $made->delete( true );
        }
    }
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', Schema::table( Schema::UNSUBSCRIBES ), $wpdb->esc_like( $token ) . '%' ) );
}
exit( $fails > 0 ? 1 : 0 );
