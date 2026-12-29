<?php
/**
 * Consent on a real site (wp-cli), one mode per call. `schema`: a 1.0-shaped `unsubscribes` built by hand under a temporary
 * table prefix, then installed: rows read `email` / `unsubscribed`, the old key is gone, a second channel fits; `store`:
 * upserts on the real table; `install <store>`: while another load installs DB 14, an order email waits for a retry and
 * sends after; `page-prepare` / `page-check <state>` / `page-done`: the unsubscribe page, posted from the host by
 * check-consent.sh, while installing and after; `action <store>`: Unsubscribe customer on an account's and a guest's order;
 * `transactional <store>`: a transactional-only workflow and a marketing one on an unsubscribed and a new customer's orders,
 * Preview and Send test, and the cart trigger refused on PUT, Activate and Apply; `optin-prepare` / `optin-tracking` /
 * `optin-check`: the checkout checkbox, posted from the host; `optin-cart <store>`: opt-in mode on abandoned carts;
 * `privacy <store>`: consent in WordPress's export and erase, and the opt-in tick after a remove-all uninstall;
 * `privacy-keys <store>`: ref keys in the index, strict person keys, erase paging;
 * `privacy-text <store>`: Set variable text and rule values erased per person;
 * `privacy-loop <store>`: a loop about two people erased row by row, the person's own run whole;
 * `privacy-call <store>`: Call workflow children linked to their caller's item and erased per person.
 * Prints PASS / FAIL / INFO lines.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Consent\OptIn;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\PersonSubjects;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_CONSENT_PREFIX  = 'Check consent:';
const CHECK_CONSENT_DOMAIN  = 'check-consent.test';
const CHECK_CONSENT_SUBJECT = 'check-consent mail';

global $wpdb;
$mode   = (string) ( $args[0] ?? 'store' );
$store  = (string) ( $args[1] ?? '' );
$fails  = 0;
$ok     = function ( $pass, string $what ) use ( &$fails, $store ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $store ? "[{$store}] " : '', $what, "\n";
    $fails += $pass ? 0 : 1;
};
$email  = fn( string $who ) => "{$who}@" . CHECK_CONSENT_DOMAIN;
$unsubs = Schema::table( Schema::UNSUBSCRIBES );
$row    = fn( string $address ) => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s AND channel = %s', $unsubs, $address, 'email' ), ARRAY_A );
// The site's version, kept aside while a call pretends to install, so a later call puts it back.
$version = (string) get_option( 'yaymatik_check_consent_version', get_option( 'yaymatik_db_version' ) );
// Another load installing DB 14: the old version saved, the install lock fresh, so this load's code meets the old schema.
$installing = function () use ( $version ) {
    update_option( 'yaymatik_check_consent_version', $version, false );
    update_option( 'yaymatik_db_version', '13' );
    update_option( 'yaymatik_db_installing', time(), false );
};
$installed  = function () use ( $version ) {
    update_option( 'yaymatik_db_version', $version );
    delete_option( 'yaymatik_db_installing' );
    delete_option( 'yaymatik_check_consent_version' );
};
/** Mails the dev log holds with the check's subject, to the address given. */
$mails = fn( string $to ) => count(
    array_filter(
        get_posts(
            [
                'post_type'   => 'yay_mail_log',
                'post_status' => 'private',
                'numberposts' => -1,
                's'           => CHECK_CONSENT_SUBJECT,
            ]
        ),
        fn( WP_Post $mail ) => false !== stripos( $mail->post_excerpt, $to )
    )
);
$node  = fn( string $id, string $kind, string $block, array $config, array $extra = [] ) => [
    'id'       => $id,
    'kind'     => $kind,
    'type'     => $kind,
    'position' => [
        'x' => 0,
        'y' => 0,
    ],
    'data'     => [
        'block'  => $block,
        'config' => $config,
    ] + $extra,
];
$edge  = fn( string $from, string $to, ?string $handle = null ) => [
    'id'           => "{$from}-{$to}",
    'source'       => $from,
    'target'       => $to,
    'sourceHandle' => $handle,
];
/** An active temporary workflow, or 0. */
$workflow = function ( string $name, array $nodes, array $edges ): int {
    $flow = WorkflowStore::create(
        CHECK_CONSENT_PREFIX . " {$name} (temporary)",
        [
            'nodes' => $nodes,
            'edges' => $edges,
        ]
    );
    return is_array( $flow ) && true === WorkflowStore::activate( (int) $flow['id'] ) ? (int) $flow['id'] : 0;
};
$pending  = function ( int $run_id ): int {
    $found = as_get_scheduled_actions(
        [
            'hook'   => ActionSchedulerQueue::HOOK,
            'args'   => [ $run_id ],
            'group'  => ActionSchedulerQueue::GROUP,
            'status' => 'pending',
        ],
        'ids'
    );
    return $found ? (int) reset( $found ) : 0;
};
/** The run's wait is up and its job runs, as Action Scheduler would. */
$due = function ( int $run_id ) use ( $wpdb, $pending ) {
    $action = $pending( $run_id );
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET wait_until = %s WHERE id = %d', RunStore::table(), gmdate( 'Y-m-d H:i:s', time() - 1 ), $run_id ) );
    if ( $action ) {
        ActionScheduler::runner()->process_action( $action );
    }
};
/** The site's settings, Cash on delivery and checkout sign-up as they are, for the cleanup to put back. */
$keep_settings = function () {
    update_option(
        'yaymatik_check_consent_restore',
        [
            'settings' => get_option( 'yaymatik_settings', [] ),
            'cod'      => get_option( 'woocommerce_cod_settings', false ),
            'signup'   => get_option( 'woocommerce_enable_signup_and_login_from_checkout', false ),
        ],
        false
    );
};
$since         = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
// Billing emails of every order the check places.
const CHECK_CONSENT_BUYERS = [ 'bea', 'cara', 'dan', 'eve', 'order', 'page', 'account', 'guest', 'ann', 'bob', 'optin-block', 'nooptin-block', 'optout', 'optacct', 'optin-classic', 'nooptin-classic', 'optin-off', 'optin-classic-off', 'optnew-block', 'optnew-classic' ];
$cleanup                   = function () use ( $wpdb, $unsubs, $since, $installed ) {
    $installed();
    // The site's settings and Cash on delivery as they were before `optin-prepare`.
    $saved = get_option( 'yaymatik_check_consent_restore' );
    if ( is_array( $saved ) ) {
        update_option( 'yaymatik_settings', $saved['settings'], true );
        false === $saved['cod'] ? delete_option( 'woocommerce_cod_settings' ) : update_option( 'woocommerce_cod_settings', $saved['cod'] );
        false === $saved['signup'] ? delete_option( 'woocommerce_enable_signup_and_login_from_checkout' ) : update_option( 'woocommerce_enable_signup_and_login_from_checkout', $saved['signup'] );
        delete_option( 'yaymatik_check_consent_restore' );
    }
    foreach ( get_posts(
        [
            'post_type'   => [ 'product', 'page' ],
            'post_status' => 'any',
            'numberposts' => -1,
            'title'       => CHECK_CONSENT_PREFIX . ' (temporary)',
        ]
    ) as $left ) {
        wp_delete_post( $left->ID, true );
    }
    $flows = array_map( 'intval', array_column( array_filter( WorkflowStore::all(), fn( array $flow ) => 0 === strpos( (string) $flow['name'], CHECK_CONSENT_PREFIX ) ), 'id' ) );
    if ( $flows ) {
        yaymatik_check_remove_runs( $since, $flows );
    }
    yaymatik_check_remove_workflows( CHECK_CONSENT_PREFIX );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', $unsubs, '%@' . $wpdb->esc_like( CHECK_CONSENT_DOMAIN ) ) );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', Schema::table( Schema::CARTS ), '%@' . $wpdb->esc_like( CHECK_CONSENT_DOMAIN ) ) );
    foreach ( wc_get_orders(
        [
            'limit'         => -1,
            'billing_email' => array_map( fn( string $who ) => "{$who}@" . CHECK_CONSENT_DOMAIN, CHECK_CONSENT_BUYERS ),
        ]
    ) as $left ) {
        $left->delete( true );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( get_users( [ 'search' => '*@' . CHECK_CONSENT_DOMAIN ] ) as $left ) {
        wp_delete_user( $left->ID );
    }
    foreach ( get_posts(
        [
            'post_type'   => 'yay_mail_log',
            'post_status' => 'private',
            'numberposts' => -1,
            'fields'      => 'ids',
            's'           => CHECK_CONSENT_SUBJECT,
        ]
    ) as $mail ) {
        wp_delete_post( $mail, true );
    }
};

try {
    switch ( $mode ) {
        case 'schema':
            // Every table under a temporary prefix: the real ones are never touched, the version option is put back after.
            $real         = $wpdb->prefix;
            $wpdb->prefix = $real . 'ckc_';
            $temp         = Schema::table( Schema::UNSUBSCRIBES );
            $drop_temp    = function () use ( $wpdb ) {
                foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yaymatik_' ) . '%' ) ) as $table ) {
                    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
                }
            };
            try {
                $drop_temp();
                $wpdb->query( "CREATE TABLE {$temp} ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, email varchar(190) NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY email (email) ) " . $wpdb->get_charset_collate() );
                $wpdb->query( $wpdb->prepare( "INSERT INTO {$temp} (email, created_at) VALUES (%s, %s), (%s, %s)", $email( 'one' ), '2025-06-01 10:00:00', $email( 'two' ), '2025-07-01 10:00:00' ) );
                update_option( 'yaymatik_db_version', '13' );
                delete_option( 'yaymatik_db_installing' );
                Schema::maybe_install();
                $ok( '21' === get_option( 'yaymatik_db_version' ), 'a 1.0-shaped table installs to 21' );
                $rows = $wpdb->get_results( "SELECT email, channel, status, source, created_at, updated_at FROM {$temp} ORDER BY id", ARRAY_A );
                $ok( 2 === count( $rows ) && [ 'email' ] === array_unique( array_column( $rows, 'channel' ) ) && [ 'unsubscribed' ] === array_unique( array_column( $rows, 'status' ) ), '1.0 rows read email / unsubscribed' );
                $ok( '2025-06-01 10:00:00' === ( $rows[0]['created_at'] ?? '' ) && null === $rows[0]['updated_at'] && '' === $rows[0]['source'], 'their date kept, no source, no update date' );
                $keys = array_unique( array_column( (array) $wpdb->get_results( "SHOW INDEX FROM {$temp}", ARRAY_A ), 'Key_name' ) );
                sort( $keys );
                $ok( [ 'PRIMARY', 'email_channel' ] === $keys, 'the old email key is gone, email_channel is there: ' . implode( ', ', $keys ) );
                $second = $wpdb->query( $wpdb->prepare( "INSERT INTO {$temp} (email, channel, status, created_at) VALUES (%s, 'sms', 'subscribed', %s)", $email( 'one' ), current_time( 'mysql', true ) ) );
                $ok( 1 === $second, 'a second channel row for the same address is stored' );
                $wpdb->suppress_errors( true );
                $twice = $wpdb->query( $wpdb->prepare( "INSERT INTO {$temp} (email, channel, created_at) VALUES (%s, 'email', %s)", $email( 'one' ), current_time( 'mysql', true ) ) );
                $wpdb->suppress_errors( false );
                $ok( false === $twice, 'a second email row for the address is refused by email_channel' );
                Schema::maybe_install();
                $ok( '21' === get_option( 'yaymatik_db_version' ) && 3 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$temp}" ), 'installing again changes nothing' );
            } finally {
                $drop_temp();
                $wpdb->prefix = $real;
                update_option( 'yaymatik_db_version', $version );
            }
            break;

        case 'store':
            $cleanup();
            $a = $email( 'store-a' );
            $b = $email( 'store-b' );
            $wpdb->insert(
                $unsubs,
                [
                    'email'      => $a,
                    'status'     => 'subscribed',
                    'source'     => 'checkout',
                    'created_at' => '2026-01-01 10:00:00',
                ]
            );
            $ok( 'subscribed' === ConsentStore::status( strtoupper( $a ) ), 'a subscribed row reads subscribed, any case' );
            $ok( ConsentStore::unsubscribe( $a, 'link' ) && 'unsubscribed' === ConsentStore::status( $a ), 'unsubscribe over a subscribed row stores the unsubscribe' );
            $first = $row( $a );
            $ok( 'link' === $first['source'] && null !== $first['updated_at'] && '2026-01-01 10:00:00' === $first['created_at'], 'it takes the source and an update date; the first date stays' );
            $wpdb->update( $unsubs, [ 'updated_at' => '2026-02-01 10:00:00' ], [ 'id' => $first['id'] ] );
            $ok( ConsentStore::unsubscribe( $a, 'workflow' ) && 'link' === $row( $a )['source'] && '2026-02-01 10:00:00' === $row( $a )['updated_at'], 'unsubscribing again keeps the source and date' );
            $ok( ConsentStore::unsubscribe( $b, 'link' ) && null === ConsentStore::status( $email( 'store-c' ) ), 'a new address is stored; one with no row reads null' );
            $ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s', $unsubs, $b ) ), 'one row per address and channel' );
            $installing();
            try {
                ConsentStore::status( $a );
                $ok( false, 'a read while installing throws' );
            } catch ( \YayMatik\Workflow\Core\Consent\ConsentUnavailable $e ) {
                $ok( true, 'a read while installing throws' );
            }
            $ok( ! ConsentStore::unsubscribe( $email( 'store-d' ), 'link' ) && null === $row( $email( 'store-d' ) ), 'a write while installing writes nothing and says so' );
            $installed();
            break;

        case 'install':
            $cleanup();
            $to    = $email( 'order' );
            $order = wc_create_order();
            $order->set_billing_email( $to );
            $order->save();
            $flow = $workflow(
                'order email',
                [
                    $node( 'trigger', 'trigger', 'order_created', [] ),
                    $node(
                        'mail',
                        'action',
                        'send_email',
                        [
                            'to'      => '{{ customer.email }}',
                            'subject' => CHECK_CONSENT_SUBJECT,
                            'message' => 'Hello',
                        ]
                    ),
                ],
                [ $edge( 'trigger', 'mail' ) ]
            );
            $ok( (bool) $flow, 'the workflow activates' );
            $installing();
            $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
            as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
            Runtime::worker()->run( $run_id );
            $run  = RunStore::find( $run_id );
            $step = RunStepStore::find( $run_id, 'mail', 0 );
            $ok( 'waiting' === $run['status'] && 'waiting' === ( $step['status'] ?? '' ) && 'Couldn’t check the customer’s email consent.' === $step['error'], 'while installing, the email waits with the consent error' );
            $ok( abs( strtotime( $run['wait_until'] . ' UTC' ) - ( time() + 120 ) ) <= 10 && $pending( $run_id ), 'a job about two minutes away' );
            $ok( 0 === $mails( $to ), 'nothing sent' );
            $installed();
            $due( $run_id );
            $step = RunStepStore::find( $run_id, 'mail', 0 );
            $ok( 'completed' === RunStore::find( $run_id )['status'] && 2 === (int) $step['attempt'], 'after the install the retry runs: completed, attempt 2' );
            $ok( 1 === $mails( $to ), 'one mail' );
            break;

        case 'action':
            $cleanup();
            $user  = wp_insert_user(
                [
                    'user_login' => 'check-consent-account',
                    'user_email' => $email( 'account' ),
                    'user_pass'  => wp_generate_password(),
                    'role'       => 'customer',
                ]
            );
            $flow  = $workflow(
                'unsubscribe action',
                [
                    $node( 'trigger', 'trigger', 'order_created', [] ),
                    $node( 'unsub', 'action', 'unsubscribe_customer', [] ),
                ],
                [ $edge( 'trigger', 'unsub' ) ]
            );
            $start = function ( int $customer, string $who ) use ( $flow, $email ) {
                $order = wc_create_order( [ 'customer_id' => $customer ] );
                $order->set_billing_email( strtoupper( $email( $who ) ) );
                $order->save();
                $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
                as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
                Runtime::worker()->run( $run_id );
                return RunStepStore::find( $run_id, 'unsub', 0 );
            };
            $ok( $flow && ! is_wp_error( $user ), 'the workflow activates; an account' );
            foreach ( [
                'account' => (int) $user,
                'guest'   => 0,
            ] as $who => $customer ) {
                $first  = $start( $customer, $who );
                $second = $start( $customer, $who );
                $stored = $row( $email( $who ) );
                $ok( 'completed' === ( $first['status'] ?? '' ) && true === ( $first['output']['changed'] ?? null ), "{$who}: the action unsubscribes the billing email (changed)" );
                $ok( $stored && 'unsubscribed' === $stored['status'] && 'workflow' === $stored['source'], "{$who}: stored unsubscribed, source workflow" );
                $ok( 'completed' === ( $second['status'] ?? '' ) && false === ( $second['output']['changed'] ?? null ), "{$who}: a second time changes nothing" );
            }
            break;

        case 'transactional':
            $cleanup();
            wp_set_current_user( 1 );
            $sent = [];
            add_filter(
                'wp_mail',
                function ( array $atts ) use ( &$sent ) {
                    if ( false !== strpos( (string) $atts['subject'], CHECK_CONSENT_SUBJECT ) ) {
                        $sent[] = $atts;
                    }
                    return $atts;
                }
            );
            $rest  = function ( string $method, string $path, array $body = [] ) {
                $request = new WP_REST_Request( $method, '/yaymatik/v1' . $path );
                $request->set_header( 'content-type', 'application/json' );
                $request->set_body( (string) wp_json_encode( $body ) );
                return rest_do_request( $request );
            };
            $mail  = $node(
                'mail',
                'action',
                'send_email',
                [
                    'to'      => '{{ customer.email }}',
                    'subject' => CHECK_CONSENT_SUBJECT,
                    'heading' => '',
                    'message' => 'Hello',
                ]
            );
            $graph = fn( string $trigger ) => [
                'nodes' => [ $node( 'trigger', 'trigger', $trigger, [] ), $mail ],
                'edges' => [ $edge( 'trigger', 'mail' ) ],
            ];
            $tx    = $workflow( 'transactional', $graph( 'order_created' )['nodes'], $graph( 'order_created' )['edges'] );
            $mk    = $workflow( 'marketing', $graph( 'order_created' )['nodes'], $graph( 'order_created' )['edges'] );
            $on    = $rest( 'PUT', "/workflows/{$tx}", [ 'settings' => [ 'transactional' => true ] ] );
            $ok( $tx && $mk && 200 === $on->get_status() && true === $on->get_data()['settings']['transactional'], 'PUT turns Transactional emails only on' );
            // Ann unsubscribed; Bob has no record. Each orders once; both workflows run on each order.
            ConsentStore::unsubscribe( $email( 'ann' ), 'link' );
            foreach ( [ 'ann', 'bob' ] as $who ) {
                $order = wc_create_order();
                $order->set_billing_email( $email( $who ) );
                $order->save();
                foreach ( [
                    'transactional' => $tx,
                    'marketing'     => $mk,
                ] as $kind => $flow ) {
                    $sent   = [];
                    $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
                    as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
                    Runtime::worker()->run( $run_id );
                    $step    = RunStepStore::find( $run_id, 'mail', 0 );
                    $headers = implode( "\n", (array) ( $sent[0]['headers'] ?? [] ) );
                    $linked  = false !== strpos( (string) ( $sent[0]['message'] ?? '' ), 'yaymatik_token' ) && false !== stripos( $headers, 'List-Unsubscribe:' );
                    if ( 'transactional' === $kind ) {
                        $ok( 'completed' === ( $step['status'] ?? '' ) && 1 === count( $sent ) && $email( $who ) === $sent[0]['to'], "{$who}: the transactional workflow emails them" );
                        $ok( $sent && false === strpos( (string) $sent[0]['message'], 'Unsubscribe' ) && false === stripos( $headers, 'List-Unsubscribe' ), "{$who}: with no unsubscribe link or header" );
                    } elseif ( 'ann' === $who ) {
                        $ok( 'skipped' === ( $step['status'] ?? '' ) && 'The customer unsubscribed from these emails.' === $step['error'] && ! $sent, 'ann: the marketing workflow skips her' );
                    } else {
                        $ok( 'completed' === ( $step['status'] ?? '' ) && 1 === count( $sent ) && $linked, 'bob: the marketing workflow emails him with the link and header' );
                    }
                }
            }
            $preview = fn( int $flow ) => (string) ( $rest(
                'POST',
                "/workflows/{$flow}/preview",
                [
                    'nodeId' => 'mail',
                    'config' => $mail['data']['config'],
                ]
            )->get_data()['html'] ?? '' );
            $ok( false === strpos( $preview( $tx ), 'Unsubscribe' ) && false !== strpos( $preview( $mk ), 'Unsubscribe' ), 'Preview: no link for the transactional workflow, the link for the other' );
            $sent    = [];
            $rest(
                'POST',
                "/workflows/{$tx}/send-test",
                [
                    'nodeId' => 'mail',
                    'config' => $mail['data']['config'],
                ]
            );
            $ok( 1 === count( $sent ) && false === strpos( (string) $sent[0]['message'], 'Unsubscribe' ), 'Send test matches: no link' );

            // Cart triggers: refused on PUT, Activate and Apply.
            $cart    = WorkflowStore::create( CHECK_CONSENT_PREFIX . ' cart (temporary)', $graph( 'cart_abandoned' ) );
            $refused = $rest( 'PUT', "/workflows/{$cart['id']}", [ 'settings' => [ 'transactional' => true ] ] );
            $ok( 400 === $refused->get_status() && 'yaymatik_transactional_cart' === $refused->get_data()['code'] && false === WorkflowStore::find( (int) $cart['id'] )['settings']['transactional'], 'PUT on a cart workflow: 400, not saved' );
            $never = WorkflowStore::create( CHECK_CONSENT_PREFIX . ' never on (temporary)', $graph( 'order_created' ) );
            $rest( 'PUT', "/workflows/{$never['id']}", [ 'settings' => [ 'transactional' => true ] ] );
            $rest( 'PUT', "/workflows/{$never['id']}", [ 'graph' => $graph( 'cart_abandoned' ) ] );
            $activate = $rest( 'POST', "/workflows/{$never['id']}/activate" );
            $ok( 400 === $activate->get_status() && in_array( 'transactional_cart', array_column( $activate->get_data()['data']['errors'] ?? [], 'code' ), true ), 'Activate refuses a transactional workflow moved to a cart trigger' );
            $rest( 'PUT', "/workflows/{$tx}", [ 'graph' => $graph( 'cart_abandoned' ) ] );
            $apply = $rest( 'POST', "/workflows/{$tx}/apply" );
            $ok( 400 === $apply->get_status() && in_array( 'transactional_cart', array_column( $apply->get_data()['data']['errors'] ?? [], 'code' ), true ), 'Apply refuses a draft that moves it to a cart trigger' );
            $ok( 'order_created' === WorkflowStore::find( $tx )['graph']['nodes'][0]['data']['block'], 'the live graph stays on Order created' );
            break;

        case 'privacy':
            // Ann unsubscribed, Bob opted in: WordPress's exporter and eraser, as Tools › Export / Erase Personal Data calls them.
            $cleanup();
            ConsentStore::unsubscribe( $email( 'ann' ), 'link' );
            ConsentStore::subscribe( $email( 'bob' ), 'checkout', true );
            $exporter = apply_filters( 'wp_privacy_personal_data_exporters', [] )['yaymatik']['callback'] ?? null;
            $eraser   = apply_filters( 'wp_privacy_personal_data_erasers', [] )['yaymatik']['callback'] ?? null;
            $ok( is_callable( $exporter ) && is_callable( $eraser ), 'WordPress lists the exporter and the eraser' );
            $status_of = function ( string $who ) use ( $exporter, $email ): array {
                $items = array_values( array_filter( $exporter( strtoupper( $email( $who ) ), 1 )['data'], fn( array $item ) => 'yaymatik-consent' === $item['group_id'] ) );
                return array_map( fn( array $item ) => array_column( $item['data'], 'value', 'name' )['Status'] ?? '', $items );
            };
            $ok( [ 'Unsubscribed' ] === $status_of( 'ann' ), 'ann: export lists her unsubscribe' );
            $ok( [ 'Opted in to marketing emails' ] === $status_of( 'bob' ), 'bob: export lists his opt-in' );
            $ann = $eraser( $email( 'ann' ), 1 );
            $bob = $eraser( $email( 'bob' ), 1 );
            $ok( $ann['items_retained'] && in_array( 'The unsubscribe record is kept so this address gets no more workflow emails.', $ann['messages'], true ) && 'unsubscribed' === ( $row( $email( 'ann' ) )['status'] ?? '' ), 'ann: erase keeps her unsubscribe, retained, with the message' );
            $ok( $bob['items_removed'] && ! $bob['items_retained'] && null === $row( $email( 'bob' ) ), 'bob: erase deletes his opt-in, removed' );
            $ok( [] === $status_of( 'bob' ), 'bob: a second export lists no consent' );

            // Remove-all uninstall, under a temporary table prefix: the opt-in tick goes from both order stores' meta, other meta stays.
            $real = $wpdb->prefix;
            $wpdb->set_prefix( $real . 'ckc_' );
            $temps = [ $wpdb->options, $wpdb->postmeta, $wpdb->usermeta, $wpdb->prefix . 'wc_orders_meta' ];
            try {
                foreach ( $temps as $temp ) {
                    $wpdb->query( "DROP TABLE IF EXISTS {$temp}" );
                    $wpdb->query( "CREATE TABLE {$temp} LIKE " . $real . substr( $temp, strlen( $wpdb->prefix ) ) );
                }
                foreach ( [
                    $wpdb->postmeta                  => 'post_id',
                    $wpdb->prefix . 'wc_orders_meta' => 'order_id',
                ] as $table => $column ) {
                    $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ({$column}, meta_key, meta_value) VALUES (1, %s, '1'), (1, '_billing_email', %s), (1, '_wc_other/other-plugin/field', 'x')", OptIn::META, $email( 'ann' ) ) );
                }
                \YayMatik\Uninstaller::site( true );
                foreach ( [
                    $wpdb->postmeta                  => 'posts',
                    $wpdb->prefix . 'wc_orders_meta' => 'HPOS',
                ] as $table => $label ) {
                    $left = $wpdb->get_col( "SELECT meta_key FROM {$table} ORDER BY meta_key" );
                    $ok( [ '_billing_email', '_wc_other/other-plugin/field' ] === $left, "remove-all uninstall: the opt-in tick gone from {$label} order meta, other meta kept" );
                }
            } finally {
                foreach ( $temps as $temp ) {
                    $wpdb->query( "DROP TABLE IF EXISTS {$temp}" );
                }
                $wpdb->set_prefix( $real );
            }
            $ok( $real === $wpdb->prefix && (bool) get_option( 'siteurl' ), 'the real tables are back' );
            break;

        case 'privacy-keys':
            // Account A's login email is ann@; account B (bea@) only has ann@ as its billing email; Bob is someone else.
            $cleanup();
            $a = wp_insert_user(
                [
                    'user_login' => 'check-consent-ann-a',
                    'user_email' => $email( 'ann' ),
                    'user_pass'  => wp_generate_password(),
                    'role'       => 'customer',
                ]
            );
            $b = wp_insert_user(
                [
                    'user_login' => 'check-consent-bea-b',
                    'user_email' => $email( 'bea' ),
                    'user_pass'  => wp_generate_password(),
                    'role'       => 'customer',
                ]
            );
            update_user_meta( (int) $b, 'billing_email', $email( 'ann' ) );
            $order_for = function ( string $who ) use ( $email ): int {
                $order = wc_create_order();
                $order->set_billing_email( $email( $who ) );
                $order->save();
                return $order->get_id();
            };
            $ann_order = $order_for( 'ann' );
            $bob_order = $order_for( 'bob' );
            $ref       = fn( string $type, $id ) => [
                '__ref' => [
                    'type' => $type,
                    'id'   => (string) $id,
                ],
            ];
            $flow      = WorkflowStore::create(
                CHECK_CONSENT_PREFIX . ' privacy keys (temporary)',
                [
                    'nodes' => [ $node( 'trigger', 'trigger', 'order_created', [] ) ],
                    'edges' => [],
                ]
            );
            $make      = function ( string $subject, array $scope, string $status, string $mode = 'live' ) use ( $flow, $wpdb ): int {
                $id = RunStore::create(
                    [
                        'workflow_id' => (int) $flow['id'],
                        'version_id'  => 1,
                        'trigger_id'  => 'check',
                        'subject'     => $subject,
                        'scope'       => $scope,
                        'mode'        => $mode,
                    ]
                );
                $wpdb->update( RunStore::table(), [ 'status' => $status ], [ 'id' => $id ] );
                return $id;
            };
            $a_done    = $make( "user:{$a}", [ 'trigger' => [ 'customer' => $ref( 'customer', "user:{$a}" ) ] ], 'completed' );
            $a_wait    = $make( "user:{$a}", [ 'trigger' => [ 'customer' => $ref( 'customer', "user:{$a}" ) ] ], 'waiting' );
            $b_done    = $make( "user:{$b}", [ 'trigger' => [ 'customer' => $ref( 'customer', "user:{$b}" ) ] ], 'completed' );
            $b_wait    = $make(
                "user:{$b}",
                [
                    'trigger' => [ 'customer' => $ref( 'customer', "user:{$b}" ) ],
                    'steps'   => [ 'mail' => [ 'to' => $email( 'ann' ) ] ],
                ],
                'waiting'
            );
            $both      = $make(
                "order:{$ann_order}",
                [
                    'trigger' => [ 'order' => $ref( 'order', $ann_order ) ],
                    'steps'   => [ 'other' => [ 'order' => $ref( 'order', $bob_order ) ] ],
                ],
                'completed'
            );
            $test      = $make(
                "order:{$ann_order}",
                [
                    'trigger' => [
                        'order'      => $ref( 'order', $ann_order ),
                        'started_by' => 'Store manager',
                    ],
                ],
                'completed',
                'test'
            );
            $digest    = $make( '', [ 'trigger' => [] ], 'waiting' );
            RunStepStore::start( $digest, 'each', 1, [ RunStepStore::ITEM_KEY => "order:{$ann_order}" ] );
            $b_queued = $make( "user:{$b}", [ 'trigger' => [ 'customer' => $ref( 'customer', "user:{$b}" ) ] ], 'queued' );
            $paged    = [];
            for ( $i = 0; $i < 120; $i++ ) {
                $paged[] = $make( "order:{$ann_order}", [ 'trigger' => [ 'order' => $ref( 'order', $ann_order ) ] ], 'completed' );
            }
            $index   = Schema::table( Schema::RUN_EMAILS );
            $keys_of = fn( int $run ) => array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM %i WHERE run_id = %d ORDER BY email', $index, $run ) ) );
            $ok( [ "order:{$ann_order}", "order:{$bob_order}" ] === $keys_of( $both ) && [ "user:{$a}" ] === $keys_of( $a_done ), 'the index holds each run’s ref keys' );

            $privacy  = \YayMatik\Engine\Privacy\PersonalData::get_instance();
            $exported = [];
            for ( $page = 1; $page < 10; $page++ ) {
                $part     = $privacy->export( $email( 'ann' ), $page );
                $exported = array_merge( $exported, array_column( $part['data'], 'item_id' ) );
                if ( $part['done'] ) {
                    break;
                }
            }
            $has = fn( int $run ) => in_array( "yaymatik-run-{$run}", $exported, true );
            $ok( $has( $a_done ) && $has( $a_wait ), 'export: account A’s finished and waiting runs' );
            $ok( ! $has( $b_done ), 'export: not account B’s finished run (B is only billed to the address)' );
            $ok( $has( $b_wait ), 'export: B’s waiting run, as it holds the address itself' );
            $ok( $has( $both ) && $has( $test ) && $has( $paged[119] ), 'export: her order’s runs, the test run and the 120th' );

            $before_b = $wpdb->get_var( $wpdb->prepare( 'SELECT scope FROM %i WHERE id = %d', RunStore::table(), $b_done ) );
            $pages    = [];
            for ( $page = 1; $page < 10; $page++ ) {
                $result  = $privacy->erase( $email( 'ann' ), $page );
                $pages[] = $result['done'];
                if ( $result['done'] ) {
                    break;
                }
            }
            $status = fn( int $run ) => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', RunStore::table(), $run ) );
            $ok( [ false, false, true ] === $pages, 'erase pages through 120 runs and ends: ' . wp_json_encode( $pages ) );
            $ok( $result['items_retained'] && in_array( 'A workflow run is in progress; erase again in a few minutes.', $result['messages'], true ), 'erase: account B’s queued run holds back the last step, as it may mail the address' );
            $ok( 'waiting' === $status( $digest ), 'erase: someone else’s waiting run with her order in a loop row goes on' );
            $ok( [] === $keys_of( $a_done ) && 'cancelled' === $status( $a_wait ), 'erase: A’s finished run loses its ref row, its waiting run is cancelled' );
            $ok( $before_b === $wpdb->get_var( $wpdb->prepare( 'SELECT scope FROM %i WHERE id = %d', RunStore::table(), $b_done ) ) && [ "user:{$b}" ] === $keys_of( $b_done ) && 'completed' === $status( $b_done ), 'erase: B’s finished run untouched, its ref row kept' );
            $b_scope = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT scope FROM %i WHERE id = %d', RunStore::table(), $b_wait ) );
            $ok( 'cancelled' === $status( $b_wait ) && false === stripos( $b_scope, $email( 'ann' ) ) && false !== strpos( $b_scope, "user:{$b}" ) && [ "user:{$b}" ] === $keys_of( $b_wait ), 'erase: B’s waiting run that mails the address is cancelled, only the address replaced, its ref row kept' );
            $ok( [ "order:{$bob_order}" ] === $keys_of( $both ), 'erase: a run about two people keeps the other’s ref row' );
            $ok( [] === $keys_of( $test ) && false !== strpos( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT scope FROM %i WHERE id = %d', RunStore::table(), $test ) ), '"started_by":"Store manager"' ), 'erase: the test run found and handled; started_by untouched' );
            $left = RunStore::ids_mentioning( $email( 'ann' ), PersonSubjects::for_email( $email( 'ann' ) ), PersonSubjects::waiting_for_email( $email( 'ann' ) ), 50 );
            $ok( [ $digest => 'waiting' ] === $left, 'erase: nothing left to find but the waiting run about several people, found again after it ends' );
            break;

        case 'privacy-text':
            // Ann's and Bea's order runs: a Set variable holds the buyer's name, a Condition and a Get orders filter
            // name Bea (by her name and in an order note); erasing Ann blanks her run only, erasing Bea then blanks hers.
            $cleanup();
            $name_rule = fn( string $value ) => [
                'field'     => 'customer.full_name',
                'operator'  => 'equal',
                'value'     => $value,
                'valueType' => 'value',
            ];
            $flow      = $workflow(
                'privacy text',
                [
                    $node( 'trigger', 'trigger', 'order_created', [] ),
                    $node(
                        'contact',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'Contact',
                            'type'  => 'text',
                            'value' => 'Contact {{ customer.full_name }}',
                        ]
                    ),
                    $node(
                        'total',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'Total',
                            'type'  => 'money',
                            'value' => '{{ order.total }}',
                        ]
                    ),
                    $node(
                        'rule',
                        'condition',
                        'condition',
                        [
                            'match' => 'any',
                            'rules' => [
                                $name_rule( 'Bea Hill' ),
                                [
                                    'field'     => 'order.total',
                                    'operator'  => 'greater_than',
                                    'value'     => '-1',
                                    'valueType' => 'value',
                                ],
                            ],
                        ]
                    ),
                    $node(
                        'orders',
                        'action',
                        'get_orders',
                        [
                            'match' => 'all',
                            'rules' => [
                                [
                                    'field'     => 'order.customer_note',
                                    'operator'  => 'contains',
                                    'value'     => 'Bea Hill',
                                    'valueType' => 'value',
                                ],
                            ],
                            'sort'  => 'desc',
                            'limit' => 5,
                        ]
                    ),
                ],
                [ $edge( 'trigger', 'contact' ), $edge( 'contact', 'total' ), $edge( 'total', 'rule' ), $edge( 'rule', 'orders', 'then' ) ]
            );
            $ok( 0 < $flow, 'the workflow activates' );
            $start = function ( string $who, string $first, string $last ) use ( $flow, $email ) {
                $order = wc_create_order();
                $order->set_billing_email( $email( $who ) );
                $order->set_billing_first_name( $first );
                $order->set_billing_last_name( $last );
                $order->set_total( 30 );
                $order->save();
                $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
                as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
                Runtime::worker()->run( $run_id );
                return $run_id;
            };
            $ann   = $start( 'ann', 'Ann', 'Lee' );
            $bea   = $start( 'bea', 'Bea', 'Hill' );
            $raw   = function ( int $run_id ) use ( $wpdb ): string {
                $steps = $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT(input, output) FROM %i WHERE run_id = %d', RunStepStore::table(), $run_id ) );
                return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT scope FROM %i WHERE id = %d', RunStore::table(), $run_id ) ) . implode( '', $steps );
            };
            $total = fn( int $run_id ) => RunStepStore::find( $run_id, 'total', 0 )['output']['value'] ?? null;
            $ok( 'completed' === RunStore::find( $ann )['status'] && false !== strpos( $raw( $ann ), 'Contact Ann Lee' ) && false !== strpos( $raw( $ann ), 'Bea Hill' ), 'Ann’s run: completed, holds her name and Bea’s in the filters' );
            $ok( false !== strpos( $raw( $bea ), 'Contact Bea Hill' ), 'Bea’s run holds her name' );
            $erase = function ( string $who ) use ( $email ) {
                $privacy = \YayMatik\Engine\Privacy\PersonalData::get_instance();
                $page    = 1;
                while ( $page < 5 && ! $privacy->erase( $email( $who ), $page )['done'] ) {
                    ++$page;
                }
            };
            $erase( 'ann' );
            $after = $raw( $ann );
            $ok( false === strpos( $after, 'Ann Lee' ) && false === strpos( $after, 'Bea Hill' ) && false === stripos( $after, $email( 'ann' ) ), 'erase Ann: her run keeps no name (hers in the variable, Bea’s in the rules) and no address' );
            $ok( 30.0 === (float) $total( $ann ) && false !== strpos( $after, '"value":"-1"' ), 'erase Ann: the money variable and the number rule stay' );
            $ok( 'Contact {{ customer.full_name }}' === ( RunStepStore::find( $ann, 'contact', 0 )['input']['value'] ?? '' ), 'erase Ann: the variable’s settings stay' );
            $ok( false !== strpos( $raw( $bea ), 'Contact Bea Hill' ), 'erase Ann: Bea’s run untouched' );
            $wpdb->update( RunStore::table(), [ 'status' => RunStore::STATUS_FAILED ], [ 'id' => $bea ] );
            $ok( null === Runtime::replay()->blocked( RunStore::find( $bea ) ), 'Bea’s run, failed: can run again' );
            $erase( 'bea' );
            $ok( 'A customer’s personal data was erased from this run, so it can’t run again.' === Runtime::replay()->blocked( RunStore::find( $bea ) ), 'erase Bea: her failed run can’t run again' );
            $ok( false === strpos( $raw( $bea ), 'Bea Hill' ) && 30.0 === (float) $total( $bea ), 'erase Bea: her run blanked, the money kept' );
            $graph = wp_json_encode( WorkflowStore::find( $flow )['graph'] ?? [] );
            $ok( false !== strpos( (string) $graph, 'Bea Hill' ), 'the workflow’s own rule values stay' );
            break;

        case 'privacy-loop':
            // An Interval run loops over Ann's and Bea's orders with a text Set variable, then waits: it is about both.
            // Then Ann's own order run with the same loop: erasing her blanks it whole, Bea's row too.
            $cleanup();
            $total  = '7.31';
            $orders = [];
            foreach ( [
                'ann' => [ 'Ann', 'Lee' ],
                'bea' => [ 'Bea', 'Hill' ],
            ] as $who => list( $first, $last ) ) {
                $order = wc_create_order();
                $order->set_billing_email( $email( $who ) );
                $order->set_billing_first_name( $first );
                $order->set_billing_last_name( $last );
                $order->set_total( $total );
                $order->set_status( 'processing' );
                $order->save();
                $orders[ $who ] = $order->get_id();
            }
            $body     = fn( string $trigger, array $config, bool $wait ) => [
                'nodes' => array_merge(
                    [
                        $node( 'trigger', 'trigger', $trigger, $config ),
                        $node(
                            'get',
                            'action',
                            'get_orders',
                            [
                                'match' => 'all',
                                'rules' => [
                                    [
                                        'field'     => 'order.total',
                                        'operator'  => 'equal',
                                        'value'     => $total,
                                        'valueType' => 'value',
                                    ],
                                ],
                                'sort'  => 'asc',
                                'limit' => 10,
                            ]
                        ),
                        $node( 'loop', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                        $node(
                            'contact',
                            'action',
                            'set_variable',
                            [
                                'name'  => 'Contact',
                                'type'  => 'text',
                                'value' => 'Contact {{ customer.full_name }}',
                            ]
                        ) + [ 'parentId' => 'loop' ],
                    ],
                    $wait ? [
                        $node(
                            'wait',
                            'action',
                            'wait',
                            [
                                'delay' => [
                                    'value' => 1,
                                    'unit'  => 'days',
                                ],
                            ]
                        ),
                    ] : []
                ),
                'edges' => array_merge( [ $edge( 'trigger', 'get' ), $edge( 'get', 'loop' ), $edge( 'loop', 'contact', 'body' ) ], $wait ? [ $edge( 'loop', 'wait', \YayMatik\Workflow\Actions\ForEachItem::DONE ) ] : [] ),
            ];
            $make     = function ( string $name, array $graph ) {
                $flow = WorkflowStore::create( CHECK_CONSENT_PREFIX . " {$name} (temporary)", $graph );
                $done = is_array( $flow ) ? WorkflowStore::activate( (int) $flow['id'] ) : null;
                return true === $done ? (int) $flow['id'] : 0;
            };
            $interval = $make(
                'privacy loop interval',
                $body(
                    \YayMatik\Workflow\Triggers\Interval::ID,
                    ( new \YayMatik\Workflow\Triggers\Interval() )->sanitize(
                        [
                            'unit' => 'days',
                            'time' => '09:00',
                        ]
                    ),
                    true
                )
            );
            $own      = $make( 'privacy loop order', $body( 'order_created', [], false ) );
            $ok( $interval && $own, 'both workflows activate' );
            $work = function ( int $run_id ): string {
                as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
                $status = '';
                for ( $i = 0; $i < 10; $i++ ) {
                    $status = (string) Runtime::worker()->run( $run_id );
                    if ( ! in_array( $status, [ 'queued', 'running' ], true ) ) {
                        break;
                    }
                }
                return $status;
            };
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', Schema::table( Schema::WORKFLOWS ), $interval ) );
            do_action( \YayMatik\Workflow\Core\Runtime\IntervalJob::HOOK, $interval );
            $loop_run = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d ORDER BY id DESC LIMIT 1', RunStore::table(), $interval ) );
            $looped   = $work( $loop_run );
            $own_run  = Runtime::dispatcher()->start_run( WorkflowStore::find( $own ), StepRegistry::get( 'order_created' ), [ 'order_id' => $orders['ann'] ] );
            $ownd     = $work( $own_run );
            $rows     = fn( int $run_id ) => array_column(
                array_map(
                    fn( $row ) => [ $row['input'][ RunStepStore::ITEM_KEY ] ?? '', $row['output']['value'] ?? '' ],
                    array_filter( RunStepStore::for_run( $run_id ), fn( $row ) => 'contact' === $row['step_id'] )
                ),
                1,
                0
            );
            $value    = fn( int $run_id ) => RunStore::find( $run_id )['scope']['steps']['contact']['value'] ?? null;
            $ann_key  = "order:{$orders['ann']}";
            $bea_key  = "order:{$orders['bea']}";
            $ok( 'waiting' === $looped && 'completed' === $ownd, "the loop run waits ({$looped}), Ann's order run completes ({$ownd})" );
            $ok(
                [
                    $ann_key => 'Contact Ann Lee',
                    $bea_key => 'Contact Bea Hill',
                ] === $rows( $loop_run ) && 'Contact Bea Hill' === $value( $loop_run ),
                'the loop holds both names, Bea’s row last'
            );

            $privacy = \YayMatik\Engine\Privacy\PersonalData::get_instance();
            $result  = $privacy->erase( $email( 'ann' ), 1 );
            $ok(
                [
                    $ann_key => '[deleted]',
                    $bea_key => 'Contact Bea Hill',
                ] === $rows( $loop_run ),
                'erase Ann: her loop row blanked, Bea’s kept'
            );
            $ok( 'Contact Bea Hill' === $value( $loop_run ), 'erase Ann: the step’s scope value is Bea’s (her row is last), kept' );
            $ok( 'waiting' === RunStore::find( $loop_run )['status'], 'erase Ann: the loop run about both goes on' );
            $ok( $result['items_retained'] && in_array( 'A workflow run about several customers is waiting; erase again after it ends.', $result['messages'], true ), 'erase Ann: reported retained' );
            $ok(
                [
                    $ann_key => '[deleted]',
                    $bea_key => '[deleted]',
                ] === $rows( $own_run ) && '[deleted]' === $value( $own_run ),
                'erase Ann: her own order run blanked whole, Bea’s loop row too (over-erase)'
            );
            $waits = 'A workflow run about several customers is waiting; erase again after it ends.';
            $again = $privacy->erase( $email( 'ann' ), 1 );
            $ok( $again['done'] && in_array( $waits, $again['messages'], true ), 'erase Ann again while it waits: found again, reported again' );

            $privacy->erase( $email( 'bea' ), 1 );
            $ok(
                [
                    $ann_key => '[deleted]',
                    $bea_key => '[deleted]',
                ] === $rows( $loop_run ) && '[deleted]' === $value( $loop_run ),
                'erase Bea: her row and, as hers is last, the scope value'
            );
            $ok( 'waiting' === RunStore::find( $loop_run )['status'], 'erase Bea: the loop run still goes on' );

            $wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'id' => $loop_run ] );
            $ended = $work( $loop_run );
            $after = $privacy->erase( $email( 'ann' ), 1 );
            $last  = $privacy->erase( $email( 'ann' ), 1 );
            $ok( 'completed' === $ended && ! in_array( $waits, $after['messages'], true ) && $last['done'] && ! $last['items_retained'] && [] === RunStore::ids_mentioning( $email( 'ann' ), PersonSubjects::for_email( $email( 'ann' ) ), PersonSubjects::waiting_for_email( $email( 'ann' ) ), 50 ), "after the loop run ends ({$ended}): erase Ann handles it and then finds nothing" );
            break;

        case 'privacy-call':
            // An Interval run loops over Ann's and Bea's orders and calls a child for each, with the buyer's name as a
            // text input and a partner address; Ann's own order run calls it once outside a loop.
            $cleanup();
            $total  = '7.32';
            $orders = [];
            foreach ( [
                'ann' => [ 'Ann', 'Lee' ],
                'bea' => [ 'Bea', 'Hill' ],
            ] as $who => list( $first, $last ) ) {
                $order = wc_create_order();
                $order->set_billing_email( $email( $who ) );
                $order->set_billing_first_name( $first );
                $order->set_billing_last_name( $last );
                $order->set_total( $total );
                $order->set_status( 'processing' );
                $order->save();
                $orders[ $who ] = $order->get_id();
            }
            $make   = function ( string $name, array $graph ) {
                $flow = WorkflowStore::create( CHECK_CONSENT_PREFIX . " {$name} (temporary)", $graph );
                $done = is_array( $flow ) ? WorkflowStore::activate( (int) $flow['id'] ) : null;
                return true === $done ? (int) $flow['id'] : 0;
            };
            $grand  = $make(
                'privacy call grandchild',
                [
                    'nodes' => [
                        $node(
                            't',
                            'trigger',
                            \YayMatik\Workflow\Triggers\CalledBy::ID,
                            [
                                'inputs' => [
                                    [
                                        'label' => 'Note',
                                        'key'   => 'note',
                                        'type'  => 'text',
                                    ],
                                ],
                            ]
                        ),
                    ],
                    'edges' => [],
                ]
            );
            $child  = $make(
                'privacy call child',
                [
                    'nodes' => [
                        $node(
                            't',
                            'trigger',
                            \YayMatik\Workflow\Triggers\CalledBy::ID,
                            [
                                'inputs' => [
                                    [
                                        'label' => 'Note',
                                        'key'   => 'note',
                                        'type'  => 'text',
                                    ],
                                    [
                                        'label' => 'Partner',
                                        'key'   => 'partner',
                                        'type'  => 'email',
                                    ],
                                ],
                            ]
                        ),
                        $node(
                            'got',
                            'action',
                            'set_variable',
                            [
                                'name'  => 'Got',
                                'type'  => 'text',
                                'value' => 'Got {{ trigger.note }}',
                            ]
                        ),
                        $node(
                            'again',
                            'action',
                            'call_workflow',
                            [
                                'workflow' => (string) $grand,
                                'inputs'   => [ 'note' => '{{ trigger.note }}' ],
                            ]
                        ),
                    ],
                    'edges' => [ $edge( 't', 'got' ), $edge( 'got', 'again' ) ],
                ]
            );
            $call   = $node(
                'call',
                'action',
                'call_workflow',
                [
                    'workflow' => (string) $child,
                    'inputs'   => [
                        'note'    => 'Note for {{ customer.full_name }}',
                        'partner' => 'partner@shop.test',
                    ],
                ]
            );
            $parent = $make(
                'privacy call loop',
                [
                    'nodes' => [
                        $node(
                            'trigger',
                            'trigger',
                            \YayMatik\Workflow\Triggers\Interval::ID,
                            ( new \YayMatik\Workflow\Triggers\Interval() )->sanitize(
                                [
                                    'unit' => 'days',
                                    'time' => '09:00',
                                ]
                            )
                        ),
                        $node(
                            'get',
                            'action',
                            'get_orders',
                            [
                                'match' => 'all',
                                'rules' => [
                                    [
                                        'field'     => 'order.total',
                                        'operator'  => 'equal',
                                        'value'     => $total,
                                        'valueType' => 'value',
                                    ],
                                ],
                                'sort'  => 'asc',
                                'limit' => 10,
                            ]
                        ),
                        $node( 'loop', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                        $call + [ 'parentId' => 'loop' ],
                    ],
                    'edges' => [ $edge( 'trigger', 'get' ), $edge( 'get', 'loop' ), $edge( 'loop', 'call', 'body' ) ],
                ]
            );
            $single = $make(
                'privacy call order',
                [
                    'nodes' => [
                        $node( 'trigger', 'trigger', 'order_created', [] ),
                        $node( 'items', 'action', 'for_each', [ 'source' => 'order.items' ] ),
                        $call + [ 'parentId' => 'items' ],
                    ],
                    'edges' => [ $edge( 'trigger', 'items' ), $edge( 'items', 'call', 'body' ) ],
                ]
            );
            $ok( $grand && $child && $parent && $single, 'the grandchild, the child and both callers activate' );
            $ann_order = wc_get_order( $orders['ann'] );
            $product   = wc_get_product(
                (int) ( wc_get_products(
                    [
                        'limit'  => 1,
                        'return' => 'ids',
                        'status' => 'publish',
                    ]
                )[0] ?? 0 )
            );
            $ann_order->add_product( $product ? $product : new WC_Product_Simple(), 1 );
            $ann_order->set_total( $total );
            $ann_order->save();
            $work = function ( int $run_id ): string {
                as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
                $status = '';
                for ( $i = 0; $i < 10; $i++ ) {
                    $status = (string) Runtime::worker()->run( $run_id );
                    if ( ! in_array( $status, [ 'queued', 'running' ], true ) ) {
                        break;
                    }
                }
                return $status;
            };
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', Schema::table( Schema::WORKFLOWS ), $parent ) );
            do_action( \YayMatik\Workflow\Core\Runtime\IntervalJob::HOOK, $parent );
            $work( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d ORDER BY id DESC LIMIT 1', RunStore::table(), $parent ) ) );
            $work( Runtime::dispatcher()->start_run( WorkflowStore::find( $single ), StepRegistry::get( 'order_created' ), [ 'order_id' => $orders['ann'] ] ) );
            $kids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d ORDER BY id', RunStore::table(), $child ) ) );
            foreach ( $kids as $kid ) {
                $work( $kid );
            }
            $grandkids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d ORDER BY id', RunStore::table(), $grand ) ) );
            foreach ( $grandkids as $kid ) {
                $work( $kid );
            }
            $keys   = fn( int $run ) => array_values( array_filter( array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM %i WHERE run_id = %d ORDER BY email', Schema::table( Schema::RUN_EMAILS ), $run ) ) ), fn( $key ) => false === strpos( $key, '@' ) ) );
            $note   = fn( int $run ) => RunStore::find( $run )['scope']['trigger']['note'] ?? null;
            $got    = fn( int $run ) => RunStepStore::find( $run, 'got', 0 )['output']['value'] ?? null;
            $ann_k  = "order:{$orders['ann']}";
            $bea_k  = "order:{$orders['bea']}";
            $linked = array_map( $keys, $kids );
            $ok( [ [ $ann_k ], [ $bea_k ], [ $ann_k ] ] === $linked, 'each loop child is linked to its own order; the call in a loop over Ann’s products, to her order: ' . wp_json_encode( array_map( $keys, $kids ) ) );
            $ok( 'Note for Ann Lee' === $note( $kids[0] ) && 'Got Note for Ann Lee' === $got( $kids[0] ) && 'Note for Bea Hill' === $note( $kids[1] ), 'the children hold the names' );

            \YayMatik\Engine\Privacy\PersonalData::get_instance()->erase( $email( 'ann' ), 1 );
            foreach ( [
                0 => 'loop child',
                2 => 'product loop’s child',
            ] as $at => $label ) {
                $ok( '[deleted]' === $note( $kids[ $at ] ) && '[deleted]' === $got( $kids[ $at ] ) && 'partner@shop.test' === ( RunStore::find( $kids[ $at ] )['scope']['trigger']['partner'] ?? '' ) && [] === $keys( $kids[ $at ] ), "erase Ann: her {$label}’s text input and variable blanked, the partner address kept, its link gone" );
            }
            $ok( 'Note for Bea Hill' === $note( $kids[1] ) && 'Got Note for Bea Hill' === $got( $kids[1] ) && [ $bea_k ] === $keys( $kids[1] ), 'erase Ann: Bea’s child untouched' );
            $ok( 3 === count( $grandkids ) && [ '[deleted]', 'Note for Bea Hill', '[deleted]' ] === array_map( $note, $grandkids ), 'a chain: each grandchild linked as its caller, Ann’s blanked, Bea’s kept: ' . wp_json_encode( array_map( $note, $grandkids ) ) );
            break;

        case 'optin-cart':
            // Opt-in on: Cara opted in, Dan never did. Each abandons a cart; one series starts, one run is Skipped.
            $cleanup();
            $keep_settings();
            Settings::update(
                [
                    'marketing_opt_in' => true,
                    'cart_tracking'    => true,
                ]
            );
            $flow = $workflow(
                'cart',
                [
                    $node( 'trigger', 'trigger', 'cart_abandoned', [] ),
                    $node(
                        'mail',
                        'action',
                        'send_email',
                        [
                            'to'      => '{{ customer.email }}',
                            'subject' => CHECK_CONSENT_SUBJECT,
                            'message' => 'Your cart',
                        ]
                    ),
                ],
                [ $edge( 'trigger', 'mail' ) ]
            );
            $ok( (bool) $flow, 'a cart workflow activates' );
            ConsentStore::subscribe( $email( 'cara' ), 'checkout', true );
            $carts  = Schema::table( Schema::CARTS );
            $cart   = function ( string $who ) use ( $email, $wpdb, $carts ): int {
                $now = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
                $wpdb->insert(
                    $carts,
                    [
                        'session_key'      => "check-consent-{$who}",
                        'email'            => $email( $who ),
                        'items'            => '[{"product_id":1,"quantity":1}]',
                        'status'           => 'abandoned',
                        'last_activity_at' => $now,
                        'abandoned_at'     => $now,
                        'created_at'       => $now,
                        'updated_at'       => $now,
                    ]
                );
                return (int) $wpdb->insert_id;
            };
            $run_of = fn( int $id ) => $wpdb->get_row( $wpdb->prepare( 'SELECT status, error FROM %i WHERE workflow_id = %d AND subject = %s', RunStore::table(), $flow, "cart:{$id}" ), ARRAY_A );
            $series = fn( int $id ) => $wpdb->get_var( $wpdb->prepare( 'SELECT series_at FROM %i WHERE id = %d', $carts, $id ) );
            foreach ( [ 'cara', 'dan' ] as $who ) {
                $id = $cart( $who );
                // The listeners were added when this process booted, before the workflow was on: hand the event over directly.
                Runtime::dispatcher()->collect( StepRegistry::get( 'cart_abandoned' ), [ 'cart_id' => $id ] );
                Runtime::dispatcher()->flush();
                $run = $run_of( $id );
                if ( 'cara' === $who ) {
                    $ok( $run && 'skipped' !== $run['status'] && null !== $series( $id ), "cara (opted in): the series starts ({$run['status']})" );
                } else {
                    $ok( $run && 'skipped' === $run['status'] && 'The shopper hasn’t opted in to marketing emails.' === $run['error'], 'dan (no opt-in): the run is Skipped with the reason' );
                    $ok( null === $series( $id ), 'dan: no series, so no coupon and no 7-day block' );
                }
            }
            // A series that began while the mode was off stops at its next step once it's on.
            Settings::update( [ 'marketing_opt_in' => false ] );
            $eve = $cart( 'eve' );
            $ok( null === StepRegistry::get( 'cart_abandoned' )->stop_reason( "cart:{$eve}", [], false ), 'eve (no opt-in), mode off: her series goes on' );
            Settings::update( [ 'marketing_opt_in' => true ] );
            $ok( 'The shopper hasn’t opted in to marketing emails.' === StepRegistry::get( 'cart_abandoned' )->stop_reason( "cart:{$eve}", [], false ), 'eve, mode on: her series stops' );

            // customer.accepts_marketing: the same rule, read when the field is read.
            $accepts = fn( string $who ) => ( DataRegistry::field( 'customer.accepts_marketing' )['value'] )( new EmailCustomer( $email( $who ) ) );
            ConsentStore::unsubscribe( $email( 'fay' ), 'link' );
            $ok( true === $accepts( 'cara' ) && false === $accepts( 'dan' ) && false === $accepts( 'fay' ), 'accepts_marketing, mode on: only cara (opted in)' );
            Settings::update( [ 'marketing_opt_in' => false ] );
            $ok( true === $accepts( 'cara' ) && true === $accepts( 'dan' ) && false === $accepts( 'fay' ), 'accepts_marketing, mode off: all but fay (unsubscribed)' );
            Settings::update( [ 'marketing_opt_in' => true ] );
            break;

        case 'optin-prepare':
            // Opt-in on, cart tracking on, Cash on delivery, a virtual product, a classic checkout page, an account; two unsubscribes.
            $cleanup();
            $keep_settings();
            // Lets a shopper open an account at checkout, so a check can open one with someone else's address.
            update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );
            Settings::update(
                [
                    'marketing_opt_in' => true,
                    'cart_tracking'    => true,
                ]
            );
            update_option( 'woocommerce_cod_settings', array_merge( (array) get_option( 'woocommerce_cod_settings', [] ), [ 'enabled' => 'yes' ] ) );
            $product = new WC_Product_Simple();
            $product->set_name( CHECK_CONSENT_PREFIX . ' (temporary)' );
            $product->set_regular_price( '10' );
            $product->set_virtual( true );
            $product->set_status( 'publish' );
            $product->save();
            $page     = wp_insert_post(
                [
                    'post_type'    => 'page',
                    'post_status'  => 'publish',
                    'post_title'   => CHECK_CONSENT_PREFIX . ' (temporary)',
                    'post_content' => '[woocommerce_checkout]',
                ]
            );
            $password = wp_generate_password( 16, false );
            $user     = wp_insert_user(
                [
                    'user_login' => 'check-consent-optacct',
                    'user_email' => $email( 'optacct' ),
                    'user_pass'  => $password,
                    'role'       => 'customer',
                ]
            );
            ConsentStore::unsubscribe( $email( 'optacct' ), 'link' );
            ConsentStore::unsubscribe( $email( 'optout' ), 'link' );
            ConsentStore::unsubscribe( $email( 'optnew-block' ), 'link' );
            ConsentStore::unsubscribe( $email( 'optnew-classic' ), 'link' );
            echo 'INFO product=', $product->get_id(), "\n", 'INFO classic=', get_permalink( $page ), "\n", 'INFO login=check-consent-optacct', "\n", 'INFO password=', $password, "\n";
            $ok( $product->get_id() && $page && ! is_wp_error( $user ), 'opt-in on, a product, a classic checkout page and an account' );
            break;

        case 'optin-tracking':
            // `on` or `off`, as the store's cart tracking.
            Settings::update( [ 'cart_tracking' => 'on' === $store ] );
            $ok( ( 'on' === $store ) === Settings::get( 'cart_tracking' ), "cart tracking {$store}" );
            break;

        case 'optin-check':
            $order_of = function ( string $who ) use ( $email ) {
                $found = wc_get_orders(
                    [
                        'limit'         => 1,
                        'billing_email' => $email( $who ),
                    ]
                );
                return $found ? $found[0] : null;
            };
            foreach ( [
                'optin-block'       => [ '1', 'subscribed', 'a guest ticked (block)' ],
                'nooptin-block'     => [ '0', null, 'a guest not ticked (block)' ],
                'optout'            => [ '1', 'unsubscribed', 'an unsubscribed guest ticked (block): the unsubscribe stays' ],
                'optacct'           => [ '1', 'subscribed', 'an unsubscribed account ticked (block): its own unsubscribe lifted' ],
                'optin-classic'     => [ '1', 'subscribed', 'a guest ticked (classic)' ],
                'nooptin-classic'   => [ '0', null, 'a guest not ticked (classic)' ],
                'optin-off'         => [ '1', 'subscribed', 'a guest ticked with cart tracking off (block)' ],
                'optin-classic-off' => [ '1', 'subscribed', 'a guest ticked with cart tracking off (classic)' ],
                'optnew-block'      => [ '1', 'unsubscribed', 'an account opened at checkout with an unsubscribed address, ticked (block): the unsubscribe stays' ],
                'optnew-classic'    => [ '1', 'unsubscribed', 'an account opened at checkout with an unsubscribed address, ticked (classic): the unsubscribe stays' ],
            ] as $who => list( $meta, $status, $what ) ) {
                $order  = $order_of( $who );
                $stored = $row( $email( $who ) );
                $ok( $order && $meta === $order->get_meta( OptIn::META ), "{$what}: the order's meta is '{$meta}'" . ( $order ? ' (' . wp_json_encode( $order->get_meta( OptIn::META ) ) . ')' : ' (no order)' ) );
                $ok( ( $stored['status'] ?? null ) === $status && ( null === $status || 'unsubscribed' === $status || 'checkout' === $stored['source'] ), "{$what}: consent " . ( $status ?? 'none' ) );
            }
            $ok( (int) ( $order_of( 'optacct' ) ? $order_of( 'optacct' )->get_customer_id() : 0 ) === (int) get_user_by( 'login', 'check-consent-optacct' )->ID, 'the account order belongs to the account' );
            foreach ( [ 'optnew-block', 'optnew-classic' ] as $who ) {
                $user = get_user_by( 'email', $email( $who ) );
                $ok( $user && $order_of( $who ) && (int) $order_of( $who )->get_customer_id() === (int) $user->ID, "{$who}: the checkout opened the account and the order is its" );
            }
            break;

        case 'page-prepare':
            $cleanup();
            $link = UnsubscribeLink::from_options()->url( $email( 'page' ) );
            echo 'INFO url=', $link, "\n";
            $ok( (bool) $link, 'a signed link' );
            break;

        case 'page-installing':
            $installing();
            $ok( true, 'installing' );
            break;

        case 'page-check':
            // `error`: the POST while installing stored nothing; `done`: the POST after stored the unsubscribe; `subscribed`: Subscribe again lifted it.
            $installed();
            $stored = $row( $email( 'page' ) );
            if ( 'error' === $store ) {
                $ok( null === $stored, 'the POST while installing stored nothing' );
            } elseif ( 'subscribed' === $store ) {
                $ok( $stored && 'subscribed' === $stored['status'] && 'link' === $stored['source'], 'Subscribe again stored subscribed, source link' );
            } else {
                $ok( $stored && 'unsubscribed' === $stored['status'] && 'link' === $stored['source'], 'the POST stored the unsubscribe, source link' );
            }
            break;

        case 'cleanup':
            $cleanup();
            $ok( true, 'cleaned up' );
            break;
    }
} catch ( \Throwable $e ) {
    $ok( false, get_class( $e ) . ': ' . $e->getMessage() );
} finally {
    if ( ! in_array( $mode, [ 'page-prepare', 'page-installing', 'page-check', 'optin-prepare', 'optin-tracking' ], true ) ) {
        $cleanup();
    }
}
echo $fails ? 'FAIL done' : 'PASS done', "\n";
