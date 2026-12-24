<?php
/**
 * Tags on a real site (wp-cli). `store`: tables, tag rows and their suffix rules, customer links, the user delete;
 * `orders <store>`: order links and every order delete path on the current order store; `actions <store>`: the four tag
 * actions on an account, a guest and an order, and a test run that writes nothing; `trigger`: Customer tag added from the
 * action, its subjects, and two workflows that add each other's tags; `rest`: the Tags page's routes for an admin and a shop
 * manager, usage in live and draft graphs, delete; `privacy`: export and erase through the exporter and eraser WordPress
 * lists; `filters <store>`: Get orders and
 * Get customers tag rules equal the run's read; `customers <label>`: the customer rules only, with their EXPLAIN (run with
 * `wp_users` in another collation); `box-prepare <store>`, `box-check <store> <order> <keys>` and `box-done`: an order, a shop
 * manager and a customer for the order box's real form save, which check-tags.sh posts from the host; `users-collation [<collation>]`: prints the users table's collation, converted first when
 * one is given; `bench`: EXPLAIN of the three customer queries on 20,000 accounts and 50,000 links.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Data\Operators;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Query\WpdbRunner;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Core\Tags\TagStore;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_TAGS_PREFIX = 'check-tags';

global $wpdb;
$mode  = (string) ( $args[0] ?? 'store' );
$store = (string) ( $args[1] ?? '' );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails, $store ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $store ? "[{$store}] " : '', $what, "\n";
    $fails += $pass ? 0 : 1;
};
$links = Schema::table( Schema::TAG_LINKS );
$tags  = Schema::table( Schema::TAGS );
// Rows of one object, whatever the tag.
$count = fn( string $type, int $id, string $email = '' ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND email = %s', $links, $type, $id, $email ) );
$email = fn( string $who ) => CHECK_TAGS_PREFIX . "-{$who}@example.test";
$user  = function ( string $who ) use ( $email ): int {
    $id = wp_insert_user(
        [
            'user_login' => CHECK_TAGS_PREFIX . '-' . $who,
            'user_email' => $email( $who ),
            'user_pass'  => wp_generate_password(),
            'role'       => 'customer',
        ]
    );
    return is_wp_error( $id ) ? 0 : (int) $id;
};
$order = function ( string $who, int $customer = 0 ) use ( $email ): WC_Order {
    $order = wc_create_order( [ 'customer_id' => $customer ] );
    $order->set_billing_email( $email( $who ) );
    $order->save();
    return $order;
};
$fired = [];
add_action(
    TagStore::ADDED_HOOK,
    function ( array $event ) use ( &$fired ) {
        $fired[] = $event;
    }
);
$cleanup = function () use ( $wpdb, $tags, $email ) {
    // Deleting a workflow keeps its runs: this check's go first, with their jobs.
    $flows = array_map( 'intval', array_column( array_filter( WorkflowStore::all(), fn( array $flow ) => 0 === strpos( (string) $flow['name'], 'Check tags:' ) ), 'id' ) );
    $made  = $flows ? array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . RunStore::table() . ' WHERE workflow_id IN (' . implode( ',', $flows ) . ')' ) ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are ints.
    foreach ( $made as $run_id ) {
        as_unschedule_all_actions( YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue::HOOK, [ $run_id ], YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue::GROUP );
    }
    if ( $made ) {
        $in = implode( ',', $made );
        foreach ( [
            Schema::RUN_STEPS  => 'run_id',
            Schema::RUN_EMAILS => 'run_id',
            Schema::RUNS       => 'id',
        ] as $name => $column ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$column} IN ({$in})", Schema::table( $name ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column, ids are ints.
        }
    }
    yaymatik_check_remove_workflows( 'Check tags:' );
    $bench = $wpdb->esc_like( CHECK_TAGS_PREFIX . '-bench-' ) . '%';
    $wpdb->query( $wpdb->prepare( 'DELETE m FROM %i m JOIN %i u ON u.ID = m.user_id WHERE u.user_login LIKE %s', $wpdb->usermeta, $wpdb->users, $bench ) );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_login LIKE %s', $wpdb->users, $bench ) );
    foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT tag_key FROM %i WHERE tag_key LIKE %s', $tags, $wpdb->esc_like( CHECK_TAGS_PREFIX ) . '%' ) ) as $key ) {
        TagStore::delete( (string) $key );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( get_users( [ 'search' => CHECK_TAGS_PREFIX . '-*' ] ) as $left ) {
        wp_delete_user( $left->ID );
    }
    foreach ( wc_get_orders(
        [
            'billing_email' => $email( 'order' ),
            'limit'         => -1,
        ]
    ) as $left ) {
        $left->delete( true );
    }
};

if ( 0 === strpos( $mode, 'box-' ) ) {
    // Kept across calls: the host posts the form between them.
    $box_email = CHECK_TAGS_PREFIX . '-box@example.test';
    if ( 'box-prepare' === $mode ) {
        $cookie = function ( int $user_id ): string {
            $expires = time() + HOUR_IN_SECONDS;
            $token   = WP_Session_Tokens::get_instance( $user_id )->create( $expires );
            return AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user_id, $expires, 'auth', $token ) ) . '; '
                . LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token ) );
        };
        $people = [];
        foreach ( [
            'manager' => 'shop_manager',
            'nocap'   => 'customer',
        ] as $who => $role ) {
            $found          = get_user_by( 'login', CHECK_TAGS_PREFIX . "-box-{$who}" );
            $people[ $who ] = $found ? (int) $found->ID : (int) wp_insert_user(
                [
                    'user_login' => CHECK_TAGS_PREFIX . "-box-{$who}",
                    'user_email' => CHECK_TAGS_PREFIX . "-box-{$who}@example.test",
                    'user_pass'  => wp_generate_password(),
                    'role'       => $role,
                ]
            );
        }
        $order = wc_create_order();
        $order->set_billing_email( $box_email );
        $order->set_status( 'processing' );
        $order->save();
        foreach ( [ 'Check tags VIP', 'Check tags Rush' ] as $name ) {
            TagStore::add_order( $order->get_id(), TagStore::find_or_create( $name ) );
        }
        $url = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
            ? admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->get_id() )
            : admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' );
        echo 'INFO order=', $order->get_id(), "\n", 'INFO url=', $url, "\n", 'INFO manager=', $cookie( $people['manager'] ), "\n", 'INFO nocap=', $cookie( $people['nocap'] ), "\n";
    } elseif ( 'box-check' === $mode ) {
        $want = '' === (string) ( $args[3] ?? '' ) || '-' === $args[3] ? [] : explode( ',', (string) $args[3] );
        $have = array_keys( TagStore::order_tags( (int) ( $args[2] ?? 0 ) ) );
        sort( $want );
        sort( $have );
        $list = fn( array $keys ) => $keys ? implode( ',', $keys ) : 'none';
        echo ( $want === $have ? 'PASS ' : 'FAIL ' ), "[{$store}] order tags are ", $list( $have ), ' (want ', $list( $want ), ")\n";
    } else {
        foreach ( wc_get_orders(
            [
                'billing_email' => $box_email,
                'limit'         => -1,
            ]
        ) as $left ) {
            $left->delete( true );
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ( [ 'manager', 'nocap' ] as $who ) {
            $found = get_user_by( 'login', CHECK_TAGS_PREFIX . "-box-{$who}" );
            if ( $found ) {
                wp_delete_user( $found->ID );
            }
        }
        foreach ( [ 'check-tags-vip', 'check-tags-rush', 'check-tags-fragile' ] as $key ) {
            TagStore::delete( $key );
        }
    }
    return;
}

if ( 'users-collation' === $mode ) {
    if ( preg_match( '/^[a-z0-9]+_[a-z0-9_]+$/', $store ) ) {
        $wpdb->query( "ALTER TABLE {$wpdb->users} CONVERT TO CHARACTER SET " . strstr( $store, '_', true ) . " COLLATE {$store}" );
    }
    echo 'collation=', $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->users ) ), "\n";
    return;
}

$cleanup();
try {
    if ( 'store' === $mode ) {
        $ok( Schema::tags_ready(), 'tags are ready (DB ' . get_option( 'yaymatik_db_version' ) . ')' );
        foreach ( [ $tags, $links ] as $table ) {
            $ok( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), "{$table} exists" );
        }

        // Names, keys and the suffix rules.
        $vip = TagStore::find_or_create( 'Check tags VIP' );
        $ok( ! is_wp_error( $vip ) && 'check-tags-vip' === $vip['tag_key'], 'a name makes its key' );
        $same = TagStore::find_or_create( '  check TAGS   vip ' );
        $ok( ! is_wp_error( $same ) && $same['id'] === $vip['id'] && 'Check tags VIP' === $same['name'], 'another spelling finds it; the first spelling stays' );
        $accents = TagStore::find_or_create( 'Check tags Đại lý' );
        $plain   = TagStore::find_or_create( 'check tags dai ly' );
        $ok( ! is_wp_error( $plain ) && $plain['id'] === $accents['id'] && 'check-tags-dai-ly' === $accents['tag_key'], 'accents-only differences are one tag' );
        $plus = TagStore::find_or_create( 'Check tags A+' );
        $bare = TagStore::find_or_create( 'Check tags A' );
        $ok( ! is_wp_error( $plus ) && ! is_wp_error( $bare ) && $plus['id'] !== $bare['id'] && 'check-tags-a' === $bare['tag_key'], 'a symbol makes another tag: "A" next to "A+" is new (' . ( $plus['tag_key'] ?? '' ) . ', ' . ( $bare['tag_key'] ?? '' ) . ')' );
        $gold = TagStore::rename( 'check-tags-vip', 'Check tags Gold' );
        $ok( ! is_wp_error( $gold ) && 'Check tags Gold' === $gold['name'] && 'check-tags-vip' === $gold['tag_key'], 'rename keeps the key' );
        $vip2 = TagStore::find_or_create( 'Check tags VIP' );
        $ok( ! is_wp_error( $vip2 ) && 'check-tags-vip-2' === $vip2['tag_key'], 'a new tag named like the renamed one gets key -2 (' . ( $vip2['tag_key'] ?? '' ) . ')' );
        $taken = TagStore::rename( 'check-tags-vip-2', 'check tags gold' );
        $ok( is_wp_error( $taken ) && 409 === $taken->get_error_data()['status'], 'rename to a held name is 409' );
        $ok( ! is_wp_error( TagStore::rename( 'check-tags-vip-2', 'CHECK TAGS VIP' ) ), 'a case change of its own name is allowed' );
        $ok( TagStore::delete( 'check-tags-vip' ) && null === TagStore::find( 'check-tags-vip' ), 'delete' );
        $again = TagStore::ensure( 'check-tags-vip', 'Check tags VIP' );
        $ok( ! is_wp_error( $again ) && 'check-tags-vip' === $again['tag_key'] && 'Check tags VIP (2)' === $again['name'], 'a deleted key comes back with its key and a suffixed name (' . ( $again['name'] ?? '' ) . ')' );
        $ok( TagStore::ensure( 'check-tags-vip', 'Other' )['id'] === $again['id'], 'once it exists, the stored name is not used again' );
        $long = 'Check tags ' . str_repeat( 'x', 89 );
        TagStore::find_or_create( $long );
        $short = TagStore::ensure( 'check-tags-long', $long );
        $ok( ! is_wp_error( $short ) && 100 === mb_strlen( $short['name'] ) && ' (2)' === mb_substr( $short['name'], -4 ), 'a 100-character name with a suffix stays within 100' );

        // Customers: an account reads its own links and its account email's, a guest its billing email's.
        $ann = $user( 'ann' );
        $ok( $ann > 0, 'test user' );
        $account = TagStore::owner( new WC_Customer( $ann ) );
        $fired   = [];
        $ok( TagStore::add_customer( $account, $vip2 ) && ! TagStore::add_customer( $account, $vip2 ), 'add once; a second add changes nothing' );
        $ok( 1 === count( $fired ) && $ann === $fired[0]['user_id'] && '' === $fired[0]['email'], 'the hook fired once, for the account' );
        $bounce = TagStore::find_or_create( 'Check tags bounced' );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ), $bounce );
        $ok( 2 === count( $fired ) && 0 === $fired[1]['user_id'] && $email( 'ann' ) === $fired[1]['email'], 'a bounce by address writes an email link' );
        $other = TagStore::find_or_create( 'Check tags other' );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'typed' ) ) ), $other );
        $typed = new WC_Order();
        $typed->set_customer_id( $ann );
        $typed->set_billing_email( $email( 'typed' ) );
        $read = TagStore::customer_tags( TagStore::owner( $typed ) );
        $ok( [ 'check-tags-bounced', 'check-tags-vip-2' ] === array_keys( $read ), 'the account reads its link and its account email’s, not its order’s billing email (' . implode( ',', array_keys( $read ) ) . ')' );
        $ok( [ 'check-tags-bounced' ] === array_keys( TagStore::customer_tags( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ) ) ), 'a guest with that address reads the email link only' );
        $ok( ! TagStore::add_customer( $account, $bounce ), 'an account that reads a tag through its email gets no second link' );
        $ok( TagStore::remove_customer( $account, 'check-tags-bounced' ) && ! isset( TagStore::customer_tags( $account )['check-tags-bounced'] ), 'remove clears what the read returns' );
        TagStore::add_customer( $account, $other );
        require_once ABSPATH . 'wp-admin/includes/user.php';
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ), $bounce );
        wp_delete_user( $ann );
        $ok( 0 === $count( TagStore::CUSTOMER, $ann ) && 1 === $count( TagStore::CUSTOMER, 0, $email( 'ann' ) ), 'a deleted user loses its account links; the email link stays' );
    } elseif ( 'orders' === $mode ) {
        $tag   = TagStore::find_or_create( 'Check tags rush' );
        $first = $order( 'order' );
        $ok( TagStore::add_order( $first->get_id(), $tag ) && ! TagStore::add_order( $first->get_id(), $tag ), 'order add once' );
        $ok( [ 'check-tags-rush' => 'Check tags rush' ] === TagStore::order_tags( $first->get_id() ), 'order read' );
        $id = $first->get_id();
        $first->delete( true );
        $ok( 0 === $count( TagStore::ORDER, $id ), '$order->delete( true ) drops the links' );

        $second = $order( 'order' );
        $id     = $second->get_id();
        TagStore::add_order( $id, $tag );
        if ( 'posts' === $store ) {
            wp_delete_post( $id, true );
            $ok( 0 === $count( TagStore::ORDER, $id ), 'wp_delete_post() (wp-admin’s Delete permanently) drops the links' );
        } else {
            // The sync copy on `hpos-sync`, the placeholder on `hpos`: the order itself stays.
            $post_type = (string) get_post_type( $id );
            wp_delete_post( $id, true );
            wc_get_container()->get( Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
            $ok( 1 === $count( TagStore::ORDER, $id ) && wc_get_order( $id ), "deleting the {$post_type} post keeps the links of the order that still exists" );
            $kept = wc_get_order( $id );
            if ( $kept ) {
                $kept->delete( true );
            }
            $ok( 0 === $count( TagStore::ORDER, $id ), '$order->delete( true ) then drops them' );
        }
    } elseif ( 'actions' === $mode ) {
        $config = [
            'tag'  => 'check-tags-vip',
            'name' => 'Check tags VIP',
        ];
        $rows   = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $links ) ) . '/' . (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tags ) );
        $run    = fn( $action, array $refs, bool $test = false ) => ( function () use ( $action, $refs, $test, $config ) {
            $scope = new YayMatik\Workflow\Core\Data\Scope( [ 'trigger' => $refs ] );
            $scope->set_test( $test );
            return $test ? $action->test( $scope, $config ) : $action->run( $scope, $config );
        } )();
        $ann    = $user( 'ann' );
        $guest  = $order( 'order' );
        $mine   = $order( 'order', $ann );
        $cases  = [
            'account' => [ 'customer' => new YayMatik\Workflow\Core\Data\Ref( 'customer', "user:{$ann}" ) ],
            'guest'   => [ 'customer' => new YayMatik\Workflow\Core\Data\Ref( 'customer', 'order:' . $guest->get_id() ) ],
        ];
        foreach ( array_merge( $cases, [ 'order' => [ 'order' => new YayMatik\Workflow\Core\Data\Ref( 'order', $mine->get_id() ) ] ] ) as $who => $refs ) {
            $add    = 'order' === $who ? new YayMatik\Workflow\Actions\AddOrderTag() : new YayMatik\Workflow\Actions\AddCustomerTag();
            $remove = 'order' === $who ? new YayMatik\Workflow\Actions\RemoveOrderTag() : new YayMatik\Workflow\Actions\RemoveCustomerTag();
            $before = $rows();
            $tested = $run( $add, $refs, true );
            $ok( $tested->is_ok() && $before === $rows(), "{$who}: a test run makes no tag and no link ({$rows()})" );
            $first  = $run( $add, $refs );
            $second = $run( $add, $refs );
            $ok( true === ( $first->outputs()['changed'] ?? null ) && false === ( $second->outputs()['changed'] ?? null ), "{$who}: add, then add again changes nothing" );
            $ok( true === ( $run( $remove, $refs )->outputs()['changed'] ?? null ) && false === ( $run( $remove, $refs )->outputs()['changed'] ?? null ), "{$who}: remove, then remove again changes nothing" );
        }
        $ok( null !== TagStore::find( 'check-tags-vip' ) && 'Check tags VIP' === TagStore::find( 'check-tags-vip' )['name'], 'add made the tag from the stored key and name' );
        $ok( 0 === $count( TagStore::CUSTOMER, $ann ) && 0 === $count( TagStore::CUSTOMER, 0, $email( 'order' ) ) && 0 === $count( TagStore::ORDER, $mine->get_id() ), 'nothing left linked' );
    } elseif ( 'trigger' === $mode ) {
        $since = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
        $node  = fn( string $id, string $kind, string $block, array $config ) => [
            'id'       => $id,
            'kind'     => $kind,
            'type'     => $kind,
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
            'data'     => [
                'block'  => $block,
                'config' => (object) $config,
            ],
        ];
        $edge  = fn( string $source, string $target ) => [
            'id'           => "{$source}-{$target}",
            'source'       => $source,
            'target'       => $target,
            'sourceHandle' => null,
        ];
        $tag   = fn( string $letter ) => [
            'tag'  => "check-tags-{$letter}",
            'name' => 'Check tags ' . strtoupper( $letter ),
        ];
        $flow  = function ( string $name, array $trigger, array $steps ) use ( $node, $edge ) {
            $nodes = [ $node( 't', 'trigger', 'customer_tag_added', $trigger ) ];
            $edges = [];
            $last  = 't';
            foreach ( $steps as $i => list( $block, $config ) ) {
                $nodes[] = $node( "s{$i}", 'action', $block, $config );
                $edges[] = $edge( $last, "s{$i}" );
                $last    = "s{$i}";
            }
            $made = WorkflowStore::create(
                "Check tags: {$name} (temporary)",
                [
                    'nodes' => $nodes,
                    'edges' => $edges,
                ]
            );
            $id   = is_array( $made ) ? (int) $made['id'] : 0;
            return $id && true === WorkflowStore::activate( $id ) ? $id : 0;
        };
        // Runs every queued run of these workflows, as the queue would, until no new one starts.
        $drain   = function ( array $flows ) use ( $wpdb, $since ) {
            $done = [];
            for ( $round = 0; $round < 10; $round++ ) {
                Runtime::dispatcher()->flush();
                $queued = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id IN (' . implode( ',', array_map( 'intval', $flows ) ) . ') AND id > %d AND status = %s', RunStore::table(), $since, 'queued' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are ints.
                if ( ! $queued ) {
                    break;
                }
                foreach ( $queued as $run_id ) {
                    for ( $i = 0; $i < 10; $i++ ) {
                        if ( ! in_array( (string) Runtime::worker()->run( $run_id ), [ 'queued', 'running' ], true ) ) {
                            break;
                        }
                    }
                    $done[] = $run_id;
                }
            }
            return $done;
        };
        $runs_of = fn( int $flow_id ) => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, subject, status, scope FROM %i WHERE workflow_id = %d AND id > %d ORDER BY id', RunStore::table(), $flow_id, $since ), ARRAY_A );

        $one = $flow( 'adds B when A is added', $tag( 'a' ), [ [ 'add_customer_tag', $tag( 'b' ) ] ] );
        $two = $flow( 'removes and adds A when B is added', $tag( 'b' ), [ [ 'remove_customer_tag', $tag( 'a' ) ], [ 'add_customer_tag', $tag( 'a' ) ] ] );
        $any = $flow( 'any tag', [], [] );
        $ok( $one && $two && $any, 'three listening workflows activate' );
        $ann = $user( 'ann' );
        $a   = TagStore::ensure( 'check-tags-a', 'Check tags A' );
        TagStore::add_customer( TagStore::owner( new WC_Customer( $ann ) ), $a );
        $drain( [ $one, $two, $any ] );
        $ok( 1 === count( $runs_of( $one ) ) && 1 === count( $runs_of( $two ) ), 'the add / remove loop of two workflows ends with one run each (' . count( $runs_of( $one ) ) . ', ' . count( $runs_of( $two ) ) . ')' );
        $first = $runs_of( $one )[0] ?? [];
        $ok( "user:{$ann}" === ( $first['subject'] ?? '' ) && 'completed' === ( $first['status'] ?? '' ), 'the run is about the account and completes (' . ( $first['subject'] ?? '' ) . ', ' . ( $first['status'] ?? '' ) . ')' );
        $ok( isset( TagStore::customer_tags( TagStore::owner( new WC_Customer( $ann ) ) )['check-tags-b'] ), 'the first workflow added B' );
        $ok( 2 <= count( $runs_of( $any ) ), 'a workflow on any tag ran for A and for B (' . count( $runs_of( $any ) ) . ')' );

        $before = count( $runs_of( $any ) );
        TagStore::add_customer( TagStore::owner( new WC_Customer( $ann ) ), $a );
        $drain( [ $any ] );
        $ok( count( $runs_of( $any ) ) === $before, 'adding a tag the customer has starts nothing' );

        TagStore::add_customer( TagStore::owner( new YayMatik\Workflow\Core\Data\EmailCustomer( $email( 'guest' ) ) ), $a );
        $drain( [ $one, $two, $any ] );
        $guest = array_values( array_filter( $runs_of( $any ), fn( array $run ) => 0 === strpos( $run['subject'], 'email:' ) ) );
        $ok( $guest && ! array_filter( $guest, fn( array $run ) => false !== strpos( $run['subject'], '@' ) ), 'a guest’s runs are about the hashed address, never the address (' . count( $guest ) . ' runs)' );
        $ok( $guest && false !== strpos( (string) $guest[0]['scope'], '"tag":"Check tags A"' ), 'the run keeps the tag’s name at the time' );
    } elseif ( 'rest' === $mode ) {
        $rest    = function ( string $method, string $route, array $body = [], int $user = 1 ) {
            $was = get_current_user_id();
            wp_set_current_user( $user );
            $request = new WP_REST_Request( $method, '/yaymatik/v1/' . $route );
            if ( 'GET' === $method ) {
                $request->set_query_params( $body );
            } else {
                $request->set_header( 'content-type', 'application/json' );
                $request->set_body( (string) wp_json_encode( (object) $body ) );
            }
            $response = rest_do_request( $request );
            wp_set_current_user( $was );
            return $response;
        };
        $manager = (int) wp_insert_user(
            [
                'user_login' => CHECK_TAGS_PREFIX . '-manager',
                'user_email' => $email( 'manager' ),
                'user_pass'  => wp_generate_password(),
                'role'       => 'shop_manager',
            ]
        );
        $admins  = get_users(
            [
                'role'   => 'administrator',
                'number' => 1,
                'fields' => 'ID',
            ]
        );
        $admin   = (int) ( $admins[0] ?? 1 );
        foreach ( [ [ 'GET', 'tags' ], [ 'POST', 'tags' ], [ 'PATCH', 'tags/check-tags-x' ], [ 'DELETE', 'tags/check-tags-x' ] ] as list( $method, $route ) ) {
            $status = $rest( $method, $route, [ 'name' => 'Check tags x' ], $manager )->get_status();
            $ok( 403 === $status, "a shop manager gets 403 on {$method} /{$route} ({$status})" );
        }
        $made = $rest( 'POST', 'tags', [ 'name' => ' check TAGS used ' ], $admin );
        $ok( 200 === $made->get_status() && 'check-tags-used' === ( $made->get_data()['key'] ?? '' ), 'an admin makes a tag by name (' . $made->get_status() . ')' );
        $again = $rest( 'POST', 'tags', [ 'name' => 'Check tags USED' ], $admin );
        $ok( 'check-tags-used' === ( $again->get_data()['key'] ?? '' ) && 'check TAGS used' === ( $again->get_data()['name'] ?? '' ), 'the same name in another case finds it' );

        // Used live by one workflow and only in a draft by another.
        $graph = fn( string $key ) => [
            'nodes' => [
                [
                    'id'       => 't',
                    'kind'     => 'trigger',
                    'type'     => 'trigger',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => 'order_created',
                        'config' => (object) [],
                    ],
                ],
                [
                    'id'       => 'a',
                    'kind'     => 'action',
                    'type'     => 'action',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => 'add_order_tag',
                        'config' => (object) [
                            'tag'  => $key,
                            'name' => $key,
                        ],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id'           => 't-a',
                    'source'       => 't',
                    'target'       => 'a',
                    'sourceHandle' => null,
                ],
            ],
        ];
        $live  = WorkflowStore::create( 'Check tags: live (temporary)', $graph( 'check-tags-used' ) );
        $draft = WorkflowStore::create( 'Check tags: draft (temporary)', $graph( 'check-tags-other' ) );
        WorkflowStore::activate( (int) $draft['id'] );
        WorkflowStore::save_draft( (int) $draft['id'], $graph( 'check-tags-used' ) );
        $listed = $rest( 'GET', 'tags', [ 'term' => 'tags used' ], $admin );
        $row    = $listed->get_data()['items'][0] ?? [];
        $names  = array_column( $row['usedIn'] ?? [], 'name' );
        sort( $names );
        $ok( 200 === $listed->get_status() && [ 'Check tags: draft (temporary)', 'Check tags: live (temporary)' ] === $names, 'an admin lists it with the workflows that use it, live or draft only (' . implode( ', ', $names ) . ')' );

        $taken = TagStore::find_or_create( 'Check tags taken' );
        $clash = $rest( 'PATCH', 'tags/check-tags-used', [ 'name' => 'check tags TAKEN' ], $admin );
        $ok( 409 === $clash->get_status(), 'rename to a taken name is 409 (' . $clash->get_status() . ')' );
        $order_one = $order( 'order' );
        TagStore::add_order( $order_one->get_id(), TagStore::find( 'check-tags-used' ) );
        TagStore::add_customer( TagStore::owner( new YayMatik\Workflow\Core\Data\EmailCustomer( $email( 'guest' ) ) ), TagStore::find( 'check-tags-used' ) );
        $counted = $rest( 'GET', 'tags', [ 'term' => 'tags used' ], $admin )->get_data()['items'][0] ?? [];
        $ok( 1 === ( $counted['customers'] ?? null ) && 1 === ( $counted['orders'] ?? null ), 'the row counts one customer and one order' );
        $gone = $rest( 'DELETE', 'tags/check-tags-used', [], $admin );
        $left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i l LEFT JOIN %i t ON t.id = l.tag_id WHERE t.id IS NULL', $links, $tags ) );
        $ok( 200 === $gone->get_status() && null === TagStore::find( 'check-tags-used' ) && 0 === $left, 'delete leaves no tag and no link without a tag' );
    } elseif ( 'privacy' === $mode ) {
        $ann = $user( 'ann' );
        $bob = $user( 'bob' );
        // Bob typed Ann's address at checkout: an account found only by a billing email.
        update_user_meta( $bob, 'billing_email', $email( 'ann' ) );
        $vip     = TagStore::find_or_create( 'Check tags VIP' );
        $bounced = TagStore::find_or_create( 'Check tags bounced' );
        $rush    = TagStore::find_or_create( 'Check tags rush' );
        $bobs    = TagStore::find_or_create( 'Check tags bob' );
        TagStore::add_customer( TagStore::owner( new WC_Customer( $ann ) ), $vip );
        TagStore::add_customer( TagStore::owner( new YayMatik\Workflow\Core\Data\EmailCustomer( $email( 'ann' ) ) ), $bounced );
        TagStore::add_customer( TagStore::owner( new WC_Customer( $bob ) ), $bobs );
        $placed = $order( 'ann', $ann );
        TagStore::add_order( $placed->get_id(), $rush );
        $exporter = apply_filters( 'wp_privacy_personal_data_exporters', [] )['yaymatik']['callback'];
        $eraser   = apply_filters( 'wp_privacy_personal_data_erasers', [] )['yaymatik']['callback'];

        $export = array_values( array_filter( $exporter( $email( 'ann' ), 1 )['data'], fn( array $item ) => 'yaymatik-tags' === $item['group_id'] ) );
        $text   = wp_json_encode( $export );
        $ok( 2 === count( $export ) && false !== strpos( $text, 'Check tags VIP' ) && false !== strpos( $text, 'Check tags bounced' ), 'export: the account’s and the address’s tags' );
        $ok( false !== strpos( $text, 'Order #' . $placed->get_id() ) && false !== strpos( $text, 'Check tags rush' ), 'export: the tags on the address’s orders' );
        $ok( false === strpos( $text, 'Check tags bob' ), 'export: not an account found only by its billing email' );
        $ok( [] === array_filter( $exporter( $email( 'ann' ), 2 )['data'], fn( array $item ) => 'yaymatik-tags' === $item['group_id'] ), 'export: tags are on page 1 only' );

        $messages = [];
        $removed  = false;
        for ( $page = 1; $page < 20; $page++ ) {
            $erased   = $eraser( $email( 'ann' ), $page );
            $messages = array_merge( $messages, $erased['messages'] );
            $removed  = $removed || $erased['items_removed'];
            if ( $erased['done'] ) {
                break;
            }
        }
        $ok( $removed && 0 === $count( TagStore::CUSTOMER, $ann ) && 0 === $count( TagStore::CUSTOMER, 0, $email( 'ann' ) ), 'erase: the account’s and the address’s links are gone' );
        $ok( 1 === $count( TagStore::ORDER, $placed->get_id() ) && in_array( 'Tags on this customer’s orders are kept with the orders: they are store labels, not personal data.', $messages, true ), 'erase: the order keeps its tag, and the message says so' );
        $ok( 1 === $count( TagStore::CUSTOMER, $bob ), 'erase: an account found only by its billing email keeps its tags' );
        $again = $eraser( $email( 'ann' ), 1 );
        $ok( ! $again['items_removed'], 'erase again removes nothing' );
    } elseif ( 'filters' === $mode || 'customers' === $mode ) {
        $vip  = TagStore::find_or_create( 'Check tags VIP' );
        $gold = TagStore::find_or_create( 'Check tags Gold' );
        $keys = [ $vip['tag_key'], $gold['tag_key'] ];
        // The ids a Get data rule finds among `$mine`, as the step reads them.
        $found   = function ( string $key, string $field, string $operator, array $value, array $mine ): array {
            list( $sql, $params ) = Lists::compiler( $key )->ids(
                [
                    'rules' => [
                        [
                            'field'     => $field,
                            'operator'  => $operator,
                            'value'     => $value,
                            'valueType' => 'value',
                        ],
                    ],
                ],
                null,
                1000000
            );
            $ids                  = array_map( 'intval', ( new WpdbRunner() )->col( $sql, $params ) );
            return array_values( array_intersect( $mine, $ids ) );
        };
        $rules   = [
            [ 'matches_any', [ $keys[0] ] ],
            [ 'matches_any', $keys ],
            [ 'matches_all', $keys ],
            [ 'matches_none', [ $keys[0] ] ],
            [ 'matches_none', $keys ],
        ];
        $compare = function ( string $key, string $field, array $mine, callable $read ) use ( $found, $rules, $ok ) {
            foreach ( $rules as list( $operator, $value ) ) {
                $want = array_values( array_filter( $mine, fn( int $id ) => Operators::compare( DataItem::TYPE_LIST, $operator, array_keys( $read( $id ) ), $value ) ) );
                $got  = $found( $key, $field, $operator, $value, $mine );
                sort( $want );
                sort( $got );
                $ok( $want === $got, "{$key} {$operator} " . implode( ',', $value ) . ' equals the run’s read (' . implode( ',', $got ) . ')' );
            }
        };

        if ( 'filters' === $mode ) {
            $orders = [];
            foreach ( [ [ $vip ], [ $vip, $gold ], [] ] as $with ) {
                $made = $order( 'order' );
                $made->set_status( 'processing' );
                $made->save();
                foreach ( $with as $tag ) {
                    TagStore::add_order( $made->get_id(), $tag );
                }
                $orders[] = $made->get_id();
            }
            $compare( 'orders', 'order.tags', $orders, fn( int $id ) => TagStore::order_tags( $id ) );
        }

        // ann: an account link; bob: an email link on his account email, stored in another case; cat: both tags;
        // dan: none, though a guest order of his typed another address that has one.
        $people = [];
        foreach ( [ 'ann', 'bob', 'cat', 'dan' ] as $who ) {
            $people[ $who ] = $user( $who );
        }
        wp_update_user(
            [
                'ID'         => $people['bob'],
                'user_email' => strtoupper( $email( 'bob' ) ),
            ]
        );
        $account = fn( string $who ) => TagStore::owner( new WC_Customer( $people[ $who ] ) );
        TagStore::add_customer( $account( 'ann' ), $vip );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'bob' ) ) ), $vip );
        TagStore::add_customer( $account( 'cat' ), $vip );
        TagStore::add_customer( $account( 'cat' ), $gold );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'typed' ) ) ), $vip );
        $ok( isset( TagStore::customer_tags( $account( 'bob' ) )[ $vip['tag_key'] ] ), 'bob reads the email link of his account email' );
        $compare( 'customers', 'customer.tags', array_values( $people ), fn( int $id ) => TagStore::customer_tags( TagStore::owner( new WC_Customer( $id ) ) ) );

        $collation = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->users ) );
        echo "INFO {$wpdb->users} is {$collation}; tag_links.email is " . YayMatik\Workflow\Core\Query\CustomerEntity::collation( Schema::table( Schema::TAG_LINKS ), 'email' ) . "\n";
        foreach ( [ 'matches_any', 'matches_none' ] as $operator ) {
            list( $sql, $params ) = Lists::compiler( 'customers' )->ids(
                [
                    'rules' => [
                        [
                            'field'     => 'customer.tags',
                            'operator'  => $operator,
                            'value'     => [ $keys[0] ],
                            'valueType' => 'value',
                        ],
                    ],
                ],
                null,
                50
            );
            $plan                 = (array) $wpdb->get_results( 'EXPLAIN ' . $wpdb->prepare( $sql, $params ), ARRAY_A );
            $scan                 = array_filter( $plan, fn( array $row ) => in_array( $row['table'], [ 'l', 't' ], true ) && 'ALL' === $row['type'] );
            $ok( $plan && ! $scan, "customers {$operator}: tag_links and tags read by index (" . implode( ', ', array_map( fn( array $row ) => "{$row['table']}:{$row['type']}:" . ( $row['key'] ?? '-' ), $plan ) ) . ')' );
        }
    } elseif ( 'bench' === $mode ) {
        $total = 20000;
        $pass  = wp_hash_password( wp_generate_password() );
        $now   = current_time( 'mysql', true );
        $first = 0;
        for ( $start = 1; $start <= $total; $start += 1000 ) {
            $rows = [];
            for ( $i = $start; $i < $start + 1000 && $i <= $total; $i++ ) {
                $login  = CHECK_TAGS_PREFIX . "-bench-{$i}";
                $rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s)', $login, $pass, $login, "{$login}@example.test", $now, $login );
            }
            $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES ', $wpdb->users ) . implode( ',', $rows ) );
            $first = $first ? $first : (int) $wpdb->insert_id;
        }
        $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT ID, %s, %s FROM %i WHERE user_login LIKE %s', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities', serialize( [ 'customer' => true ] ), $wpdb->users, $wpdb->esc_like( CHECK_TAGS_PREFIX . '-bench-' ) . '%' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress's own format.
        $ids = [];
        for ( $k = 0; $k < 10; $k++ ) {
            $ids[] = (int) TagStore::find_or_create( "Check tags bench {$k}" )['id'];
        }
        $users = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE user_login LIKE %s ORDER BY ID', $wpdb->users, $wpdb->esc_like( CHECK_TAGS_PREFIX . '-bench-' ) . '%' ) ) );
        $rows  = [];
        foreach ( $users as $n => $id ) {
            $rows[] = $wpdb->prepare( '(%d, %s, %d, %s, %s)', $ids[ $n % 10 ], 'customer', $id, '', $now );
            $rows[] = $wpdb->prepare( '(%d, %s, %d, %s, %s)', $ids[ ( $n + 3 ) % 10 ], 'customer', $id, '', $now );
            if ( $n < 10000 ) {
                $rows[] = $wpdb->prepare( '(%d, %s, %d, %s, %s)', $ids[ ( $n + 5 ) % 10 ], 'customer', 0, CHECK_TAGS_PREFIX . '-bench-' . ( $n + 1 ) . '@example.test', $now );
            }
        }
        foreach ( array_chunk( $rows, 2000 ) as $chunk ) {
            $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tag_id, object_type, object_id, email, created_at) VALUES ', $links ) . implode( ',', $chunk ) );
        }
        $wpdb->query( $wpdb->prepare( 'ANALYZE TABLE %i, %i, %i', $links, $tags, $wpdb->users ) );
        $linked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE tag_id IN (' . implode( ',', $ids ) . ')', $links ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are ints.
        $ok( count( $users ) === $total && 50000 === $linked, "bench: {$total} accounts, {$linked} links" );
        $rule     = fn( string $operator, array $value ) => [
            'rules' => [
                [
                    'field'     => 'customer.tags',
                    'operator'  => $operator,
                    'value'     => $value,
                    'valueType' => 'value',
                ],
            ],
        ];
        $compiler = Lists::compiler( 'customers' );
        foreach ( [
            [ 'matches_any', [ 'check-tags-bench-1' ] ],
            [ 'matches_all', [ 'check-tags-bench-1', 'check-tags-bench-4' ] ],
            [ 'matches_none', [ 'check-tags-bench-1' ] ],
        ] as list( $operator, $value ) ) {
            foreach ( [
                'ids'     => $compiler->ids( $rule( $operator, $value ), null, 50 ),
                'count'   => $compiler->count( $rule( $operator, $value ) ),
                'preview' => $compiler->capped_count( $rule( $operator, $value ), 1000 ),
            ] as $query => list( $sql, $params ) ) {
                $prepared = $wpdb->prepare( $sql, $params );
                $plan     = (array) $wpdb->get_results( 'EXPLAIN ' . $prepared, ARRAY_A );
                $started  = microtime( true );
                $wpdb->get_results( $prepared );
                $ms   = (int) round( ( microtime( true ) - $started ) * 1000 );
                $scan = array_filter( $plan, fn( array $row ) => in_array( $row['table'], [ 'l', 't' ], true ) && 'ALL' === $row['type'] );
                foreach ( $plan as $row ) {
                    echo "INFO {$operator} {$query}: id {$row['id']} {$row['select_type']} {$row['table']} {$row['type']} key=" . ( $row['key'] ?? '-' ) . ' ref=' . ( $row['ref'] ?? '-' ) . " rows={$row['rows']} " . ( $row['Extra'] ?? '' ) . "\n";
                }
                $ok( ! $scan, "bench {$operator} {$query}: no full scan of tag_links or tags ({$ms} ms)" );
            }
        }
    } else {
        $ok( false, "unknown mode {$mode}" );
    }
} finally {
    $cleanup();
}
echo $fails ? "{$fails} failed\n" : "PASS done\n";
