<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Actions\CallWorkflow;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Storage\CartStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\DataItems\CouponData;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\DataItems\OrderItemData;
use YayMatik\Workflow\DataItems\ProductData;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/** Runs, step rows and run stats shaped like the TS types, without scope or cursor. */
final class RunPresenter {

    /**
     * @param array $run
     */
    private static function run( array $run ): array {
        return [
            'id'          => (string) $run['id'],
            'workflowId'  => (string) $run['workflow_id'],
            'versionId'   => (string) $run['version_id'],
            'triggerId'   => (string) $run['trigger_id'],
            'subject'     => (string) $run['subject'],
            'status'      => (string) $run['status'],
            'error'       => null === $run['error'] ? null : (string) $run['error'],
            'waitUntil'   => self::iso( $run['wait_until'] ?? null ),
            // 0 in the table: started by an event, not by another run.
            'parentRunId' => (int) $run['parent_run_id'] ? (string) $run['parent_run_id'] : null,
            'rootRunId'   => (string) $run['root_run_id'],
            'depth'       => (int) $run['depth'],
            'mode'        => RunStore::MODE_TEST === ( $run['mode'] ?? '' ) ? RunStore::MODE_TEST : RunStore::MODE_LIVE,
            'startedAt'   => self::iso( $run['started_at'] ?? null ),
            'finishedAt'  => self::iso( $run['finished_at'] ?? null ),
        ];
    }

    /**
     * A row of a workflow's runs list.
     *
     * @param array $run
     * @param int   $steps_run
     */
    public static function item( array $run, int $steps_run ): array {
        return self::run( $run ) + self::subject( (string) $run['subject'], (array) ( $run['scope'] ?? [] ), (int) $run['parent_run_id'] ) + [ 'stepsRun' => $steps_run ];
    }

    /**
     * What a run is about, for people: "Order #1012" and its admin URL (null once the order is gone), a cart's shopper, an account's email, or a guest's.
     *
     * @param string $subject
     * @param array  $scope
     * @param int    $parent_id
     * @return array `subjectLabel`, `subjectUrl`.
     */
    private static function subject( string $subject, array $scope, int $parent_id ): array {
        list( $type, $id ) = array_pad( explode( ':', $subject, 2 ), 2, '' );
        if ( 'email' === $type ) {
            $customer = Ref::from_json( $scope['trigger'][ CustomerData::ID ] ?? null );
            $email    = $customer ? $customer->id() : '';
            return [
                // An erased guest's ref holds `[deleted]`, and its subject `email:[deleted]`.
                'subjectLabel' => is_email( $email ) ? $email : __( 'Guest customer', 'yaymatik-automation-for-woocommerce' ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'cart' === $type && (int) $id > 0 ) {
            $cart = CartStore::find( (int) $id );
            return [
                /* translators: %d: cart id */
                'subjectLabel' => $cart && '' !== $cart['email'] ? $cart['email'] : sprintf( __( 'Cart #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'user' === $type && (int) $id > 0 ) {
            $customer = RefResolver::account( (int) $id );
            $email    = $customer ? (string) $customer->get_billing_email() : '';
            return [
                /* translators: %d: user id */
                'subjectLabel' => '' !== $email ? $email : sprintf( __( 'Customer #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                // Not get_edit_user_link(): empty when this user can't edit that one. The page checks access itself.
                'subjectUrl'   => $customer ? admin_url( 'user-edit.php?user_id=' . (int) $id ) : null,
            ];
        }
        if ( 'review' === $type && (int) $id > 0 ) {
            $review = get_comment( (int) $id );
            return [
                /* translators: %d: review (comment) id */
                'subjectLabel' => sprintf( __( 'Review #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                // Not get_edit_comment_link(): empty when this user can't edit it. The page checks access itself.
                'subjectUrl'   => $review ? admin_url( 'comment.php?action=editcomment&c=' . (int) $id ) : null,
            ];
        }
        if ( 'product' === $type && (int) $id > 0 ) {
            $product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $id ) : false;
            return $product instanceof \WC_Product ? [
                'subjectLabel' => $product->get_name(),
                'subjectUrl'   => ProductData::admin_url( $product ),
            ] : [
                /* translators: %d: product id */
                'subjectLabel' => sprintf( __( 'Product #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'interval' === $type && (int) $id > 0 ) {
            return [
                /* translators: %s: date and time of a scheduled run, e.g. "Dec 14, 9:00 AM" */
                'subjectLabel' => sprintf( __( 'Scheduled %s', 'yaymatik-automation-for-woocommerce' ), wp_date( 'M j, ' . get_option( 'time_format', 'g:i A' ), (int) $id ) ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'manual' === $type ) {
            $user = get_userdata( (int) $id );
            return [
                /* translators: %s: a user's display name */
                'subjectLabel' => $user ? sprintf( __( 'Started manually by %s', 'yaymatik-automation-for-woocommerce' ), $user->display_name ) : __( 'Started manually', 'yaymatik-automation-for-woocommerce' ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'hook' === $type ) {
            return [
                'subjectLabel' => '' === $id
                    ? __( 'Incoming webhook call', 'yaymatik-automation-for-woocommerce' )
                    /* translators: %s: the call's id field */
                    : sprintf( __( 'Incoming webhook call “%s”', 'yaymatik-automation-for-woocommerce' ), $id ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'run' === $type && (int) $id > 0 ) {
            $found = self::run_link( (int) $id );
            return [
                /* translators: 1: run id, 2: workflow name */
                'subjectLabel' => $found ? sprintf( __( 'Run #%1$d of “%2$s”', 'yaymatik-automation-for-woocommerce' ), (int) $id, $found['workflow'] ) : sprintf( __( 'Run #%d (deleted)', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                'subjectUrl'   => $found['url'] ?? null,
            ];
        }
        if ( 'call' === $type && $parent_id > 0 ) {
            $found = self::run_link( $parent_id );
            return [
                /* translators: 1: run id, 2: workflow name */
                'subjectLabel' => $found ? sprintf( __( 'Called by Run #%1$d of “%2$s”', 'yaymatik-automation-for-woocommerce' ), $parent_id, $found['workflow'] ) : sprintf( __( 'Called by Run #%d (deleted)', 'yaymatik-automation-for-woocommerce' ), $parent_id ),
                'subjectUrl'   => $found['url'] ?? null,
            ];
        }
        if ( 'order' !== $type || (int) $id <= 0 ) {
            return [
                'subjectLabel' => $subject,
                'subjectUrl'   => null,
            ];
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $id ) : false;
        return [
            /* translators: %s: order number */
            'subjectLabel' => sprintf( __( 'Order #%s', 'yaymatik-automation-for-woocommerce' ), $order ? $order->get_order_number() : (int) $id ),
            'subjectUrl'   => $order ? $order->get_edit_order_url() : null,
        ];
    }

    /**
     * The workflow name and the admin URL of a run, or null once the run or its workflow is gone.
     *
     * @param int $run_id
     * @return array{workflow: string, workflow_id: int, url: string}|null
     */
    private static function run_link( int $run_id ): ?array {
        // Kept for the request: a run list of called runs, or a Call in a For each, names one run many times. A missing run is asked again.
        static $found = [];
        if ( isset( $found[ $run_id ] ) ) {
            return $found[ $run_id ];
        }
        $run      = RunStore::find( $run_id );
        $workflow = $run ? WorkflowStore::find( (int) $run['workflow_id'] ) : null;
        if ( ! $run || ! $workflow ) {
            return null;
        }
        $found[ $run_id ] = [
            'workflow'    => (string) $workflow['name'],
            'workflow_id' => (int) $run['workflow_id'],
            'url'         => admin_url( 'admin.php?page=yaymatik#/workflows/' . (int) $run['workflow_id'] . '?run=' . $run_id ),
        ];
        return $found[ $run_id ];
    }

    /** Items a loop's line lists at once; the others are asked for by page. */
    public const ITEMS_PER_PAGE = 20;

    /**
     * A run with its subject and its rows outside loops; a loop's row lists its first page of items, a loop in an item none (`items()` reads them).
     *
     * @param array      $run
     * @param array[]    $steps
     * @param array|null $graph
     * @param callable   $page
     */
    public static function detail( array $run, array $steps, ?array $graph, callable $page ): array {
        return self::run( $run ) + self::subject( (string) $run['subject'], (array) ( $run['scope'] ?? [] ), (int) $run['parent_run_id'] ) + [
            'facts'             => self::facts( $run, $graph ),
            'stoppedByOrderUrl' => self::stopped_by_order_url( $run ),
            'graph'             => $graph,
            'steps'             => self::rows( $steps, self::context( $run, $graph, $page ), true ),
        ];
    }

    /**
     * One page of the items of a loop's row.
     *
     * @param array      $run
     * @param array      $row
     * @param array|null $graph
     * @param callable   $page
     * @param int        $number
     */
    public static function items( array $run, array $row, ?array $graph, callable $page, int $number ): array {
        return self::items_of( $row, self::context( $run, $graph, $page ), $number );
    }

    /**
     * What shaping rows needs: step types and configs, each container's body steps, the run's loop frames.
     *
     * @param array      $run
     * @param array|null $graph
     * @param callable   $page
     */
    private static function context( array $run, ?array $graph, callable $page ): array {
        $types   = [];
        $configs = [];
        $retries = [];
        $body    = [];
        foreach ( (array) ( $graph['nodes'] ?? [] ) as $node ) {
            $id    = (string) ( $node['id'] ?? '' );
            $block = $node['data']['block'] ?? null;
            if ( is_string( $block ) && '' !== $block ) {
                $types[ $id ]   = $block;
                $configs[ $id ] = (array) ( $node['data']['config'] ?? [] );
                $retries[ $id ] = (int) ( $node['data']['retries'] ?? 0 );
            }
            if ( isset( $node['parentId'] ) ) {
                $body[ (string) $node['parentId'] ][] = $id;
            }
        }
        $waiting = 'waiting' === ( $run['status'] ?? '' );
        $marker  = (array) ( $run['position']['retry'] ?? [] );
        $held    = $waiting && ! empty( $marker['hold'] );
        return [
            'types'   => $types,
            'configs' => $configs,
            'retries' => $retries,
            // The row waiting for its next try, and when; a held row spent no try.
            'retry'   => $waiting && ! $held ? (int) ( $marker['row'] ?? 0 ) : 0,
            'next'    => self::iso( $run['wait_until'] ?? null ),
            'held'    => $held ? (int) ( $marker['row'] ?? 0 ) : 0,
            'hold'    => $held ? self::hold( $run ) : null,
            'body'    => $body,
            'frames'  => (array) ( $run['position']['frames'] ?? [] ),
            'page'    => $page,
            'labels'  => new \ArrayObject(),
        ];
    }

    /**
     * A held row's wait: until when, and the new date of what is due, named as its trigger, or its index entry when it is off.
     *
     * @param array $run
     */
    private static function hold( array $run ): array {
        $trigger = StepRegistry::get( (string) $run['trigger_id'] );
        $label   = $trigger instanceof ExtensionTrigger && $trigger->due() ? (string) $trigger->due()['label'] : null;
        if ( null === $label ) {
            $entry = StepIndex::get( (string) $run['trigger_id'] );
            $label = (string) ( $entry['facts'][ DueList::FACT ] ?? __( 'The due date', 'yaymatik-automation-for-woocommerce' ) );
        }
        return [
            'until' => self::iso( $run['wait_until'] ?? null ),
            'label' => $label,
            'date'  => (string) ( $run['scope']['trigger'][ DueList::FACT ] ?? '' ),
        ];
    }

    /**
     * Rows as the TS `RunDetail['steps']`, a loop's with its items.
     *
     * @param array[] $rows
     * @param array   $context
     * @param bool    $with_items
     */
    private static function rows( array $rows, array $context, bool $with_items ): array {
        return array_map(
            function ( array $row ) use ( $context, $with_items ): array {
                $step_id = (string) $row['step_id'];
                $type    = $context['types'][ $step_id ] ?? null;
                $def     = null === $type ? null : StepRegistry::get( $type );
                $shaped  = self::step( $row, $def, $context['configs'][ $step_id ] ?? [] ) + [
                    'stepType'    => $type,
                    'handleLabel' => self::handle_label( $row, $def, $context ),
                    'retries'     => $context['retries'][ $step_id ] ?? 0,
                    'nextTryAt'   => $context['retry'] && (int) $row['id'] === $context['retry'] ? $context['next'] : null,
                    'held'        => $context['held'] && (int) $row['id'] === $context['held'] ? $context['hold'] : null,
                ];
                if ( ! $def instanceof Container ) {
                    return $shaped;
                }
                return $shaped + [
                    'items'       => $with_items ? self::items_of( $row, $context, 1 ) : null,
                    'currentItem' => self::current_item( $row, $context ),
                ];
            },
            $rows
        );
    }

    /**
     * The name of the path a row took; null without one, or for a step this site can't read.
     *
     * @param array     $row
     * @param Step|null $def
     * @param array     $context
     */
    private static function handle_label( array $row, ?Step $def, array $context ): ?string {
        $handle  = (string) ( $row['handle'] ?? '' );
        $step_id = (string) $row['step_id'];
        if ( '' === $handle || ! $def ) {
            return null;
        }
        if ( ! isset( $context['labels'][ $step_id ] ) ) {
            $context['labels'][ $step_id ] = $def->handles( $def->sanitize( $context['configs'][ $step_id ] ?? [] ) );
        }
        return $context['labels'][ $step_id ][ $handle ] ?? null;
    }

    /**
     * One page of a loop row's items: `count`, `page`, `pages`, `list` of { index, path, steps }.
     *
     * @param array $row
     * @param array $context
     * @param int   $number
     */
    private static function items_of( array $row, array $context, int $number ): array {
        $prefix = (string) ( $row['path'] ?? '' );
        $page   = ( $context['page'] )( $context['body'][ (string) $row['step_id'] ] ?? [], $prefix, $number );
        $list   = [];
        foreach ( $page['paths'] as $path ) {
            $segments = explode( '.', $path );
            $rows     = array_values( array_filter( $page['rows'], fn( array $each ) => (string) $each['path'] === $path ) );
            $list[]   = [
                'index' => (int) end( $segments ),
                'path'  => $path,
                'item'  => self::item_of_rows( $rows ),
                'steps' => self::rows( $rows, $context, false ),
            ];
        }
        return [
            'count' => $page['total'],
            'page'  => $number,
            'pages' => max( 1, (int) ceil( $page['total'] / self::ITEMS_PER_PAGE ) ),
            'list'  => $list,
        ];
    }

    /**
     * What the item was, by its ref the rows were written with; null when none was stored or its type has no label.
     *
     * @param array[] $rows
     * @return array|null `label`, `url`, `deleted`.
     */
    private static function item_of_rows( array $rows ): ?array {
        foreach ( $rows as $row ) {
            $key = (string) ( $row['input'][ RunStepStore::ITEM_KEY ] ?? '' );
            if ( '' !== $key ) {
                list( $type, $id ) = array_pad( explode( ':', $key, 2 ), 2, '' );
                return self::item_label( new Ref( $type, $id ) );
            }
        }
        return null;
    }

    /**
     * An item for people, built when read: "Order #1012" with its admin URL, a customer's name or email, a product's or coupon's name.
     *
     * @param Ref $ref
     * @return array|null
     */
    private static function item_label( Ref $ref ): ?array {
        try {
            $entity = ( new RefResolver() )->load( $ref );
        } catch ( GoneEntity $gone ) {
            $label = self::item_text( $ref, null );
            if ( null === $label ) {
                return null;
            }
            return [
                /* translators: %s: what the item was, e.g. "Order #12" */
                'label'   => sprintf( __( '%s (deleted)', 'yaymatik-automation-for-woocommerce' ), $label ),
                'url'     => null,
                'deleted' => true,
            ];
        }
        $label = self::item_text( $ref, $entity );
        if ( null === $label ) {
            return null;
        }
        $url = null;
        if ( $entity instanceof \WC_Order && OrderData::ID === $ref->type() ) {
            $url = $entity->get_edit_order_url();
        } elseif ( CustomerData::ID === $ref->type() && CustomerData::user_id( $entity ) > 0 ) {
            $url = admin_url( 'user-edit.php?user_id=' . CustomerData::user_id( $entity ) );
        } elseif ( in_array( $ref->type(), [ ProductData::ID, CouponData::ID ], true ) ) {
            $url = get_edit_post_link( (int) $ref->id(), 'raw' );
        }
        return [
            'label'   => $label,
            'url'     => $url ? $url : null,
            'deleted' => false,
        ];
    }

    /**
     * @param Ref         $ref
     * @param object|null $entity Null when it is gone: only the ref's own id is left to name it.
     */
    private static function item_text( Ref $ref, $entity ): ?string {
        switch ( $ref->type() ) {
            case OrderData::ID:
                /* translators: %s: order number */
                return sprintf( __( 'Order #%s', 'yaymatik-automation-for-woocommerce' ), $entity instanceof \WC_Order ? $entity->get_order_number() : $ref->id() );
            case CustomerData::ID:
                if ( ! $entity ) {
                    /* translators: %s: customer reference, e.g. "user:12" */
                    return sprintf( __( 'Customer %s', 'yaymatik-automation-for-woocommerce' ), $ref->id() );
                }
                $name = trim( $entity->get_billing_first_name() . ' ' . $entity->get_billing_last_name() );
                return '' !== $name ? $name : (string) $entity->get_billing_email();
            case ProductData::ID:
                return $entity instanceof \WC_Product ? $entity->get_name() : '#' . $ref->id();
            case CouponData::ID:
                return $entity instanceof \WC_Coupon ? $entity->get_code() : '#' . $ref->id();
            case OrderItemData::ID:
                return $entity instanceof \WC_Order_Item ? $entity->get_name() : null;
            default:
                return null;
        }
    }

    /**
     * The item a running loop's row is on, from the run's frames; null when it isn't running.
     *
     * @param array $row
     * @param array $context
     */
    private static function current_item( array $row, array $context ): ?int {
        if ( RunStepStore::STATUS_RUNNING !== $row['status'] ) {
            return null;
        }
        foreach ( array_reverse( $context['frames'] ) as $frame ) {
            if ( (string) ( $frame['step'] ?? '' ) === (string) $row['step_id'] ) {
                return (int) ( $frame['index'] ?? 0 );
            }
        }
        return null;
    }

    /**
     * The trigger's facts as stored at event time, with their labels.
     *
     * @param array      $run
     * @param array|null $graph
     * @return array[] [ [ 'label', 'value' ], … ]
     */
    private static function facts( array $run, ?array $graph ): array {
        $trigger = StepRegistry::get( (string) $run['trigger_id'] );
        if ( $trigger instanceof Trigger ) {
            $trigger = $trigger->configured( (array) ( GraphSchema::trigger( (array) ( $graph['nodes'] ?? [] ) )['data']['config'] ?? [] ) );
        }
        $values = (array) ( $run['scope']['trigger'] ?? [] );
        $facts  = [];
        foreach ( $trigger instanceof Trigger ? $trigger->facts() : [] as $key => $fact ) {
            // A fact learned from a nested body (`customer.email`) is stored nested.
            $value = $values;
            foreach ( explode( '.', (string) $key ) as $segment ) {
                $value = is_array( $value ) ? ( $value[ $segment ] ?? null ) : null;
            }
            if ( is_scalar( $value ) ) {
                $facts[] = [
                    'label' => $fact['label'],
                    'value' => DataItem::display( [ 'value' => fn() => Scope::fact_value( $fact, $value ) ] + $fact, null, false ),
                ];
            }
        }
        return $facts;
    }

    /**
     * The admin URL of the order that ended or skipped a cart run; null for anything else, also an order placed after the run stopped for another reason.
     *
     * @param array $run
     */
    private static function stopped_by_order_url( array $run ): ?string {
        list( $type, $id ) = array_pad( explode( ':', (string) $run['subject'], 2 ), 2, '' );
        if ( 'cart' !== $type || ! in_array( $run['status'], [ RunStore::STATUS_CANCELLED, RunStore::STATUS_SKIPPED ], true ) ) {
            return null;
        }
        $cart = CartStore::find( (int) $id );
        if ( ! $cart || CartStore::ORDERED !== $cart['status'] || (int) $cart['order_id'] <= 0 ) {
            return null;
        }
        $order   = wc_get_order( (int) $cart['order_id'] );
        $created = $order ? $order->get_date_created() : null;
        return $created && $created->getTimestamp() <= strtotime( (string) $run['finished_at'] . ' UTC' ) ? $order->get_edit_order_url() : null;
    }

    /**
     * A workflow's run stats, zero when it never ran.
     *
     * @param array|null $stats From `RunStore::stats()`.
     * @param array|null $skips From `IntervalJob::skips()`.
     * @param array|null $refused From `RefusedStarts::of()`.
     */
    public static function stats( ?array $stats, ?array $skips, ?array $refused ): array {
        return [
            'runs30d'       => (int) ( $stats['recent'] ?? 0 ),
            'lastRunAt'     => self::iso( $stats['last_run'] ?? null ),
            'lastRunStatus' => $stats['last_status'] ?? null,
            'lastRunId'     => $stats ? (string) $stats['last_id'] : null,
            'waitingRuns'   => (int) ( $stats['waiting'] ?? 0 ),
            'skippedTicks'  => (int) ( $skips['count'] ?? 0 ),
            'lastSkippedAt' => $skips ? gmdate( 'c', $skips['last'] ) : null,
            'refusedRuns'   => (int) ( $refused['count'] ?? 0 ),
            'lastRefusedAt' => $refused ? gmdate( 'c', $refused['last'] ) : null,
        ];
    }

    /**
     * A stored row as the app reads it; the lists a step hands on are data for the run, not for the screen.
     *
     * @param array     $step
     * @param Step|null $def
     * @param array     $config
     */
    private static function step( array $step, ?Step $def = null, array $config = [] ): array {
        $lists = $def ? array_keys( array_filter( $def->outputs( $def->sanitize( $config ) ), fn( array $output ) => ! empty( $output['list'] ) ) ) : [];
        $row   = [
            'id'         => (string) $step['id'],
            'runId'      => (string) $step['run_id'],
            'stepId'     => (string) $step['step_id'],
            'iteration'  => (int) $step['iteration'],
            'status'     => (string) $step['status'],
            'input'      => (object) array_diff_key( (array) $step['input'], [ RunStepStore::ITEM_KEY => true ] ),
            'output'     => (object) array_diff_key( (array) $step['output'], array_flip( $lists ) ),
            'error'      => null === $step['error'] ? null : (string) $step['error'],
            'handle'     => isset( $step['handle'] ) && '' !== $step['handle'] ? (string) $step['handle'] : null,
            'attempt'    => (int) $step['attempt'],
            'startedAt'  => self::iso( $step['started_at'] ?? null ),
            'finishedAt' => self::iso( $step['finished_at'] ?? null ),
        ];
        return $def && CallWorkflow::ID === $def->id() ? $row + [ 'calledRun' => self::called_run( (int) ( $step['output']['run_id'] ?? 0 ) ) ] : $row;
    }

    /**
     * The run a Call workflow row started, for people: `id`, `workflowId`, `label`, `url`; null without one.
     *
     * @param int $run_id
     */
    private static function called_run( int $run_id ): ?array {
        if ( $run_id < 1 ) {
            return null;
        }
        $found = self::run_link( $run_id );
        return [
            'id'         => (string) $run_id,
            'workflowId' => $found ? (string) $found['workflow_id'] : null,
            /* translators: 1: run id, 2: workflow name */
            'label'      => $found ? sprintf( __( 'Run #%1$d of “%2$s”', 'yaymatik-automation-for-woocommerce' ), $run_id, $found['workflow'] ) : sprintf( __( 'Run #%d (deleted)', 'yaymatik-automation-for-woocommerce' ), $run_id ),
            'url'        => $found['url'] ?? null,
        ];
    }

    /**
     * Stored GMT `Y-m-d H:i:s` → `2026-10-12T08:03:04+00:00`; empty → null.
     *
     * @param string|null $gmt
     */
    public static function iso( ?string $gmt ): ?string {
        if ( null === $gmt || '' === $gmt || 0 === strpos( $gmt, '0000-00-00' ) ) {
            return null;
        }
        return ( new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) ) )->format( 'c' );
    }
}
