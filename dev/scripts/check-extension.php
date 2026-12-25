<?php
/**
 * One check-extension.sh phase per wp-cli process (setup, sent, off, on, loop, privacy, handover, shutdown-report, shutdown-check, yearly,
 * measures, cleanup); ids kept in an option between them.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery -- wp eval-file runs in global scope; check rows.

require_once __DIR__ . '/check-run.php';

use YayMatik\Engine\Privacy\PersonalData;
use YayMatik\Extension\YayMatik;
use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\HealthCheck;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\ModuleRegistry;

const CHECK_EXT_STATE  = 'yaymatik_check_extension';
const CHECK_EXT_PREFIX = 'Check extension:';
const CHECK_EXT_EMAIL  = 'acme.check@example.test';
const CHECK_EXT_GUEST  = 'acme.guest@example.test';

$phase = $args[0] ?? '';
$state = (array) get_option( CHECK_EXT_STATE, [] );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $fails += $pass ? 0 : 1;
};
$admin = (int) get_users(
    [
        'role'   => 'administrator',
        'number' => 1,
        'fields' => 'ID',
    ]
)[0];

/** A REST request as the admin; the response. */
$rest    = function ( string $method, string $route, ?array $body = null ) use ( $admin ) {
    $user = get_current_user_id();
    wp_set_current_user( $admin );
    $request = new WP_REST_Request( $method, '/yaymatik/v1/' . $route );
    if ( null !== $body ) {
        $request->set_header( 'content-type', 'application/json' );
        $request->set_body( (string) wp_json_encode( $body ) );
    }
    $response = rest_do_request( $request );
    wp_set_current_user( $user );
    return $response;
};
$node    = fn( string $id, string $kind, int $y, string $block, array $config = [] ) => [
    'id'       => $id,
    'kind'     => $kind,
    'position' => [
        'x' => 0,
        'y' => $y,
    ],
    'data'     => [
        'block'  => $block,
        'config' => (object) $config,
    ],
];
$line    = function ( array ...$nodes ) {
    $edges = [];
    $count = count( $nodes );
    for ( $i = 1; $i < $count; $i++ ) {
        $edges[] = [
            'id'     => "e{$i}",
            'source' => $nodes[ $i - 1 ]['id'],
            'target' => $nodes[ $i ]['id'],
        ];
    }
    return [
        'nodes' => $nodes,
        'edges' => $edges,
    ];
};
$runs_of = fn( int $workflow, int $since ) => array_map( 'intval', $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND id > %d ORDER BY id', RunStore::table(), $workflow, $since ) ) );
$steps   = fn( int $run ) => array_column( RunStepStore::for_run( $run ), null, 'step_id' );

switch ( $phase ) {
    case 'setup':
        // 1. Register.
        $modules = ModuleRegistry::modules();
        $ok( isset( $modules['acme_rewards'] ), 'register: the acme_rewards module is loaded' );
        $catalog = Catalog::to_client();
        foreach ( [ 'acme_rewards_points_earned', 'acme_rewards_reward_redeemed', 'acme_rewards_add_points', 'acme_rewards_send_email' ] as $id ) {
            $ok( 'acme_rewards' === ( $catalog['steps'][ $id ]['plugin'] ?? null ), "register: {$id} is in the catalog" );
        }
        $ok( in_array( 'acme_rewards_reward', array_column( $catalog['data'], 'id' ), true ), 'register: data item acme_rewards_reward is in the catalog' );
        $ok( in_array( 'acme_rewards_welcome_bonus', array_column( $catalog['templates'], 'id' ), true ), 'register: template acme_rewards_welcome_bonus is offered' );
        $due = $catalog['steps']['acme_rewards_reward_expires'] ?? [];
        $ok(
            'acme_rewards' === ( $due['plugin'] ?? null ) && [
                'label' => 'Reward expiry',
                'type'  => 'date',
                'when'  => [ 'before', 'on' ],
            ] === ( $due['due'] ?? null ) && '' === ( $due['testPick'] ?? null ),
            'register: the due-date trigger acme_rewards_reward_expires is in the catalog with its due label, type and choices, and no test picker'
        );
        $ok( in_array( 'trigger.due_date', array_column( (array) ( $due['facts'] ?? [] ), 'key' ), true ), 'register: its runs have the core fact trigger.due_date' );
        $reminder = array_values( array_filter( $catalog['templates'], fn( $tpl ) => 'acme_rewards_expiry_reminder' === $tpl['id'] ) );
        $ok(
            $reminder && [
                'when' => 'before',
                'days' => 3,
            ] === ( $reminder[0]['graph']['nodes'][0]['data']['due'] ?? null ),
            'register: template acme_rewards_expiry_reminder is offered, starting 3 days before'
        );
        foreach ( [
            'acme_rewards_birthday'           => 'Birthday',
            'acme_rewards_member_anniversary' => 'Membership anniversary',
        ] as $id => $label ) {
            $yearly = $catalog['steps'][ $id ] ?? [];
            $y_due  = $yearly['due'] ?? null;
            $ok(
                [
                    'label' => $label,
                    'type'  => 'yearly',
                    'when'  => [ 'before', 'on', 'after' ],
                ] === $y_due && [ 'trigger.due_date', 'trigger.due_years' ] === array_values( array_intersect( array_column( (array) ( $yearly['facts'] ?? [] ), 'key' ), [ 'trigger.due_date', 'trigger.due_years' ] ) ),
                "register: the yearly trigger {$id} is in the catalog with type yearly and the core facts trigger.due_date and trigger.due_years"
            );
        }
        $birthday = array_values( array_filter( $catalog['templates'], fn( $tpl ) => 'acme_rewards_birthday_coupon' === $tpl['id'] ) );
        $ok(
            $birthday && [
                'when' => 'before',
                'days' => 3,
            ] === ( $birthday[0]['graph']['nodes'][0]['data']['due'] ?? null ),
            'register: template acme_rewards_birthday_coupon is offered, starting 3 days before'
        );
        $acme = array_values( array_filter( HealthCheck::extensions(), fn( $row ) => 'acme_rewards' === $row['id'] ) );
        $ok( $acme && ! $acme[0]['errors'], 'register: Health check › Extensions lists Acme Rewards with no errors' );

        // A changed expiry: `extend` and `use` report it through yaymatik_due_changed with the trigger and the reward only;
        // `extend --no-report` stands for a plugin that can't.
        $reported = [];
        $listen   = function ( ...$hook_args ) use ( &$reported ) {
            $reported[] = $hook_args;
        };
        add_action( 'yaymatik_due_changed', $listen, 1, 5 );
        $expiring           = Acme_Rewards::instance()->give_expiring( 0, '2031-03-01' );
        $state['rewards'][] = $expiring;
        $said               = [];
        foreach ( [ "extend {$expiring} 2031-03-05", "extend {$expiring} 2031-03-09 --no-report", "use {$expiring}" ] as $command ) {
            $said[] = trim(
                (string) WP_CLI::runcommand(
                    "acme-rewards {$command}",
                    [
                        'return' => true,
                        'launch' => false,
                    ]
                )
            );
        }
        remove_action( 'yaymatik_due_changed', $listen, 1 );
        $GLOBALS['wpdb']->delete( Acme_Rewards::expiry_table(), [ 'reward_id' => $expiring ] );
        $hook  = [ 'acme_rewards_reward_expires', (string) $expiring ];
        $lines = [ "Reward {$expiring} now expires 2031-03-05.", "Reward {$expiring} now expires 2031-03-09 (not reported).", "Reward {$expiring} used." ];
        $ok( [ $hook, $hook ] === $reported && $lines === $said, 'due changes: extend and use fire yaymatik_due_changed( trigger, reward id ), extend --no-report doesn\'t: ' . count( $reported ) . ' report(s); ' . implode( ' ', $said ) );

        // 2. Run, set up here: a customer, a design, three workflows. The email is sent by the background job (phase `sent`).
        yaymatik_check_remove_workflows( CHECK_EXT_PREFIX );
        $customer = wp_insert_user(
            [
                'user_login' => 'acme-check-' . wp_rand(),
                'user_email' => CHECK_EXT_EMAIL,
                'user_pass'  => wp_generate_password(),
                'first_name' => 'Ann',
                'role'       => 'customer',
            ]
        );
        $design   = wp_insert_post(
            [
                'post_type'    => Acme_Rewards::DESIGN,
                'post_status'  => 'publish',
                'post_title'   => 'Check extension design',
                'post_content' => '<p>Balance: {{ customer.acme_rewards_points }}</p>',
            ]
        );
        $email    = [
            'subject'   => 'Hi {{ customer.first_name }}, +{{ trigger.points }} points',
            'design_id' => (string) $design,
        ];
        $create   = function ( string $name, array $graph ) use ( $rest ) {
            return (int) ( $rest(
                'POST',
                'workflows',
                [
                    'name'  => CHECK_EXT_PREFIX . " {$name} (temporary)",
                    'graph' => $graph,
                ]
            )->get_data()['id'] ?? 0 );
        };
        $points   = $line( $node( 't', 'trigger', 0, 'acme_rewards_points_earned' ), $node( 'add', 'action', 170, 'acme_rewards_add_points', [ 'points' => 5 ] ), $node( 'mail', 'action', 340, 'acme_rewards_send_email', $email ) );
        $state    = [
            'customer' => (int) $customer,
            'design'   => (int) $design,
            'since'    => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) ),
            'points'   => $create( 'points', $points ),
            'parked'   => $create( 'parked', $points ),
            'paid'     => $create(
                'order paid',
                $line(
                    $node( 't', 'trigger', 0, 'order_paid' ),
                    $node( 'add', 'action', 170, 'acme_rewards_add_points', [ 'points' => 10 ] ),
                    $node(
                        'note',
                        'action',
                        340,
                        'add_order_note',
                        [
                            'type' => 'private',
                            'note' => 'Check extension: W3 ran',
                        ]
                    )
                )
            ),
        ];
        // "points" sends Acme's own points email too, so the owner hands it over on Activate: the customer gets one email.
        foreach ( [ 'points', 'paid' ] as $key ) {
            $activated = $rest( 'POST', "workflows/{$state[ $key ]}/activate", [ 'handOver' => 'points' === $key ? [ 'acme_rewards_points_email' ] : [] ] );
            $ok( 200 === $activated->get_status(), "run: workflow \"{$key}\" activates" );
        }
        $ok( [ 'acme_rewards_points_email' ] === WorkflowStore::find( $state['points'] )['settings']['replaces'], 'handover: Activate hands Acme\'s points email to the workflow' );
        $ok( YayMatik::is_replaced( 'acme_rewards_points_email' ), 'handover: is_replaced() is true, so Acme doesn\'t send its own' );

        // Upgrade: Acme's link makes a draft from its settings.
        $upgrade = $rest( 'POST', 'workflows/upgrade', [ 'feature' => 'acme_rewards_points_email' ] );
        $draft   = (array) $upgrade->get_data();
        $ok( 201 === $upgrade->get_status() && 'inactive' === ( $draft['status'] ?? '' ) && [ 'acme_rewards_points_earned', 'acme_rewards_send_email' ] === array_map( fn( $n ) => $n['data']['block'], $draft['graph']['nodes'] ?? [] ), 'upgrade: a draft copied from Acme\'s settings' );
        $ok( 0 === strpos( YayMatik::upgrade_url( 'acme_rewards_points_email' ), admin_url( 'admin.php?page=yaymatik#/workflows/upgrade/' ) ), 'upgrade: Acme\'s link goes to the upgrade page' );
        $ok( ! empty( $draft['handovers'][0]['ideas'] ) && ! $draft['handovers'][0]['handedOver'], 'upgrade: the draft shows Acme\'s ideas and hands nothing over' );
        if ( ! empty( $draft['id'] ) ) {
            $rest( 'DELETE', "workflows/{$draft['id']}" );
        }
        $state['graph'] = md5( (string) wp_json_encode( WorkflowStore::find( $state['points'] )['graph'] ) );

        // The editor URL is built through REST, on this site's origin.
        $editor = $rest(
            'POST',
            "workflows/{$state['points']}/editor",
            [
                'nodeId' => 'mail',
                'config' => $email,
            ]
        );
        $url    = (string) ( $editor->get_data()['url'] ?? '' );
        $ok( 200 === $editor->get_status() && 0 === strpos( $url, admin_url( 'admin.php?page=acme-rewards-designer' ) ) && false !== strpos( $url, "design={$design}" ), 'editor: REST builds the designer URL for the step\'s design' );
        // Only Acme's designer URL moves to another site; core's admin_url() stays.
        $elsewhere = fn( $url, $path ) => 0 === strpos( (string) $path, 'admin.php?page=acme-rewards-designer' ) ? 'https://elsewhere.example/wp-admin/' . $path : $url;
        add_filter( 'admin_url', $elsewhere, 10, 2 );
        $refused   = 400 === $rest(
            'POST',
            "workflows/{$state['points']}/editor",
            [
                'nodeId' => 'mail',
                'config' => $email,
            ]
        )->get_status();
        $noted     = array_filter( Diagnostics::recent( 1 ), fn( $entry ) => 'acme_rewards' === $entry['module'] && 'editor url' === $entry['callback'] );
        $ok( $refused && $noted, 'editor: a URL on another origin than the admin\'s is refused, with a diagnostic' );
        remove_filter( 'admin_url', $elsewhere, 10 );

        // Fire: earn() calls yaymatik_fire behind Acme's hourly throttle; the run is queued at once, not run.
        delete_transient( 'acme_ym_' . $customer );
        Acme_Rewards::instance()->earn( (int) $customer, 25 );
        Runtime::dispatcher()->flush();
        $ok( 1 === count( $runs_of( $state['points'], $state['since'] ) ), 'run: earn() starts one run' );
        // Acme's own throttle off again: in the run, Add reward points fires the trigger once more, and only YayMatik's loop guard stops it.
        delete_transient( 'acme_ym_' . $customer );
        break;

    case 'sent':
        $runs = $runs_of( (int) $state['points'], (int) $state['since'] );
        $run  = $runs ? RunStore::find( $runs[0] ) : null;
        $ok( (bool) get_transient( 'acme_ym_' . $state['customer'] ), 'loop guard: in the run, Add reward points fired the trigger again (its throttle is set again)' );
        $ok( 1 === count( $runs ), 'loop guard: still one run' );
        delete_transient( 'acme_ym_' . $state['customer'] );
        $ok( 'completed' === ( $run['status'] ?? null ), 'run: Completed after the background job' );
        $done = $run ? $steps( (int) $run['id'] ) : [];
        $ok( 'completed' === ( $done['add']['status'] ?? null ) && 30 === (int) ( $done['add']['output']['balance'] ?? 0 ), 'run: Add reward points output balance 30 (25 + 5)' );
        $ok( strtolower( CHECK_EXT_EMAIL ) === ( $done['mail']['output']['to'] ?? null ), 'run: the email step outputs to = the customer (run detail "Sent to …")' );
        $ok( '25' === (string) ( $run['scope']['trigger']['points'] ?? '' ), 'run: the fact points = 25 is in the run\'s trigger scope' );

        $log   = is_file( (string) ( $args[1] ?? '' ) ) ? file( $args[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : [];
        $mails = array_values( array_filter( array_map( 'json_decode', (array) $log ), fn( $mail ) => $mail && CHECK_EXT_EMAIL === $mail->to ) );
        $mail  = $mails[0] ?? null;
        $ok( 1 === count( $mails ), 'mail: one email to the customer' );
        $ok( $mail && 0 === $mail->user && ! $mail->post, 'mail: built and sent with no logged-in user and no global $post (a background job)' );
        $ok( $mail && 'Hi Ann, +25 points' === $mail->subject, 'mail: merge tags rendered in the subject' );
        $ok( $mail && false !== strpos( $mail->message, '<h1>Hi Ann</h1>' ) && false !== strpos( $mail->message, 'Balance: 30' ), 'mail: the design with the customer\'s name and a merge tag in its body' );
        $ok( $mail && 1 === substr_count( $mail->message, 'yaymatik_unsub=' ) && false !== strpos( $mail->message, '>Unsubscribe</a>' ), 'mail: Acme\'s own unsubscribe link, once (no footer added)' );
        $ok( $mail && false === strpos( $mail->message, 'template_container' ), 'mail: Acme\'s whole document, not WooCommerce\'s wrapper' );
        $ok( $mail && 2 === count( preg_grep( '/^List-Unsubscribe(-Post)?:/i', $mail->headers ) ), 'mail: List-Unsubscribe and List-Unsubscribe-Post headers' );
        break;

    case 'off':
        $ok( ! isset( ModuleRegistry::modules()['acme_rewards'] ), 'off: Acme Rewards is deactivated' );
        $get   = $rest( 'GET', "workflows/{$state['parked']}" );
        $graph = $get->get_data()['graph'] ?? [];
        $ok( 200 === $get->get_status() && in_array( 'acme_rewards_send_email', array_column( array_column( $graph['nodes'] ?? [], 'data' ), 'block' ), true ), 'off: GET a workflow with Acme steps: 200, steps there' );
        $ok( 200 === $rest( 'PUT', "workflows/{$state['parked']}", [ 'graph' => $graph ] )->get_status(), 'off: saving it unchanged: 200' );
        $added            = $graph;
        $added['nodes'][] = $node( 'new', 'action', 510, 'acme_rewards_add_points', [ 'points' => 1 ] );
        $added['edges'][] = [
            'id'     => 'e-new',
            'source' => 'mail',
            'target' => 'new',
        ];
        $ok( 400 === $rest( 'PUT', "workflows/{$state['parked']}", [ 'graph' => $added ] )->get_status(), 'off: adding a new Acme step: 400' );
        $activate = $rest( 'POST', "workflows/{$state['parked']}/activate" );
        $ok( 400 === $activate->get_status() && in_array( 'missing_plugin', array_column( (array) ( $activate->get_data()['data']['errors'] ?? [] ), 'code' ), true ), 'off: activating it: 400 missing_plugin' );

        $order = wc_create_order( [ 'customer_id' => (int) $state['customer'] ] );
        $order->set_billing_email( CHECK_EXT_EMAIL );
        $order->save();
        $state['orders'][] = $order->get_id();
        $run               = yaymatik_check_run( (int) $state['paid'], 'order_paid', [ 'order_id' => $order->get_id() ] );
        $byid              = array_column( $run['steps'] ?? [], null, 'step_id' );
        $ok( 'completed' === ( $run['status'] ?? null ), 'off: an active "Order paid" workflow still completes' );
        $ok( 'skipped' === ( $byid['add']['status'] ?? null ) && 'Acme Rewards isn’t active.' === ( $byid['add']['error'] ?? null ), 'off: its Acme step is Skipped "Acme Rewards isn’t active."' );
        $ok( in_array( 'Check extension: W3 ran', array_column( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ), true ), 'off: the step after it ran (order note added)' );
        $check = HealthCheck::missing_plugin( WorkflowStore::all() );
        $named = array_column( $check['workflows'], 'name', 'id' );
        $ok( 0 === strpos( $named[ (string) $state['points'] ] ?? '', CHECK_EXT_PREFIX ) && 0 === strpos( $named[ (string) $state['paid'] ] ?? '', CHECK_EXT_PREFIX ) && ! isset( $named[ (string) $state['parked'] ] ), 'off: Health check missing_plugin lists the active Acme workflows by name, not the inactive one' );
        break;

    case 'on':
        $ok( isset( ModuleRegistry::modules()['acme_rewards'] ), 'on: Acme Rewards is active again' );
        $ok( 200 === $rest( 'POST', "workflows/{$state['parked']}/activate" )->get_status(), 'on: the parked workflow activates' );
        $order = wc_create_order( [ 'customer_id' => (int) $state['customer'] ] );
        $order->save();
        $state['orders'][] = $order->get_id();
        $run               = yaymatik_check_run( (int) $state['paid'], 'order_paid', [ 'order_id' => $order->get_id() ] );
        $byid              = array_column( $run['steps'] ?? [], null, 'step_id' );
        $ok( 'completed' === ( $run['status'] ?? null ) && 'completed' === ( $byid['add']['status'] ?? null ), 'on: the same path completes, Acme step included' );
        $ok( md5( (string) wp_json_encode( WorkflowStore::find( (int) $state['points'] )['graph'] ) ) === $state['graph'], 'on: nothing was rewritten (graph unchanged)' );
        break;

    case 'loop':
        // An extension action in a For each over orders acts on each item's customer, not the trigger's.
        $make                = function ( string $tag, float $total, string $status ) {
            $user  = wp_insert_user(
                [
                    'user_login' => 'acme-loop-' . $tag . wp_rand(),
                    'user_email' => "acme.loop.{$tag}." . wp_rand() . '@example.test',
                    'user_pass'  => wp_generate_password(),
                    'role'       => 'customer',
                ]
            );
            $order = wc_create_order( [ 'customer_id' => (int) $user ] );
            $order->set_total( $total );
            $order->set_status( $status );
            $order->save();
            return [ (int) $user, $order->get_id() ];
        };
        [ $ann, $ann_order ] = $make( 'a', 7771.37, 'on-hold' );
        [ $bao, $bao_order ] = $make( 'b', 7771.37, 'on-hold' );
        [ $cat, $cat_order ] = $make( 'c', 1.5, 'pending' );
        $state['loop_users'] = [ $ann, $bao, $cat ];
        $state['orders']     = array_merge( $state['orders'] ?? [], [ $ann_order, $bao_order, $cat_order ] );
        $in_loop             = fn( string $id, string $block, array $config ) => $node( $id, 'action', 0, $block, $config ) + [ 'parentId' => 'loop' ];
        $graph               = $line(
            $node( 't', 'trigger', 0, 'order_paid' ),
            $node(
                'get',
                'action',
                170,
                'get_orders',
                [
                    'match' => 'all',
                    'rules' => [
                        [
                            'field'     => 'order.status',
                            'operator'  => 'is',
                            'value'     => 'on-hold',
                            'valueType' => 'value',
                        ],
                        [
                            'field'     => 'order.total',
                            'operator'  => 'equal',
                            'value'     => '7771.37',
                            'valueType' => 'value',
                        ],
                    ],
                    'sort'  => 'desc',
                ]
            ),
            $node( 'loop', 'action', 340, 'for_each', [ 'source' => 'steps.get.orders' ] )
        );
        $graph['nodes'][]    = $in_loop( 'add', 'acme_rewards_add_points', [ 'points' => 4 ] );
        $graph['edges'][]    = [
            'id'           => 'e-body',
            'source'       => 'loop',
            'target'       => 'add',
            'sourceHandle' => 'body',
        ];
        $created             = $rest(
            'POST',
            'workflows',
            [
                'name'  => CHECK_EXT_PREFIX . ' loop (temporary)',
                'graph' => $graph,
            ]
        );
        $flow                = (int) ( $created->get_data()['id'] ?? 0 );
        $state['loop_flow']  = $flow;
        $ok( $flow > 0, 'loop: Add reward points in a For each over orders is a valid workflow' );
        $ok( 200 === $rest( 'POST', "workflows/{$flow}/activate" )->get_status(), 'loop: it activates' );
        $run  = yaymatik_check_run( $flow, 'order_paid', [ 'order_id' => $cat_order ] );
        $rows = array_values( array_filter( $run['steps'] ?? [], fn( $row ) => 'add' === $row['step_id'] ) );
        $ok( 'completed' === ( $run['status'] ?? null ) && 2 === count( $rows ), 'loop: the run completes with the step run once per order' );
        $balance = fn( int $user ) => (int) get_user_meta( $user, 'acme_points', true );
        $ok( 4 === $balance( $ann ) && 4 === $balance( $bao ), 'loop: each item\'s customer got the points' );
        $ok( 0 === $balance( $cat ), 'loop: the trigger order\'s customer got none' );
        break;

    case 'privacy':
        $redeemed      = $rest(
            'POST',
            'workflows',
            [
                'name'  => CHECK_EXT_PREFIX . ' reward (temporary)',
                'graph' => $line(
                    $node( 't', 'trigger', 0, 'acme_rewards_reward_redeemed' ),
                    $node(
                        'wait',
                        'action',
                        170,
                        'wait',
                        [
                            'delay' => [
                                'value' => 1,
                                'unit'  => 'days',
                            ],
                        ]
                    )
                ),
            ]
        );
        $flow          = (int) ( $redeemed->get_data()['id'] ?? 0 );
        $state['flow'] = $flow;
        $rest( 'POST', "workflows/{$flow}/activate" );
        $since  = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
        $reward = Acme_Rewards::instance()->redeem( (int) $state['customer'], 'Free shipping', 20 );
        Runtime::dispatcher()->flush();
        $runs  = $runs_of( $flow, $since );
        $about = $runs ? RunStore::find( $runs[0] ) : null;
        $ok( "acme_rewards_reward:{$reward}" === ( $about['subject'] ?? null ), 'privacy: "Reward redeemed" starts a run about acme_rewards_reward:<id>' );
        $items = array_column( PersonalData::get_instance()->export( CHECK_EXT_EMAIL, 1 )['data'], 'item_id' );
        $ok( $about && in_array( 'yaymatik-run-' . $about['id'], $items, true ), 'privacy: export for the customer lists that run (privacy_subjects)' );
        $state['rewards'][] = $reward;

        // A guest known only by email: export and erase by that email find the run. The other workflows on
        // the trigger are off, so no run of theirs is queued for the guest.
        foreach ( [ 'points', 'parked' ] as $other ) {
            $rest( 'POST', "workflows/{$state[ $other ]}/deactivate" );
        }
        $guest               = $rest(
            'POST',
            'workflows',
            [
                'name'  => CHECK_EXT_PREFIX . ' guest (temporary)',
                'graph' => $line(
                    $node( 't', 'trigger', 0, 'acme_rewards_points_earned' ),
                    $node(
                        'wait',
                        'action',
                        170,
                        'wait',
                        [
                            'delay' => [
                                'value' => 1,
                                'unit'  => 'days',
                            ],
                        ]
                    )
                ),
            ]
        );
        $state['guest_flow'] = (int) ( $guest->get_data()['id'] ?? 0 );
        $rest( 'POST', "workflows/{$state['guest_flow']}/activate" );
        do_action(
            'yaymatik_fire',
            'acme_rewards_points_earned',
            [
                'email'  => strtoupper( CHECK_EXT_GUEST ),
                'points' => 5,
            ]
        );
        Runtime::dispatcher()->flush();
        $runs  = $runs_of( $state['guest_flow'], $since );
        $guest = $runs ? RunStore::find( $runs[0] ) : null;
        $ok( 1 === count( $runs ) && TriggerClaimStore::email_key( CHECK_EXT_GUEST ) === ( $guest['subject'] ?? null ) && ! $runs_of( (int) $state['points'], $since ), 'privacy: an email-only payload starts one run about email:<sha256>' );
        if ( $guest ) {
            Runtime::worker()->run( (int) $guest['id'] );
        }
        $label = $rest( 'GET', "workflows/{$state['guest_flow']}/runs" )->get_data()['items'][0]['subjectLabel'] ?? null;
        $ok( CHECK_EXT_GUEST === $label, 'privacy: Workflow runs labels it with the guest\'s email (' . wp_json_encode( $label ) . ')' );
        $items = array_column( PersonalData::get_instance()->export( CHECK_EXT_GUEST, 1 )['data'], 'item_id' );
        $ok( $guest && in_array( 'yaymatik-run-' . $guest['id'], $items, true ), 'privacy: export for the guest\'s email lists that run' );
        PersonalData::get_instance()->erase( CHECK_EXT_GUEST, 1 );
        $erased  = $guest ? RunStore::find( (int) $guest['id'] ) : null;
        $indexed = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', Schema::table( Schema::RUN_EMAILS ), (int) ( $guest['id'] ?? 0 ) ) );
        $ok( $erased && false === strpos( (string) wp_json_encode( $erased['scope'] ), CHECK_EXT_GUEST ) && 'email:[deleted]' === $erased['subject'] && 0 === $indexed, 'privacy: erase by that email removes it and its hash from the run, and from the index' );
        $label = $rest( 'GET', "workflows/{$state['guest_flow']}/runs" )->get_data()['items'][0]['subjectLabel'] ?? null;
        $ok( 'Guest customer' === $label, 'privacy: after the erase Workflow runs reads "Guest customer"' );
        break;

    case 'handover':
        // Turned off, the workflow gives the email back at once; on again, it takes it again.
        $rest( 'POST', "workflows/{$state['points']}/deactivate" );
        $ok( ! YayMatik::is_replaced( 'acme_rewards_points_email' ), 'handover: turned off, Acme sends its own email again' );
        $ok( false === YayMatik::handover( 'acme_rewards_points_email' )['replaced'] && 1 === count( YayMatik::handover( 'acme_rewards_points_email' )['workflows'] ), 'handover: handover() shows the workflow, off' );
        $rest( 'POST', "workflows/{$state['points']}/activate" );
        $ok( YayMatik::is_replaced( 'acme_rewards_points_email' ), 'handover: on again, the workflow sends it again' );
        $back = $rest(
            'POST',
            "workflows/{$state['points']}/handover",
            [
                'feature'  => 'acme_rewards_points_email',
                'handOver' => false,
            ]
        );
        $ok( 200 === $back->get_status() && ! YayMatik::is_replaced( 'acme_rewards_points_email' ), 'handover: given back to Acme' );
        break;

    case 'measures':
        $dir   = WP_PLUGIN_DIR . '/acme-rewards';
        $code  = (string) file_get_contents( $dir . '/acme-rewards.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $lines = 0;
        foreach ( glob( $dir . '/*.php' ) as $file ) {
            $lines += count( file( $file ) );
        }
        preg_match( '/function register\( \$registrar \) \{(.*?)\n    \}\n/s', $code, $register );
        $calls = [];
        preg_match_all( '/\$(?:registrar|module|run|customer)->([a-z_]+)\(/', $code, $found );
        foreach ( $found[1] as $method ) {
            $calls[ $method ] = true;
        }
        preg_match_all( "/'([a-z_]+)'\s*=>/", $register[1] ?? '', $keys );
        echo 'MEASURE example plugin: ', (int) $lines, ' lines in ', count( glob( $dir . '/*.php' ) ), ' PHP files (', count( explode( "\n", $register[1] ?? '' ) ), " lines in register())\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo 'MEASURE public API used: hooks yaymatik_register, yaymatik_fire; methods ', implode( ', ', array_keys( $calls ) ), ' (', count( $calls ), ")\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo 'MEASURE declaration keys used in register(): ', count( array_unique( $keys[1] ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        break;

    case 'shutdown-report':
        // A plugin that saves its items in its own shutdown handler reports after most of WordPress's: at priority 20 here.
        $flow = WorkflowStore::create(
            CHECK_EXT_PREFIX . ' reported at shutdown (temporary)',
            [
                'nodes' => [
                    [
                        'id'       => 'trigger',
                        'kind'     => 'trigger',
                        'position' => [
                            'x' => 0,
                            'y' => 0,
                        ],
                        'data'     => [
                            'block'  => 'acme_rewards_reward_expires',
                            'config' => (object) [],
                            'due'    => [
                                'when' => 'before',
                                'days' => 3,
                            ],
                        ],
                    ],
                    [
                        'id'       => 'wait',
                        'kind'     => 'action',
                        'position' => [
                            'x' => 0,
                            'y' => 100,
                        ],
                        'data'     => [
                            'block'  => 'wait',
                            'config' => [
                                'delay' => [
                                    'value' => 1,
                                    'unit'  => 'days',
                                ],
                            ],
                        ],
                    ],
                ],
                'edges' => [
                    [
                        'id'     => 'e1',
                        'source' => 'trigger',
                        'target' => 'wait',
                    ],
                ],
            ]
        );
        $flow = is_array( $flow ) ? (int) $flow['id'] : 0;
        $ok( $flow && true === WorkflowStore::activate( $flow ), 'shutdown report: a Reward expires workflow activates' );
        $reward = Acme_Rewards::instance()->give_expiring( 1, '2031-03-01' );
        $GLOBALS['wpdb']->insert(
            RunStore::table(),
            [
                'workflow_id' => $flow,
                'version_id'  => 0,
                'trigger_id'  => 'acme_rewards_reward_expires',
                'status'      => RunStore::STATUS_WAITING,
                'wait_until'  => '2031-02-26 08:00:00',
                'started_at'  => current_time( 'mysql', true ),
            ]
        );
        $run = (int) $GLOBALS['wpdb']->insert_id;
        $ok( $run && DueRunStore::link( $run, $flow, DueRunStore::hash( 'acme_rewards_reward_expires', (string) $reward ), '2031-03-01' ), 'shutdown report: a waiting run is linked to the reward' );
        $state['shutdown'] = [
            'flow'   => $flow,
            'run'    => $run,
            'reward' => $reward,
        ];
        add_action(
            'shutdown',
            function () use ( $reward ) {
                do_action( 'yaymatik_due_changed', 'acme_rewards_reward_expires', (string) $reward );
            },
            20
        );
        break;

    case 'shutdown-check':
        $mine = (array) ( $state['shutdown'] ?? [] );
        $jobs = array_values(
            array_filter(
                as_get_scheduled_actions(
                    [
                        'hook'     => DueChangeJob::HOOK,
                        'status'   => 'pending',
                        'per_page' => -1,
                    ]
                ),
                fn( $action ) => 'acme_rewards_reward_expires' === ( $action->get_args()[0] ?? '' ) && in_array( (string) ( $mine['reward'] ?? '' ), (array) ( $action->get_args()[1] ?? [] ), true )
            )
        );
        $ok( 1 === count( $jobs ), 'shutdown report: a report fired from a shutdown callback at priority 20 queues one change job (' . count( $jobs ) . ')' );
        foreach ( $jobs as $action ) {
            as_unschedule_action( DueChangeJob::HOOK, $action->get_args(), $action->get_group() );
        }
        RunStore::delete_with_steps( [ (int) ( $mine['run'] ?? 0 ) ] );
        $GLOBALS['wpdb']->delete( Acme_Rewards::expiry_table(), [ 'reward_id' => (int) ( $mine['reward'] ?? 0 ) ] );
        wp_delete_post( (int) ( $mine['reward'] ?? 0 ), true );
        unset( $state['shutdown'] );
        break;

    case 'yearly':
        // A birthday edit reports through yaymatik_due_changed with the trigger and the customer; --no-report doesn't.
        require_once __DIR__ . '/lib/due-dev.php';
        $others = [];
        foreach ( YAYMATIK_DUE_TRIGGERS as $due_trigger ) {
            foreach ( WorkflowStore::active_for_trigger( $due_trigger ) as $other ) {
                if ( 0 !== strpos( (string) $other['name'], CHECK_EXT_PREFIX ) ) {
                    $others[] = $other['id'];
                }
            }
        }
        if ( $others ) {
            $ok( false, 'yearly: no other active due-date workflow (' . implode( ', ', $others ) . '): run ./run.sh due-reset first' );
            break;
        }
        $tag    = wp_rand();
        $person = wp_insert_user(
            [
                'user_login' => 'acme-check-y-' . $tag,
                'user_email' => "acme.check.y.{$tag}@example.test",
                'user_pass'  => wp_generate_password(),
                'role'       => 'customer',
            ]
        );
        if ( is_wp_error( $person ) ) {
            $ok( false, 'yearly: a customer is created (' . $person->get_error_message() . ')' );
            break;
        }
        $state['yearly_user'] = $person;
        update_option( CHECK_EXT_STATE, $state, false );
        $login    = (string) get_userdata( $person )->user_login;
        $reported = [];
        $listen   = function ( ...$hook_args ) use ( &$reported ) {
            $reported[] = $hook_args;
        };
        add_action( 'yaymatik_due_changed', $listen, 1, 5 );
        $said = [];
        foreach ( [ "birthday {$login} 03-10", "birthday {$login} 03-12 --no-report", "member {$login} 2020-05-20" ] as $command ) {
            $said[] = trim(
                (string) WP_CLI::runcommand(
                    "acme-rewards {$command}",
                    [
                        'return' => true,
                        'launch' => false,
                    ]
                )
            );
        }
        remove_action( 'yaymatik_due_changed', $listen, 1 );
        $lines = [ "Customer {$person} has a birthday on 03-10.", "Customer {$person} has a birthday on 03-12 (not reported).", "Customer {$person} is a member since 2020-05-20." ];
        $ok( [ [ 'acme_rewards_birthday', (string) $person ], [ 'acme_rewards_member_anniversary', (string) $person ] ] === $reported && $lines === $said, 'yearly: birthday and member fire yaymatik_due_changed( trigger, customer id ), birthday --no-report doesn\'t: ' . count( $reported ) . ' report(s); ' . implode( ' ', $said ) );

        // The anniversary's sweep gives the run the years since the base year.
        $flow = WorkflowStore::create(
            CHECK_EXT_PREFIX . ' membership anniversary (temporary)',
            $line(
                [
                    'id'       => 'trigger',
                    'kind'     => 'trigger',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => 'acme_rewards_member_anniversary',
                        'config' => (object) [],
                        'due'    => [ 'when' => 'on' ],
                    ],
                ],
                $node(
                    'wait',
                    'action',
                    100,
                    'wait',
                    [
                        'delay' => [
                            'value' => 1,
                            'unit'  => 'days',
                        ],
                    ]
                )
            )
        );
        $flow = is_array( $flow ) ? (int) $flow['id'] : 0;
        $ok( $flow && true === WorkflowStore::activate( $flow ), 'yearly: a Membership anniversary workflow activates' );
        $swept = [];
        foreach ( YAYMATIK_DUE_TRIGGERS as $due_trigger ) {
            $swept[ $due_trigger ] = get_option( DueSweep::SWEPT . $due_trigger );
        }
        update_option( DueSweep::SWEPT . 'acme_rewards_member_anniversary', '2031-05-19', false );
        $started = yaymatik_due_dev_sweep( yaymatik_due_dev_runtime( yaymatik_due_dev_time( '2031-05-20' ) ) );
        $mine    = array_values( array_filter( $started, fn( $id ) => (string) ( RunStore::find( $id )['scope']['trigger']['due_item'] ?? '' ) === (string) $person ) );
        $trigger = $mine ? (array) RunStore::find( $mine[0] )['scope']['trigger'] : [];
        $ok( 1 === count( $mine ) && '2031-05-20' === ( $trigger['due_date'] ?? '' ) && 11 === ( $trigger['due_years'] ?? null ), 'yearly: the sweep of 2031-05-20 starts the anniversary run with trigger.due_date ' . ( $trigger['due_date'] ?? 'none' ) . ' and trigger.due_years ' . wp_json_encode( $trigger['due_years'] ?? null ) );

        RunStore::delete_with_steps( $started );
        $GLOBALS['wpdb']->delete( Schema::table( Schema::TRIGGER_CLAIMS ), [ 'workflow_id' => $flow ] );
        WorkflowStore::deactivate( $flow );
        WorkflowStore::delete( $flow );
        foreach ( $swept as $due_trigger => $day ) {
            false === $day ? delete_option( DueSweep::SWEPT . $due_trigger ) : update_option( DueSweep::SWEPT . $due_trigger, $day, false );
        }
        $GLOBALS['wpdb']->delete( Acme_Rewards::dates_table(), [ 'user_id' => $person ] );
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( $person );
        unset( $state['yearly_user'] );
        break;

    case 'cleanup':
        // Only this check's runs: its workflows' and its orders', after the setup.
        $mine = array_values( array_filter( array_map( 'intval', [ $state['points'] ?? 0, $state['parked'] ?? 0, $state['paid'] ?? 0, $state['flow'] ?? 0, $state['guest_flow'] ?? 0, $state['loop_flow'] ?? 0 ] ) ) );
        $runs = isset( $state['since'] ) && $mine ? yaymatik_check_remove_runs( (int) $state['since'], $mine, $state['orders'] ?? [] ) : [
            'runs' => 0,
            'jobs' => 0,
        ];
        $left = yaymatik_check_remove_workflows( CHECK_EXT_PREFIX );
        foreach ( $state['orders'] ?? [] as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $order->delete( true );
            }
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ( $state['loop_users'] ?? [] as $user_id ) {
            wp_delete_user( (int) $user_id );
        }
        if ( ! empty( $state['yearly_user'] ) ) {
            $GLOBALS['wpdb']->delete( Acme_Rewards::dates_table(), [ 'user_id' => (int) $state['yearly_user'] ] );
            wp_delete_user( (int) $state['yearly_user'] );
        }
        foreach ( array_merge( [ (int) ( $state['design'] ?? 0 ) ], $state['rewards'] ?? [] ) as $post_id ) {
            wp_delete_post( (int) $post_id, true );
        }
        if ( ! empty( $state['customer'] ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            delete_transient( 'acme_ym_' . $state['customer'] );
            wp_delete_user( (int) $state['customer'] );
        }
        // The editor check's own diagnostic; Acme's real ones stay.
        update_option( Diagnostics::OPTION, array_values( array_filter( (array) get_option( Diagnostics::OPTION, [] ), fn( $entry ) => ! ( 'acme_rewards' === ( $entry['module'] ?? '' ) && 'editor url' === ( $entry['callback'] ?? '' ) ) ) ), true );
        delete_option( CHECK_EXT_STATE );
        $ok( [] === $left && 0 === $runs['runs'] && 0 === $runs['jobs'] && ! get_user_by( 'email', CHECK_EXT_EMAIL ), 'cleanup: no workflow, run, job or customer left' );
        exit( $fails ? 1 : 0 );
}

update_option( CHECK_EXT_STATE, $state, false );
exit( $fails ? 1 : 0 );
