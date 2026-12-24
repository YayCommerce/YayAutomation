<?php
namespace YayMatik\Pro\Workflow\Core\Segments;

use YayMatik\Workflow\Actions\GetCustomers;
use YayMatik\Workflow\Actions\GetData;
use YayMatik\Workflow\Core\Data\CustomerStats;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\Entity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\OrderTables;
use YayMatik\Workflow\Core\Query\WpdbRunner;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Who is in a segment, worked out when asked: its members are never stored. */
final class Segments {

    /** Rows the editor's preview lists. */
    public const PREVIEW_ROWS = 10;

    /** Orders past which a store that keeps them as posts gets no segments: their meta isn't indexed, so reads take seconds. */
    public const POSTS_LIMIT = 20000;

    /** @var int[] Segments being compiled now, to refuse one that reads itself. */
    private static $compiling = [];

    /** Why segments are off on this store, or null: past `POSTS_LIMIT` orders kept as posts. */
    public static function off(): ?string {
        if ( OrderTables::hpos() ) {
            return null;
        }
        $orders = get_transient( 'yaymatik_posts_orders' );
        if ( false === $orders ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient for a day.
            $orders = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'shop_order' ) );
            set_transient( 'yaymatik_posts_orders', $orders, DAY_IN_SECONDS );
        }
        if ( (int) $orders <= self::POSTS_LIMIT ) {
            return null;
        }
        return sprintf(
            /* translators: %s: a number of orders */
            __( 'Segments are off on stores that keep more than %s orders as posts: they would take too long to count. Switch to HPOS (WooCommerce › Settings › Advanced › Features) to use them.', 'yaymatik-automation-for-woocommerce' ),
            number_format_i18n( self::POSTS_LIMIT )
        );
    }

    /**
     * The predicate "in this segment" on customers `b`, read from `$customers`; a segment that is gone matches no one.
     *
     * @param string $id
     * @param Entity $customers
     * @param int    $now The outer query's `as_of`, so the segment's dates read from the same time.
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When a segment reads itself, through others or not.
     */
    public static function has( string $id, Entity $customers, int $now ): array {
        $off = self::off();
        if ( null !== $off ) {
            throw new InvalidQuery( $off ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- shown as text.
        }
        $segment = SegmentStore::find( (int) $id );
        if ( ! $segment ) {
            return [ '1 = 0', [] ];
        }
        list( $sql, $params ) = self::guarded( $segment['id'], fn() => self::compiler( $customers )->id_set( [ 'as_of' => $now ] + self::query( $segment ) ) );
        return [ "b.id IN (SELECT s.id FROM ({$sql}) s)", $params ];
    }

    /**
     * The ids of the segments a customer is in, as strings: the value of `customer.segments`.
     *
     * @param object $customer Anything with billing getters.
     * @return string[]
     * @throws \RuntimeException When segments are off on this store.
     */
    public static function of( $customer ): array {
        $off = self::off();
        if ( null !== $off ) {
            throw new \RuntimeException( $off ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- shown as text.
        }
        $ids = [];
        if ( ! SegmentStore::all() ) {
            return $ids;
        }
        $email = (string) $customer->get_billing_email();
        $user  = CustomerData::user_id( $customer );
        // A guest checkout with a customer account's email is that account, as the customer list has it.
        $account = $user ? null : get_user_by( 'email', $email );
        if ( $account && in_array( 'customer', (array) $account->roles, true ) ) {
            $user = (int) $account->ID;
        }
        $person = CustomerEntity::current()->only( $user, $email );
        $runner = new WpdbRunner();
        foreach ( SegmentStore::all() as $segment ) {
            try {
                list( $sql, $params ) = self::compiler( $person )->capped_count( self::query( $segment ), 1 );
                if ( (int) $runner->value( $sql, $params ) > 0 ) {
                    $ids[] = (string) $segment['id'];
                }
            } catch ( InvalidQuery $e ) {
                continue;
            }
        }
        return $ids;
    }

    /**
     * How many customers are in a segment now; null when its rules no longer compile.
     *
     * @param array $segment
     */
    public static function count( array $segment ): ?int {
        if ( null !== self::off() ) {
            return null;
        }
        try {
            list( $sql, $params ) = self::guarded( $segment['id'] ?? 0, fn() => self::compiler( CustomerEntity::current() )->count( self::query( $segment ) ) );
            return (int) ( new WpdbRunner() )->value( $sql, $params );
        } catch ( InvalidQuery | \RuntimeException $e ) {
            return null;
        }
    }

    /**
     * Rules as Get customers keeps them, or why they can't be a segment's.
     *
     * @param mixed $criteria `match` and `rules`.
     * @param int   $saving   The segment being saved: its rules may not read it.
     * @return array|\WP_Error `{ match, rules }`.
     */
    public static function check( $criteria, int $saving = 0 ) {
        $step = StepRegistry::get( GetCustomers::ID );
        if ( ! $step instanceof GetData ) {
            return new \WP_Error( 'yaymatik_no_query', __( 'Customers can’t be loaded right now. Reload the page.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $config = $step->sanitize( is_array( $criteria ) ? $criteria : [] );
        $valid  = self::guarded( $saving, fn() => $step->validate( $config ) );
        if ( is_wp_error( $valid ) ) {
            return new \WP_Error( $valid->get_error_code(), $valid->get_error_message(), [ 'status' => 400 ] );
        }
        return [
            'match' => $config['match'],
            'rules' => $config['rules'],
        ];
    }

    /**
     * The count, up to 1,000 + 1, and the first customers with their orders, for the editor.
     *
     * @param array $criteria Checked.
     * @return array|\WP_Error `{ count, rows: [ { id, name, email, guest, orders, spent, last } ] }`.
     */
    public static function preview( array $criteria ) {
        $off = self::off();
        if ( null !== $off ) {
            return new \WP_Error( 'yaymatik_segments_off', $off, [ 'status' => 400 ] );
        }
        $compiler = self::compiler( CustomerEntity::current() );
        $runner   = new WpdbRunner();
        try {
            list( $sql, $params ) = $compiler->ids( self::query( $criteria ), null, self::PREVIEW_ROWS );
            $ids                  = $runner->col( $sql, $params );
            list( $sql, $params ) = $compiler->capped_count( self::query( $criteria ), GetData::PREVIEW_COUNT_CAP + 1 );
            $count                = (int) $runner->value( $sql, $params );
        } catch ( InvalidQuery $e ) {
            return new \WP_Error( 'yaymatik_invalid_query', $e->getMessage(), [ 'status' => 400 ] );
        } catch ( TagsNotReady $e ) {
            return new \WP_Error( 'yaymatik_tags_not_ready', __( 'Tags are being set up; reload in a minute.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 503 ] );
        }
        $entity   = CustomerEntity::current();
        $resolver = new RefResolver();
        $rows     = [];
        foreach ( $ids as $id ) {
            try {
                $customer = $resolver->load( $entity->ref( (int) $id ) );
            } catch ( GoneEntity $e ) {
                continue;
            }
            $email  = (string) $customer->get_billing_email();
            $user   = CustomerData::user_id( $customer );
            $stats  = CustomerStats::totals( $user, $email );
            $rows[] = [
                'id'     => (string) $id,
                'name'   => trim( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() ),
                'email'  => $email,
                'guest'  => 0 === $user,
                'orders' => $stats['count'],
                'spent'  => html_entity_decode( wp_strip_all_tags( wc_price( $stats['spent'] ) ), ENT_QUOTES, 'UTF-8' ),
                'last'   => null === $stats['last_paid'] ? '' : wp_date( (string) get_option( 'date_format', 'F j, Y' ), $stats['last_paid'] ),
            ];
        }
        return [
            'count' => $count,
            'rows'  => $rows,
        ];
    }

    /**
     * Segment id => how many workflows, live or draft, have a rule on it.
     *
     * @return int[]
     */
    public static function used_by(): array {
        $used = [];
        foreach ( WorkflowStore::all() as $workflow ) {
            $ids = [];
            foreach ( [ $workflow['graph'], $workflow['draft'] ?? [] ] as $graph ) {
                foreach ( $graph['nodes'] ?? [] as $node ) {
                    $config = $node['data']['config'] ?? [];
                    $ids    = array_merge( $ids, self::read_by( (array) ( $config['rules'] ?? [] ) ), self::read_by( (array) ( $config['cases'] ?? [] ) ) );
                }
            }
            foreach ( array_unique( $ids ) as $id ) {
                $used[ $id ] = ( $used[ $id ] ?? 0 ) + 1;
            }
        }
        return $used;
    }

    /**
     * Segment ids a list of rules, or groups of rules, reads.
     *
     * @param array $items
     * @return int[]
     */
    private static function read_by( array $items ): array {
        $ids = [];
        foreach ( $items as $item ) {
            if ( is_array( $item['rules'] ?? null ) ) {
                $ids = array_merge( $ids, self::read_by( $item['rules'] ) );
            } elseif ( is_string( $item['field'] ?? null ) && '.segments' === substr( $item['field'], -9 ) ) {
                $ids = array_merge( $ids, array_map( 'intval', (array) ( $item['value'] ?? [] ) ) );
            }
        }
        return $ids;
    }

    /**
     * Runs `$work` with a segment marked as being compiled.
     *
     * @param int      $id 0 for none.
     * @param callable $work
     * @return mixed What `$work` returns.
     * @throws InvalidQuery When the segment is already being compiled.
     */
    private static function guarded( int $id, callable $work ) {
        if ( $id && in_array( $id, self::$compiling, true ) ) {
            throw new InvalidQuery( 'segmentLoop' );
        }
        self::$compiling[] = $id;
        try {
            return $work();
        } finally {
            array_pop( self::$compiling );
        }
    }

    /**
     * @param array $segment `match` and `rules`.
     */
    private static function query( array $segment ): array {
        return [
            'match' => $segment['match'],
            'rules' => $segment['rules'],
            'sort'  => 'desc',
        ];
    }

    /**
     * @param Entity $customers
     */
    private static function compiler( Entity $customers ): Compiler {
        return new Compiler( $customers, [ FieldSource::entity( CustomerData::ID ), 'field' ], wp_timezone() );
    }
}
