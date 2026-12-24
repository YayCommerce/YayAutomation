<?php
namespace YayMatik\Pro\Workflow\Core\Broadcasts;

use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\Segments;
use YayMatik\Utils\Logger;
use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Actions\GetCustomers;
use YayMatik\Workflow\Actions\SendEmail;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\SampleValues;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Email\EmailDelivery;
use YayMatik\Workflow\Core\Email\EmailPreview;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Query\WpdbRunner;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\VersionStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\Triggers\Manual;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One email to a segment, sent by a hidden workflow of a fixed shape (Manual → Get customers in the segment → For each → Send email);
 * its report reads that workflow's run.
 */
final class Broadcasts {

    /** Args `[ broadcast id ]`. */
    public const SEND_HOOK = 'yaymatik_broadcast_send';

    public const DRAFT     = 'draft';
    public const SCHEDULED = 'scheduled';
    public const SENDING   = 'sending';
    public const SENT      = 'sent';

    /** The Send email step's node id in the hidden workflow. */
    public const EMAIL_NODE = 'email';

    /** Failed sends the report lists. */
    public const FAILURES_SHOWN = 100;

    private const EMAIL_KEYS = [ 'subject', 'preheader', 'heading', 'message' ];

    public static function register(): void {
        add_action( self::SEND_HOOK, [ self::class, 'send_scheduled' ] );
    }

    /**
     * The hidden workflow's graph for a broadcast's segment and email.
     *
     * @param int   $segment_id
     * @param array $email
     * @return array|\WP_Error From `GraphSchema::prepare()`.
     */
    public static function graph( int $segment_id, array $email ) {
        $node = fn( string $id, string $kind, string $block, array $config, int $row ) => [
            'id'       => $id,
            'kind'     => $kind,
            'position' => [
                'x' => 0,
                'y' => $row * 170,
            ],
            'data'     => [
                'block'  => $block,
                'config' => $config,
            ],
        ];
        $send = $node( self::EMAIL_NODE, Step::KIND_ACTION, SendEmail::ID, [ 'to' => '{{ customer.email }}' ] + array_intersect_key( $email, array_flip( self::EMAIL_KEYS ) ), 3 );
        // One address that can't be sent to must not stop the rest.
        $send['parentId']         = 'loop';
        $send['data']['onError']  = Step::ON_ERROR_CONTINUE;
        $send['position']['x']    = -200;
        $loop                     = $node( 'loop', Step::KIND_ACTION, ForEachItem::ID, [ 'source' => 'steps.get.customers' ], 2 );
        $loop['data']['allItems'] = true;
        $customers                = [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => CustomerData::ID . '.segments',
                    'operator'  => 'matches_any',
                    'value'     => [ (string) $segment_id ],
                    'valueType' => 'value',
                ],
            ],
            'sort'  => 'asc',
        ];
        return GraphSchema::prepare(
            [
                'nodes' => [
                    $node( 'trigger', Step::KIND_TRIGGER, Manual::ID, [], 0 ),
                    $node( 'get', Step::KIND_ACTION, GetCustomers::ID, $customers, 1 ),
                    $loop,
                    $send,
                ],
                'edges' => [
                    self::edge( 'trigger', 'get' ),
                    self::edge( 'get', 'loop' ),
                    self::edge( 'loop', self::EMAIL_NODE, Container::BODY ),
                ],
            ]
        );
    }

    /**
     * Every broadcast as the list shows it, newest first.
     *
     * @return array[]
     */
    public static function rows(): array {
        $names = SegmentStore::names();
        return array_map(
            function ( array $broadcast ) use ( $names ) {
                $run    = $broadcast['runId'] ? RunStore::find( $broadcast['runId'] ) : null;
                $status = self::status( $broadcast, $run );
                $report = $broadcast['runId'] ? self::report( $broadcast, $run, false ) : null;
                return [
                    'id'        => $broadcast['id'],
                    'subject'   => $broadcast['email']['subject'],
                    'segmentId' => $broadcast['segmentId'],
                    'segment'   => $names[ $broadcast['segmentId'] ] ?? null,
                    'status'    => $status,
                    'date'      => self::date( $broadcast, $run ),
                    'report'    => $report,
                ];
            },
            BroadcastStore::all()
        );
    }

    /**
     * A broadcast for the composer and the report.
     *
     * @param array $broadcast From `BroadcastStore`.
     */
    public static function detail( array $broadcast ): array {
        $run = $broadcast['runId'] ? RunStore::find( $broadcast['runId'] ) : null;
        return [
            'id'        => $broadcast['id'],
            'segmentId' => $broadcast['segmentId'],
            'segment'   => SegmentStore::names()[ $broadcast['segmentId'] ] ?? null,
            'email'     => $broadcast['email'],
            'sendAt'    => null === $broadcast['sendAt'] ? null : VersionStore::to_iso( $broadcast['sendAt'] ),
            'status'    => self::status( $broadcast, $run ),
            'date'      => self::date( $broadcast, $run ),
            'report'    => $broadcast['runId'] ? self::report( $broadcast, $run, true ) : null,
        ];
    }

    /**
     * A new draft with its hidden workflow.
     *
     * @param mixed $input `segmentId`, `email`.
     * @return array|\WP_Error From `BroadcastStore`.
     */
    public static function create( $input ) {
        list( $segment_id, $email ) = self::input( $input );
        $id                         = BroadcastStore::create( $segment_id, $email );
        $graph                      = self::graph( $segment_id, $email );
        $workflow                   = $id && ! is_wp_error( $graph ) ? WorkflowStore::create( self::name( $email ), $graph, true ) : null;
        if ( ! is_array( $workflow ) || ! BroadcastStore::update( $id, [ 'workflow_id' => (int) $workflow['id'] ] ) ) {
            if ( $id ) {
                BroadcastStore::delete( $id );
            }
            return self::write_failed();
        }
        return BroadcastStore::find( $id ) ?? self::write_failed();
    }

    /**
     * Saves the segment and email of a broadcast that hasn't started sending, as a draft: a schedule is dropped.
     *
     * @param int   $id
     * @param mixed $input `segmentId`, `email`.
     * @return array|\WP_Error
     */
    public static function save( int $id, $input ) {
        return self::locked(
            $id,
            function ( array $broadcast ) use ( $input ) {
                list( $segment_id, $email ) = self::input( $input );
                $graph                      = self::graph( $segment_id, $email );
                if ( is_wp_error( $graph ) ) {
                    return $graph;
                }
                self::unschedule( $broadcast['id'] );
                $saved = BroadcastStore::update(
                    $broadcast['id'],
                    [
                        'segment_id' => $segment_id,
                        'email'      => $email,
                        'send_at'    => null,
                    ]
                );
                if ( ! $saved || true !== WorkflowStore::update_live( $broadcast['workflowId'], self::name( $email ), $graph ) ) {
                    return self::write_failed();
                }
                return BroadcastStore::find( $broadcast['id'] ) ?? self::not_found();
            }
        );
    }

    /**
     * Sends now (`$at` null) or schedules it.
     *
     * @param int      $id
     * @param int|null $at Unix time.
     * @return array|\WP_Error
     */
    public static function send( int $id, ?int $at ) {
        return self::locked(
            $id,
            function ( array $broadcast ) use ( $at ) {
                $problem = self::problem( $broadcast );
                if ( $problem ) {
                    return new \WP_Error( 'yaymatik_broadcast_invalid', $problem, [ 'status' => 400 ] );
                }
                if ( null === $at ) {
                    $started = self::start( $broadcast );
                    return is_wp_error( $started ) ? $started : BroadcastStore::find( $broadcast['id'] ) ?? self::not_found();
                }
                if ( $at <= time() ) {
                    return new \WP_Error( 'yaymatik_broadcast_past', __( 'Choose a time in the future.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
                }
                if ( ! ( new ActionSchedulerQueue() )->available() ) {
                    return new \WP_Error( 'yaymatik_no_queue', __( 'Scheduling needs Action Scheduler, which comes with WooCommerce.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
                }
                self::unschedule( $broadcast['id'] );
                if ( ! as_schedule_single_action( $at, self::SEND_HOOK, [ $broadcast['id'] ], ActionSchedulerQueue::GROUP ) || ! BroadcastStore::update( $broadcast['id'], [ 'send_at' => gmdate( 'Y-m-d H:i:s', $at ) ] ) ) {
                    self::unschedule( $broadcast['id'] );
                    return self::write_failed();
                }
                return BroadcastStore::find( $broadcast['id'] ) ?? self::not_found();
            }
        );
    }

    /**
     * Action Scheduler: a scheduled broadcast's time came. One whose schedule moved or was dropped waits for its own job.
     *
     * @param mixed $id
     */
    public static function send_scheduled( $id ): void {
        $result = self::locked(
            (int) $id,
            function ( array $broadcast ) {
                if ( null === $broadcast['sendAt'] || strtotime( $broadcast['sendAt'] . ' UTC' ) > time() + MINUTE_IN_SECONDS ) {
                    return true;
                }
                $problem = self::problem( $broadcast );
                $started = $problem ? new \WP_Error( 'yaymatik_broadcast_invalid', $problem ) : self::start( $broadcast );
                if ( is_wp_error( $started ) ) {
                    BroadcastStore::update( $broadcast['id'], [ 'send_at' => null ] );
                }
                return $started;
            }
        );
        if ( is_wp_error( $result ) && 'yaymatik_busy' === $result->get_error_code() ) {
            as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::SEND_HOOK, [ (int) $id ], ActionSchedulerQueue::GROUP );
        } elseif ( is_wp_error( $result ) && 'yaymatik_broadcast_locked' !== $result->get_error_code() ) {
            Logger::error( 'A scheduled broadcast didn’t send and is a draft again: ' . $result->get_error_message(), [ 'broadcast_id' => (int) $id ] );
        }
    }

    /**
     * A copy as a new draft: the same segment and email.
     *
     * @param int $id
     * @return array|\WP_Error
     */
    public static function duplicate( int $id ) {
        $broadcast = BroadcastStore::find( $id );
        return $broadcast ? self::create(
            [
                'segmentId' => $broadcast['segmentId'],
                'email'     => $broadcast['email'],
            ]
        ) : self::not_found();
    }

    /**
     * Deletes it with its hidden workflow and runs; not while it sends.
     *
     * @param int $id
     * @return true|\WP_Error
     */
    public static function delete( int $id ) {
        $broadcast = BroadcastStore::find( $id );
        if ( ! $broadcast ) {
            return self::not_found();
        }
        return WorkflowStore::locked(
            $broadcast['workflowId'],
            function () use ( $id ) {
                $broadcast = BroadcastStore::find( $id );
                if ( ! $broadcast ) {
                    return self::not_found();
                }
                $run = $broadcast['runId'] ? RunStore::find( $broadcast['runId'] ) : null;
                if ( self::SENDING === self::status( $broadcast, $run ) ) {
                    return new \WP_Error( 'yaymatik_broadcast_sending', __( 'It’s sending. Delete it once it’s sent.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
                }
                self::unschedule( $id );
                global $wpdb;
                $runs = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d', RunStore::table(), $broadcast['workflowId'] ) ) );
                if ( ! RunStore::delete_with_steps( $runs ) || true !== WorkflowStore::delete( $broadcast['workflowId'] ) || ! BroadcastStore::delete( $id ) ) {
                    return new \WP_Error( 'yaymatik_broadcast_not_deleted', __( 'The broadcast couldn’t be deleted. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
                }
                return true;
            }
        );
    }

    /**
     * Who is in the segment now and how many of them unsubscribed; null when the segment is gone or its rules no longer check.
     *
     * @param int $segment_id
     * @return array|null `{ total, unsubscribed }`.
     */
    public static function audience( int $segment_id ): ?array {
        $segment = SegmentStore::find( $segment_id );
        $total   = $segment ? Segments::count( $segment ) : null;
        if ( null === $total ) {
            return null;
        }
        $entity = CustomerEntity::current();
        try {
            list( $source, $args ) = $entity->source();
            list( $in, $params )   = Segments::has( (string) $segment_id, $entity, time() );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $source and $in are compiler SQL with placeholders for $args and $params.
            $unsubscribed = (int) ( new WpdbRunner() )->value( "SELECT COUNT(DISTINCT b.id) FROM {$source} b INNER JOIN %i u ON u.email = LOWER(b.email) WHERE {$in}", array_merge( $args, [ Schema::table( Schema::UNSUBSCRIBES ) ], $params ) );
        } catch ( InvalidQuery | \RuntimeException $e ) {
            return null;
        }
        return [
            'total'        => $total,
            'unsubscribed' => min( $total, $unsubscribed ),
        ];
    }

    /**
     * The email as the segment's first customer gets it; made-up data when the segment is empty.
     *
     * @param mixed $input `segmentId`, `email`.
     * @return array As `EmailPreview::render()` gives it.
     */
    public static function preview( $input ): array {
        $email = self::compose( $input );
        return [
            'subject'        => $email['subject'],
            'heading'        => $email['heading'],
            'html'           => class_exists( 'WC_Email' ) ? ( new \WC_Email() )->style_inline( $email['body'] ) : $email['body'],
            'to'             => $email['to'],
            'sample'         => $email['sample'],
            'order'          => null,
            'customer'       => $email['customer'],
            'sampleProducts' => [],
        ];
    }

    /**
     * Sends the preview to an admin's address, the subject starting "[Test]".
     *
     * @param mixed  $input `segmentId`, `email`.
     * @param string $to
     * @return array|\WP_Error `{ sentTo, subject, sample, sampleProducts }`.
     */
    public static function send_test( $input, string $to ) {
        $email   = self::compose( $input );
        $subject = EmailPreview::TEST_PREFIX . $email['subject'];
        if ( ! EmailDelivery::send( $to, [ 'subject' => $subject ] + $email, DeliveryStatus::TEST ) ) {
            return new \WP_Error( 'yaymatik_mail_failed', __( 'Couldn’t send the test email. Check your site’s email settings, then try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
        }
        return [
            'sentTo'         => $to,
            'subject'        => $subject,
            'sample'         => $email['sample'],
            'sampleProducts' => [],
        ];
    }

    /**
     * Draft, scheduled, sending (its run hasn't ended) or sent.
     *
     * @param array      $broadcast
     * @param array|null $run
     */
    public static function status( array $broadcast, ?array $run ): string {
        if ( $broadcast['runId'] ) {
            return $run && in_array( $run['status'], [ RunStore::STATUS_QUEUED, RunStore::STATUS_RUNNING, RunStore::STATUS_WAITING ], true ) ? self::SENDING : self::SENT;
        }
        return null === $broadcast['sendAt'] ? self::DRAFT : self::SCHEDULED;
    }

    /**
     * What its run did. Counts are null once run history cleanup removed the run.
     *
     * @param array      $broadcast
     * @param array|null $run
     * @param bool       $failures
     * @return array `{ total, done, sent, failed, skipped, unsubscribed, startedAt, finishedAt, finished, error }`, and `failures` when asked.
     */
    private static function report( array $broadcast, ?array $run, bool $failures ): array {
        global $wpdb;
        $steps  = RunStepStore::table();
        $run_id = $broadcast['runId'];
        $counts = array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE run_id = %d AND step_id = %s GROUP BY status', $steps, $run_id, self::EMAIL_NODE ), ARRAY_A ), 'n', 'status' );
        // A later bounce report (from a mail plugin) marks a sent email's delivery.
        $bounced = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d AND step_id = %s AND status = %s AND output LIKE %s', $steps, $run_id, self::EMAIL_NODE, RunStepStore::STATUS_COMPLETED, '%' . $wpdb->esc_like( '"status":"' . DeliveryStatus::BOUNCED . '"' ) . '%' ) );
        $get     = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT output FROM %i WHERE run_id = %d AND step_id = %s ORDER BY id DESC LIMIT 1', $steps, $run_id, 'get' ) ), true );
        $span    = $wpdb->get_row( $wpdb->prepare( 'SELECT MIN(started_at) AS first, MAX(finished_at) AS last FROM %i WHERE run_id = %d AND step_id = %s', $steps, $run_id, self::EMAIL_NODE ), ARRAY_A );
        $unsubs  = $run ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i e INNER JOIN %i u ON u.email = e.email WHERE e.run_id = %d AND u.created_at >= %s', Schema::table( Schema::RUN_EMAILS ), Schema::table( Schema::UNSUBSCRIBES ), $run_id, $run['started_at'] ) ) : null;
        $sent    = (int) ( $counts[ RunStepStore::STATUS_COMPLETED ] ?? 0 );
        $failed  = (int) ( $counts[ RunStepStore::STATUS_FAILED ] ?? 0 );
        $skipped = (int) ( $counts[ RunStepStore::STATUS_SKIPPED ] ?? 0 );
        $known   = null !== $run;
        return [
            'total'        => $known && is_array( $get ) && isset( $get['count'] ) ? (int) $get['count'] : null,
            'done'         => $known ? $sent + $failed + $skipped : null,
            'sent'         => $known ? $sent - $bounced : null,
            'failed'       => $known ? $failed + $bounced : null,
            'skipped'      => $known ? $skipped : null,
            'unsubscribed' => $unsubs,
            'startedAt'    => $run ? VersionStore::to_iso( (string) $run['started_at'] ) : null,
            'finishedAt'   => ! empty( $span['last'] ) && self::SENT === self::status( $broadcast, $run ) ? VersionStore::to_iso( (string) $span['last'] ) : null,
            'finished'     => self::SENT === self::status( $broadcast, $run ),
            'error'        => $run && RunStore::STATUS_FAILED === $run['status'] ? (string) $run['error'] : null,
        ] + ( $failures ? [ 'failures' => $known ? self::failures( $run_id ) : [] ] : [] );
    }

    /**
     * The sends that failed or bounced: `{ email, reason, at }`.
     *
     * @param int $run_id
     */
    private static function failures( int $run_id ): array {
        global $wpdb;
        $rows     = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT input, output, error, finished_at FROM %i WHERE run_id = %d AND step_id = %s AND ( status = %s OR ( status = %s AND output LIKE %s ) ) ORDER BY id LIMIT %d',
                RunStepStore::table(),
                $run_id,
                self::EMAIL_NODE,
                RunStepStore::STATUS_FAILED,
                RunStepStore::STATUS_COMPLETED,
                '%' . $wpdb->esc_like( '"status":"' . DeliveryStatus::BOUNCED . '"' ) . '%',
                self::FAILURES_SHOWN
            ),
            ARRAY_A
        );
        $resolver = new RefResolver();
        return array_map(
            function ( array $row ) use ( $resolver ) {
                $input  = json_decode( (string) $row['input'], true );
                $output = json_decode( (string) $row['output'], true );
                $email  = (string) ( $output['to'] ?? '' );
                $item   = explode( ':', (string) ( $input[ RunStepStore::ITEM_KEY ] ?? '' ), 2 );
                if ( '' === $email && 2 === count( $item ) ) {
                    try {
                        $email = (string) $resolver->load( new Ref( $item[0], $item[1] ) )->get_billing_email();
                    } catch ( GoneEntity $e ) {
                        $email = '';
                    }
                }
                return [
                    'email'  => $email,
                    'reason' => (string) ( $output['delivery']['reason'] ?? $row['error'] ?? '' ),
                    'at'     => empty( $row['finished_at'] ) ? null : VersionStore::to_iso( (string) $row['finished_at'] ),
                ];
            },
            $rows
        );
    }

    /**
     * Activates the hidden workflow and starts its run; the run id locks the broadcast.
     *
     * @param array $broadcast
     * @return true|\WP_Error
     */
    private static function start( array $broadcast ) {
        self::unschedule( $broadcast['id'] );
        $id         = $broadcast['workflowId'];
        $trigger    = StepRegistry::get( Manual::ID );
        $dispatcher = Runtime::dispatcher();
        if ( ! $trigger instanceof Trigger || ! $dispatcher ) {
            return new \WP_Error( 'yaymatik_no_runtime', __( 'The workflow engine is not running.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
        }
        $active = WorkflowStore::is_active( $id ) ? true : WorkflowStore::activate( $id );
        if ( true !== $active ) {
            return $active;
        }
        $refusal = '';
        $run_id  = $dispatcher->start( (array) WorkflowStore::find( $id, true ), $trigger, Manual::event(), $refusal );
        if ( ! $run_id ) {
            WorkflowStore::deactivate( $id );
            return new \WP_Error( 'yaymatik_run_refused', '' !== $refusal ? $refusal : __( 'The broadcast couldn’t start. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
        }
        $saved = BroadcastStore::update(
            $broadcast['id'],
            [
                'run_id'  => $run_id,
                'send_at' => null,
            ]
        );
        if ( ! $saved ) {
            // The run_id is what locks it against a second send, so a run it can't record must not go out.
            RunStore::save(
                $run_id,
                [
                    'status' => RunStore::STATUS_CANCELLED,
                    'error'  => __( 'The broadcast couldn’t start its run, so it didn’t send. Try again.', 'yaymatik-automation-for-woocommerce' ),
                ]
            );
            WorkflowStore::deactivate( $id );
            return self::write_failed();
        }
        return true;
    }

    /**
     * Why it can't be sent; null when it can.
     *
     * @param array $broadcast
     */
    private static function problem( array $broadcast ): ?string {
        if ( ! SegmentStore::find( $broadcast['segmentId'] ) ) {
            return __( 'Choose a segment to send to.', 'yaymatik-automation-for-woocommerce' );
        }
        $graph = self::graph( $broadcast['segmentId'], $broadcast['email'] );
        if ( is_wp_error( $graph ) ) {
            return $graph->get_error_message();
        }
        $errors = Validator::errors(
            [
                'name'  => self::name( $broadcast['email'] ),
                'graph' => $graph,
            ]
        );
        return $errors ? $errors[0]['message'] : null;
    }

    /**
     * Runs `$work( $broadcast )` under its workflow's lock, on a broadcast read inside it; refused once sending started.
     *
     * @param int      $id
     * @param callable $work
     * @return mixed What `$work` returns, or a WP_Error.
     */
    private static function locked( int $id, callable $work ) {
        $broadcast = BroadcastStore::find( $id );
        if ( ! $broadcast ) {
            return self::not_found();
        }
        return WorkflowStore::locked(
            $broadcast['workflowId'],
            function () use ( $id, $work ) {
                $broadcast = BroadcastStore::find( $id );
                if ( ! $broadcast ) {
                    return self::not_found();
                }
                if ( $broadcast['runId'] ) {
                    return new \WP_Error( 'yaymatik_broadcast_locked', __( 'It has started sending, so it can’t be changed.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
                }
                return $work( $broadcast );
            }
        );
    }

    /**
     * The email built for the segment's first customer.
     *
     * @param mixed $input
     * @return array `compose_email()` output with `to`, `sample`, `customer`.
     */
    private static function compose( $input ): array {
        list( $segment_id, $email ) = self::input( $input );
        $step                       = StepRegistry::get( SendEmail::ID );
        $step                       = $step instanceof SendEmail ? $step : new SendEmail();
        $config                     = $step->sanitize( [ 'to' => '{{ customer.email }}' ] + $email );
        $ref                        = self::first_customer( $segment_id );
        $scope                      = new Scope(
            [
                'trigger' => $ref ? [ CustomerData::ID => $ref ] : [],
                'steps'   => [],
            ]
        );
        $values                     = $ref ? $scope : new SampleValues( $scope, array_intersect_key( DataRegistry::items(), array_flip( array_merge( DataRegistry::ALWAYS, [ CustomerData::ID ] ) ) ) );
        $built                      = $step->compose_email( $config, $values, SendEmail::MODE_PREVIEW, '#' );
        $built['to']                = $step->email_recipient( $config, $values );
        $built['sample']            = ! $ref;
        $built['customer']          = $ref ? $built['to'] : null;
        return $built;
    }

    /**
     * @param int $segment_id
     */
    private static function first_customer( int $segment_id ): ?Ref {
        $compiler = SegmentStore::find( $segment_id ) ? Lists::compiler( 'customers' ) : null;
        if ( ! $compiler ) {
            return null;
        }
        try {
            list( $sql, $params ) = $compiler->ids( self::graph_query( $segment_id ), null, 1 );
            $ids                  = ( new WpdbRunner() )->col( $sql, $params );
        } catch ( InvalidQuery | \RuntimeException $e ) {
            return null;
        }
        return $ids ? CustomerEntity::current()->ref( (int) $ids[0] ) : null;
    }

    /**
     * Get customers' query in the hidden workflow.
     *
     * @param int $segment_id
     */
    private static function graph_query( int $segment_id ): array {
        $graph = self::graph( $segment_id, [] );
        $get   = is_wp_error( $graph ) ? [] : ( GraphSchema::by_id( $graph['nodes'] )['get']['data']['config'] ?? [] );
        return [
            'match' => $get['match'] ?? 'all',
            'rules' => $get['rules'] ?? [],
            'sort'  => 'asc',
        ];
    }

    /**
     * The segment id and email of a request, cleaned as Send email cleans them.
     *
     * @param mixed $input
     * @return array [ int $segment_id, array $email ]
     */
    private static function input( $input ): array {
        $input  = is_array( $input ) ? $input : [];
        $raw    = is_array( $input['email'] ?? null ) ? $input['email'] : [];
        $step   = StepRegistry::get( SendEmail::ID );
        $step   = $step instanceof SendEmail ? $step : new SendEmail();
        $config = $step->sanitize( array_intersect_key( $raw, array_flip( self::EMAIL_KEYS ) ) );
        return [
            max( 0, (int) ( $input['segmentId'] ?? 0 ) ),
            array_intersect_key( $config, array_flip( self::EMAIL_KEYS ) ),
        ];
    }

    /**
     * The hidden workflow's name: shown in run history and alerts.
     *
     * @param array $email
     */
    private static function name( array $email ): string {
        /* translators: %s: the broadcast's subject */
        return sprintf( __( 'Broadcast: %s', 'yaymatik-automation-for-woocommerce' ), '' !== ( $email['subject'] ?? '' ) ? $email['subject'] : __( '(no subject)', 'yaymatik-automation-for-woocommerce' ) );
    }

    /**
     * When it was sent, is scheduled, or last changed.
     *
     * @param array      $broadcast
     * @param array|null $run
     */
    private static function date( array $broadcast, ?array $run ): string {
        if ( $run ) {
            return VersionStore::to_iso( (string) $run['started_at'] );
        }
        return VersionStore::to_iso( $broadcast['sendAt'] ?? $broadcast['updatedAt'] );
    }

    /**
     * @param int $id
     */
    private static function unschedule( int $id ): void {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::SEND_HOOK, [ $id ], ActionSchedulerQueue::GROUP );
        }
    }

    /**
     * @param string      $source
     * @param string      $target
     * @param string|null $handle
     */
    private static function edge( string $source, string $target, ?string $handle = null ): array {
        return [
            'id'     => "{$source}-{$target}",
            'source' => $source,
            'target' => $target,
        ] + ( null === $handle ? [] : [ 'sourceHandle' => $handle ] );
    }

    private static function not_found(): \WP_Error {
        return new \WP_Error( 'yaymatik_broadcast_not_found', __( 'This broadcast no longer exists.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }

    private static function write_failed(): \WP_Error {
        return new \WP_Error( 'yaymatik_broadcast_not_saved', __( 'The broadcast couldn’t be saved. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
    }
}
