<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;
use YayMatik\Workflow\Triggers\CalledBy;

defined( 'ABSPATH' ) || exit;

/** Collects trigger events during a request and starts their runs at shutdown; never throws into the host request. */
final class Dispatcher {

    // Within RATE_WINDOW seconds, LOOP_LIMIT counts a workflow's runs started by other runs on one subject: a loop
    // through several workflows comes back to the same subject, even when one of its events lost the parent and each
    // lap has a new root. One run each for hundreds of customers, or a bulk edit (plain events), never trips it.
    public const MAX_DEPTH   = 5;
    public const RATE_WINDOW = 60;
    public const LOOP_LIMIT  = 100;

    // The run limit's windows slide: the last hour and the last 24 hours, not clock hours or days.
    private const RUN_WINDOWS = [
        'perHour' => 3600,
        'perDay'  => 86400,
    ];

    // CEILING turns a workflow off; CHAINED_CEILING and TREE_LIMIT only refuse starts by other runs.
    public const CEILING         = 1000;
    public const CHAINED_CEILING = 5000;
    public const TREE_LIMIT      = 10000;

    /** @var RunRepository */
    private $runs;

    /** @var Queue */
    private $queue;

    /** @var Workflows */
    private $workflows;

    /** @var callable fn( int $run_id ): void */
    private $run_inline;

    /** @var callable fn(): ?array, see `Worker::current()`. */
    private $current;

    /** @var array[] Key => [ trigger, args, parent run or null ]. */
    private $events = [];

    /** @var true[] Workflow ids the rate limit turned off in this request. */
    private $paused = [];

    /** @var callable fn(): Trigger[] */
    private $triggers;

    /** @var true[] Trigger ids with a listener. */
    private $listening = [];

    /** @var array[] Trigger id => its active workflows, for one `flush()`. */
    private $active = [];

    /** @var array[] Workflow id => `RunRepository::recent_counts()` plus the runs started since, for one `flush()`. */
    private $counts = [];

    /** @var int When `$counts` was last emptied: `start()` runs outside `flush()` too, and a long process must see the window slide. */
    private $counts_since = 0;

    /** @var int[] Root run id => runs in its tree, for one `flush()`. */
    private $trees = [];

    /** @var array[] Root run id => workflow id => [ name, starts refused ], for one `flush()`. */
    private $refused = [];

    /** @var int[] Workflow id => starts refused over `CEILING` by a trigger that doesn't pause, for one `flush()`. */
    private $over_ceiling = [];

    /** @var array[] Workflow id => [ since, count, last ] of the starts its run limit refused, until written. */
    private $limited = [];

    /**
     * @param RunRepository $runs
     * @param Queue         $queue
     * @param Workflows     $workflows
     * @param callable      $run_inline Runs a run now, when there is no queue.
     * @param callable      $current
     * @param callable      $triggers Returns the registered triggers.
     */
    public function __construct( RunRepository $runs, Queue $queue, Workflows $workflows, callable $run_inline, callable $current, callable $triggers ) {
        $this->runs       = $runs;
        $this->queue      = $queue;
        $this->workflows  = $workflows;
        $this->run_inline = $run_inline;
        $this->current    = $current;
        $this->triggers   = $triggers;
    }

    /** Listens to the active triggers, and to those a change adds, and flushes at shutdown. */
    public function register(): void {
        add_action( 'yaymatik_active_triggers_changed', [ $this, 'listen_active' ] );
        $this->listen_active();
        add_action( 'shutdown', [ $this, 'flush' ] );
    }

    /** Adds the listeners still missing; all of them when the list can't be read. One stays until the process ends: `dispatch()` then finds no workflow. */
    public function listen_active(): void {
        $active = $this->workflows->active_trigger_ids();
        foreach ( ( $this->triggers )() as $trigger ) {
            $id = $trigger->id();
            if ( isset( $this->listening[ $id ] ) || ( null !== $active && ! in_array( $id, $active, true ) ) ) {
                continue;
            }
            $this->listening[ $id ] = true;
            $trigger->listen(
                function ( array $args ) use ( $trigger ) {
                    $this->collect( $trigger, $args );
                }
            );
        }
    }

    /**
     * Remembers an event until the end of the request; the same event twice counts once.
     *
     * @param Trigger $trigger
     * @param array   $args
     * @param string  $event_id Tells apart two events with the same args.
     */
    public function collect( Trigger $trigger, array $args, string $event_id = '' ): void {
        try {
            $key = $trigger->id() . '|' . wp_json_encode( $args ) . '|' . $event_id;
            if ( isset( $this->events[ $key ] ) ) {
                return;
            }
            // Decided now: by shutdown the run that caused the event has finished.
            $this->events[ $key ] = [
                'trigger' => $trigger,
                'args'    => $args,
                'parent'  => ( $this->current )(),
            ];
        } catch ( \Throwable $e ) {
            Logger::error( "Could not record an event for {$trigger->id()}: " . $e->getMessage(), [ 'args' => self::loggable( $args ) ] );
        }
    }

    /** Starts the collected events' runs, including events raised by runs that went inline. */
    public function flush(): void {
        while ( $this->events ) {
            $events       = $this->events;
            $this->events = [];
            foreach ( $events as $event ) {
                $this->dispatch( $event['trigger'], $event['args'], $event['parent'] );
            }
        }
        $this->note_refused();
        $this->note_limited();
        foreach ( $this->over_ceiling as $id => $count ) {
            Logger::error( "Workflow {$id}: {$count} stock starts refused over " . self::CEILING . ' runs within ' . self::RATE_WINDOW . ' seconds. The workflow stays on.', [ 'workflow_id' => $id ] );
        }
        // Per flush, not per process: one long Action Scheduler process would miss a workflow activated meanwhile.
        $this->active       = [];
        $this->counts       = [];
        $this->trees        = [];
        $this->refused      = [];
        $this->over_ceiling = [];
    }

    /**
     * A queued run after the loop and rate checks, without claim, match or queue (dev scripts call it).
     *
     * @param array      $workflow
     * @param Trigger    $trigger
     * @param array      $args
     * @param array|null $parent_run
     * @param array|null $refs       `$trigger->resolved_refs( $args )` when already loaded.
     * @param string     $refusal
     * @param string[]   $about      Index keys of the people a called run is for, written with the run.
     * @return int Run id; 0 when no run was started.
     */
    public function start_run( array $workflow, Trigger $trigger, array $args, ?array $parent_run = null, ?array $refs = null, string &$refusal = '', array $about = [] ): int {
        $workflow_id = (int) $workflow['id'];
        $context     = [
            'workflow_id' => $workflow_id,
            'subject'     => $trigger->subject( $args ),
        ];
        $depth       = $parent_run ? (int) $parent_run['depth'] + 1 : 0;
        if ( $depth > self::MAX_DEPTH ) {
            Logger::error( "Workflow {$workflow_id} not started: runs started each other more than " . self::MAX_DEPTH . ' levels deep.', $context );
            /* translators: %d: number of levels */
            $refusal = sprintf( __( 'Workflows started each other more than %d levels deep.', 'yaymatik-automation-for-woocommerce' ), self::MAX_DEPTH );
            return 0;
        }
        if ( isset( $this->paused[ $workflow_id ] ) ) {
            $refusal = __( 'The workflow was turned off for starting too many runs.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        if ( $parent_run && $this->in_chain( $workflow_id, (int) $parent_run['id'] ) ) {
            // A workflow never restarts itself through the runs it caused.
            $refusal = __( 'The workflow is already running in this chain of runs.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $counts = &$this->counts_of( $workflow_id );
        $chains = '' === $context['subject'] ? $counts['chained'] : ( $counts['subjects'][ $context['subject'] ] ?? 0 );
        $reason = '';
        if ( $chains >= self::LOOP_LIMIT ) {
            $reason = self::LOOP_LIMIT . ' runs started by other runs' . ( '' === $context['subject'] ? '' : " on {$context['subject']}" );
        } elseif ( ! $depth && $counts['direct'] >= self::CEILING ) {
            if ( ! $trigger->pauses_at_ceiling() ) {
                $this->over_ceiling[ $workflow_id ] = ( $this->over_ceiling[ $workflow_id ] ?? 0 ) + 1;
                $refusal                            = __( 'Too many stock changes at once: this start was refused.', 'yaymatik-automation-for-woocommerce' );
                return 0;
            }
            $reason = self::CEILING . ' runs';
        }
        if ( $reason ) {
            $this->paused[ $workflow_id ] = true;
            Logger::error( "Workflow {$workflow_id} paused: {$reason} within " . self::RATE_WINDOW . ' seconds. Turning it off.', $context );
            $this->workflows->deactivate( $workflow_id );
            $refusal = __( 'The workflow was turned off for starting too many runs.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $root_id = $parent_run ? (int) $parent_run['root_run_id'] : 0;
        if ( $parent_run && ( $counts['chained'] >= self::CHAINED_CEILING || $this->tree_size( $root_id ) >= self::TREE_LIMIT ) ) {
            $this->refuse( $workflow, $root_id );
            $refusal = __( 'Too many runs were started by other runs.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $version_id = $this->workflows->live_version_id( $workflow_id );
        if ( ! $version_id ) {
            Logger::error( "Workflow {$workflow_id} not started: it has no saved version.", $context );
            $refusal = __( 'The workflow has no saved version.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $refs = $refs ?? $trigger->resolved_refs( $args );
        if ( null === $refs ) {
            return 0;
        }

        // Last, so a start that would not have happened anyway is never counted as refused.
        if ( $this->over_run_limit( $workflow, $counts ) ) {
            $refusal = __( 'The workflow is over its run limit.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }

        $run_id = $this->runs->create_run(
            [
                'workflow_id'   => $workflow_id,
                'version_id'    => $version_id,
                'trigger_id'    => $trigger->id(),
                'subject'       => $context['subject'],
                // Refs and trigger-time facts only, never whole objects.
                'scope'         => ( new Scope( [ 'trigger' => $refs ], null, [] ) )->to_array(),
                'parent_run_id' => $parent_run ? (int) $parent_run['id'] : 0,
                'root_run_id'   => $root_id,
                'depth'         => $depth,
                'about'         => $about,
            ]
        );
        if ( $run_id ) {
            if ( $parent_run ) {
                ++$counts['chained'];
                $counts['subjects'][ $context['subject'] ] = ( $counts['subjects'][ $context['subject'] ] ?? 0 ) + 1;
                $this->trees[ $root_id ]                   = $this->tree_size( $root_id ) + 1;
            } else {
                ++$counts['direct'];
            }
            foreach ( array_keys( $counts['started'] ?? [] ) as $window ) {
                ++$counts['started'][ $window ];
            }
        }
        return $run_id;
    }

    /**
     * Whether the workflow's run limit refuses this start; counts the refusal.
     *
     * @param array $workflow
     * @param array $counts   From `counts_of()`.
     */
    private function over_run_limit( array $workflow, array &$counts ): bool {
        $workflow_id = (int) $workflow['id'];
        foreach ( self::RUN_WINDOWS as $key => $seconds ) {
            $max = (int) ( $workflow['settings']['runLimit'][ $key ] ?? 0 );
            if ( $max < 1 ) {
                continue;
            }
            // Keyed by the limit too: a count stops at it, so a raised limit must read again.
            $window = "{$key}:{$max}";
            if ( ! isset( $counts['started'][ $window ] ) ) {
                $counts['started'][ $window ] = $this->started_since( $workflow_id, $seconds, $max );
            }
            if ( $counts['started'][ $window ] >= $max ) {
                $this->refuse_over_limit( $workflow );
                return true;
            }
        }
        return false;
    }

    /**
     * Fails open: a query that fails starts the run.
     *
     * @param int $workflow_id
     * @param int $seconds
     * @param int $cap
     */
    private function started_since( int $workflow_id, int $seconds, int $cap ): int {
        try {
            return $this->runs->started_since( $workflow_id, $seconds, $cap );
        } catch ( \Throwable $e ) {
            Logger::error( "Workflow {$workflow_id}: its runs could not be counted for the run limit: " . $e->getMessage(), [ 'workflow_id' => $workflow_id ] );
            return 0;
        }
    }

    /**
     * Counted in memory until the counter is written; a refusal is the setting at work, so it is not logged.
     *
     * @param array $workflow
     */
    private function refuse_over_limit( array $workflow ): void {
        $id = (int) $workflow['id'];
        if ( ! isset( $this->limited[ $id ] ) ) {
            $this->limited[ $id ] = [
                'since' => (int) strtotime( (string) ( $workflow['activatedAt'] ?? '' ) ),
                'count' => 0,
                'last'  => 0,
            ];
        }
        ++$this->limited[ $id ]['count'];
        $this->limited[ $id ]['last'] = time();
    }

    /** One write per workflow, never a throw into the host request. */
    private function note_limited(): void {
        foreach ( $this->limited as $id => $note ) {
            try {
                $this->runs->note_refused_starts( $id, $note['since'], $note['count'], $note['last'] );
            } catch ( \Throwable $e ) {
                Logger::error( "Workflow {$id}: refused starts not counted: " . $e->getMessage(), [ 'workflow_id' => $id ] );
            }
        }
        $this->limited = [];
    }

    /**
     * What the workflow's recent runs add up to, read once per flush.
     *
     * @param int $workflow_id
     */
    private function &counts_of( int $workflow_id ): array {
        if ( time() - $this->counts_since >= self::RATE_WINDOW ) {
            $this->counts       = [];
            $this->trees        = [];
            $this->counts_since = time();
        }
        $this->counts[ $workflow_id ] = $this->counts[ $workflow_id ] ?? $this->runs->recent_counts( $workflow_id, self::RATE_WINDOW );
        return $this->counts[ $workflow_id ];
    }

    /**
     * @param int $root_id
     */
    private function tree_size( int $root_id ): int {
        $this->trees[ $root_id ] = $this->trees[ $root_id ] ?? $this->runs->tree_size( $root_id );
        return $this->trees[ $root_id ];
    }

    /**
     * A start over a chained limit: logged once per workflow, counted for the root run's note.
     *
     * @param array $workflow
     * @param int   $root_id
     */
    private function refuse( array $workflow, int $root_id ): void {
        $id = (int) $workflow['id'];
        if ( ! isset( $this->refused[ $root_id ][ $id ] ) ) {
            Logger::error( "Workflow {$id}: runs started by other runs are refused over the limit of " . self::CHAINED_CEILING . ' per workflow or ' . self::TREE_LIMIT . ' per root run.', [ 'root_run_id' => $root_id ] );
            $this->refused[ $root_id ][ $id ] = [
                'name'    => (string) ( $workflow['name'] ?? '' ),
                'refused' => 0,
            ];
        }
        ++$this->refused[ $root_id ][ $id ]['refused'];
    }

    /** One note per workflow on the root run: the run's status stays. */
    private function note_refused(): void {
        foreach ( $this->refused as $root_id => $workflows ) {
            try {
                $run = $this->runs->find_run( $root_id );
                if ( ! $run ) {
                    continue;
                }
                $notes = [];
                foreach ( $workflows as $workflow ) {
                    /* translators: 1: number of runs, 2: workflow name */
                    $notes[] = sprintf( __( '%1$d runs of “%2$s” were not started: chained run limit.', 'yaymatik-automation-for-woocommerce' ), $workflow['refused'], $workflow['name'] );
                }
                $this->runs->save_run( $root_id, [ 'error' => trim( $run['error'] . "\n" . implode( "\n", $notes ) ) ] );
            } catch ( \Throwable $e ) {
                Logger::error( "Could not note the refused runs on run {$root_id}: " . $e->getMessage() );
            }
        }
    }

    /**
     * One workflow's run for an event, started and queued; for a trigger that picks its workflow itself.
     *
     * @param array   $workflow
     * @param Trigger $trigger
     * @param array   $args
     * @param string  $refusal
     * @return int Run id; 0 when no run was started.
     */
    public function start( array $workflow, Trigger $trigger, array $args, string &$refusal = '' ): int {
        $run_id = $this->start_run( $workflow, $trigger, $args, null, null, $refusal );
        // Outside `flush()` (an Interval tick), nothing writes the counter later.
        $this->note_limited();
        if ( $run_id ) {
            $this->queue_run( $run_id );
        }
        return $run_id;
    }

    /**
     * A test run of the workflow's latest saved version on the picked id; it never claims, counts or reads a limit. Left queued for the caller to run.
     *
     * @param array  $workflow From `Workflows::find()`.
     * @param int    $picked   The order or user id the trigger's `test_pick()` asks for; 0 when it asks for none.
     * @param string $refusal
     * @param bool   $matched  Whether the trigger's settings would let a live run start for this event.
     * @return int Run id; 0 when no run was started.
     */
    public function start_test( array $workflow, int $picked, string &$refusal = '', bool &$matched = true ): int {
        $workflow_id = (int) $workflow['id'];
        $graph       = is_array( $workflow['draft'] ?? null ) ? $workflow['draft'] : $workflow['graph'];
        if ( ProUsage::of( $graph ) ) {
            $refusal = __( 'This workflow needs YayMatik Pro.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $node    = GraphSchema::trigger( $graph['nodes'] ?? [] );
        $trigger = null;
        foreach ( ( $this->triggers )() as $registered ) {
            if ( $registered->id() === ( $node['data']['block'] ?? '' ) ) {
                $trigger = $registered->configured( (array) ( $node['data']['config'] ?? [] ) );
            }
        }
        if ( ! $trigger || null === $trigger->test_pick() ) {
            $refusal = __( 'This trigger can’t start a test run.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $version_id = $this->workflows->latest_version_id( $workflow_id );
        if ( ! $version_id ) {
            $refusal = __( 'The workflow has no saved version.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $due = $trigger instanceof ExtensionTrigger ? $trigger->due() : null;
        try {
            $args = $trigger->test_args( $picked );
        } catch ( DueUnavailable $e ) {
            /* translators: 1: what is due, e.g. "Reward expiry", 2: why its list couldn't be read */
            $refusal = sprintf( __( 'Couldn’t read %1$s: %2$s', 'yaymatik-automation-for-woocommerce' ), (string) $due['label'], $e->getMessage() );
            return 0;
        }
        if ( ! $args && $due ) {
            $refusal = __( 'Nothing is due in the next year.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $refs = $trigger->resolved_refs( $args );
        if ( null === $refs ) {
            $refusal = 'customer' === $trigger->test_pick() ? __( 'No customer with this id.', 'yaymatik-automation-for-woocommerce' ) : __( 'No order with this id.', 'yaymatik-automation-for-woocommerce' );
            return 0;
        }
        $context = $trigger->context( $args );
        $matched = null !== $context && $trigger->matches( $context, (array) ( $node['data']['config'] ?? [] ) );
        $run_id  = $this->runs->create_run(
            [
                'workflow_id' => $workflow_id,
                'version_id'  => $version_id,
                'trigger_id'  => $trigger->id(),
                'subject'     => $trigger->subject( $args ),
                'scope'       => ( new Scope( [ 'trigger' => $refs ], null, [] ) )->to_array(),
                'mode'        => RunStore::MODE_TEST,
            ]
        );
        if ( ! $run_id ) {
            $refusal = __( 'The test run could not be saved.', 'yaymatik-automation-for-woocommerce' );
        }
        return $run_id;
    }

    /**
     * Another workflow's run for a Call workflow step: once per calling step, always queued, never inline.
     *
     * @param int      $workflow_id
     * @param array    $inputs
     * @param int      $caller_run_id
     * @param string   $key
     * @param bool     $reopened
     * @param string[] $about   Index keys of who the call is for (`RunStore::person_key()`); none: the caller's own,
     *                          so a chain of calls stays linked to the person its first run was about.
     */
    public function call( int $workflow_id, array $inputs, int $caller_run_id, string $key, bool $reopened, array $about = [] ): CallResult {
        try {
            // An empty key would make the subject `call:`, which is the count bucket and matches every call in a lookup.
            if ( '' === $key ) {
                return CallResult::failed( __( 'The call has no step key.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $caller = $this->runs->find_run( $caller_run_id );
            if ( ! $caller ) {
                return CallResult::skipped( __( 'The calling run is gone.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $calling = new CalledBy();
            // Before every other check: the call was made, and a Replay must not start it twice, whatever the workflow is now.
            $child = $reopened ? $this->runs->run_by_subject( $workflow_id, $calling->subject( [ 'call' => $key ] ) ) : 0;
            if ( $child ) {
                return CallResult::started( $child );
            }
            // No inline run: it would use the caller's slice, and leave `Worker::current()` empty.
            if ( ! $this->queue->available() ) {
                return CallResult::skipped( __( 'Calling a workflow needs Action Scheduler, which WooCommerce includes.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $checked = $this->checked_call( $workflow_id, $inputs );
            if ( $checked['refused'] ) {
                return $checked['refused'];
            }
            $workflow = $checked['workflow'];
            $trigger  = $checked['trigger'];
            $accepted = $checked['accepted'];
            $refusal  = '';
            $run_id   = $this->start_run(
                $workflow,
                $trigger,
                [
                    'inputs' => $accepted['values'],
                    'call'   => $key,
                ],
                $caller,
                null,
                $refusal,
                $about ? $about : $this->runs->person_keys( $caller_run_id )
            );
            $this->note_limited();
            if ( ! $run_id ) {
                return '' === $refusal ? CallResult::failed( __( 'The called workflow’s run could not be saved.', 'yaymatik-automation-for-woocommerce' ) ) : CallResult::skipped( $refusal );
            }
            if ( ! $this->queue->enqueue( $run_id ) ) {
                Logger::error( "Run {$run_id}: could not queue it.", [ 'run_id' => $run_id ] );
            }
            return CallResult::started( $run_id );
        } catch ( \Throwable $e ) {
            Logger::error( "Could not call workflow {$workflow_id}: " . $e->getMessage(), [ 'run_id' => $caller_run_id ] );
            return CallResult::failed( __( 'The called workflow could not be started.', 'yaymatik-automation-for-woocommerce' ) );
        }
    }

    /**
     * Why a call of this workflow with these inputs would not start a run, or null when it would; writes nothing.
     *
     * @param int   $workflow_id
     * @param array $given       Input key => `[ 'text' => string, 'value' => scalar|null ]`.
     */
    public function call_check( int $workflow_id, array $given ): ?CallResult {
        return $this->checked_call( $workflow_id, $given )['refused'];
    }

    /**
     * The checks a call makes before its run is created, and what it starts with when they pass.
     *
     * @param int   $workflow_id
     * @param array $given
     * @return array{refused: ?CallResult, workflow: ?array, trigger: ?Trigger, accepted: array}
     */
    private function checked_call( int $workflow_id, array $given ): array {
        $refuse   = fn( CallResult $result ) => [
            'refused'  => $result,
            'workflow' => null,
            'trigger'  => null,
            'accepted' => [],
        ];
        $workflow = $this->workflows->find( $workflow_id );
        if ( ! $workflow ) {
            return $refuse( CallResult::skipped( __( 'The called workflow was deleted.', 'yaymatik-automation-for-woocommerce' ) ) );
        }
        if ( ! $this->workflows->is_active( $workflow_id ) ) {
            return $refuse( CallResult::skipped( __( 'The called workflow is off.', 'yaymatik-automation-for-woocommerce' ) ) );
        }
        $node = GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] );
        if ( CalledBy::ID !== ( $node['data']['block'] ?? '' ) ) {
            return $refuse( CallResult::skipped( __( 'The called workflow doesn’t start with “Called by workflow” any more.', 'yaymatik-automation-for-woocommerce' ) ) );
        }
        $calling = new CalledBy();
        $trigger = $calling->configured( (array) ( $node['data']['config'] ?? [] ) );
        if ( ! $this->listens( $workflow, $calling ) ) {
            return $refuse( CallResult::skipped( __( 'The called workflow’s inputs need fixing before it can be called.', 'yaymatik-automation-for-woocommerce' ) ) );
        }
        if ( ProUsage::of( $workflow['graph'] ) ) {
            return $refuse( CallResult::skipped( __( 'The called workflow needs YayMatik Pro.', 'yaymatik-automation-for-woocommerce' ) ) );
        }
        $accepted = $trigger->accept( $given );
        if ( null !== $accepted['skipped'] ) {
            return $refuse( CallResult::skipped( $accepted['skipped'] ) );
        }
        if ( null !== $accepted['failed'] ) {
            return $refuse( CallResult::failed( $accepted['failed'] ) );
        }
        return [
            'refused'  => null,
            'workflow' => $workflow,
            'trigger'  => $trigger,
            'accepted' => $accepted,
        ];
    }

    /**
     * The trigger's active workflows, read once per flush. A workflow that needs YayMatik Pro while it isn't here doesn't
     * start: a skipped rule would read as true.
     *
     * @param Trigger $trigger
     */
    private function active_for( Trigger $trigger ): array {
        $this->active[ $trigger->id() ] ??= array_values( array_filter( $this->workflows->active_for_trigger( $trigger->id() ), fn( array $workflow ) => ! ProUsage::of( $workflow['graph'] ) ) );
        return $this->active[ $trigger->id() ];
    }

    /**
     * The active workflows whose trigger node is this trigger with a valid config, as `dispatch()` starts them.
     *
     * @param Trigger $trigger
     */
    public function listening( Trigger $trigger ): array {
        return array_values( array_filter( $this->active_for( $trigger ), fn( array $workflow ) => $this->listens( $workflow, $trigger ) ) );
    }

    /**
     * Starts the runs one page of a due-date trigger's items needs: for each listening workflow whose fire day for
     * `$due_day` is the run day (or the day before, `$catch_up`), was swept after it was activated, and whose item is still ahead.
     * Each (workflow, item, due day) is claimed once, a yearly item once a year, with an expiry; a start that is refused gives its claim back.
     *
     * @param ExtensionTrigger $trigger
     * @param array[]          $items    From `DueList::page()`, due on `$due_day`.
     * @param string           $due_day
     * @param string           $run_day  The store day the chain sweeps; its fire days are this day and, `$catch_up`, the day before.
     * @param bool             $catch_up Yesterday's list of this trigger didn't finish.
     * @param int              $now
     * @param DueFollow        $follow
     * @return int[]|null `started`, `refused`; null when the page's live runs couldn't be read and it started nothing.
     */
    public function due( ExtensionTrigger $trigger, array $items, string $due_day, string $run_day, bool $catch_up, int $now, DueFollow $follow ): ?array {
        $counts = [
            'started' => 0,
            'refused' => 0,
        ];
        try {
            $fire_days = $catch_up ? [ $run_day, DueTiming::shift( $run_day, -1 ) ] : [ $run_day ];
            // A chain that runs past midnight: "still ahead" is about now.
            $today = DueTiming::today( $now );
            $takes = [];
            foreach ( $this->listening( $trigger ) as $workflow ) {
                $timing = DueTiming::of_graph( $workflow['graph'] );
                $fire   = $timing ? DueTiming::fire_day( $timing, $due_day ) : '';
                // Activating never fires for the past: a fire day counts only when its sweep came after the activation.
                if ( $timing && in_array( $fire, $fire_days, true ) && DueTiming::sweep_time( $fire ) > (int) strtotime( (string) ( $workflow['activatedAt'] ?? '' ) ) ) {
                    $takes[] = [ $workflow, $timing, $fire ];
                }
            }
            if ( ! $takes ) {
                return $counts;
            }
            $hashes = [];
            foreach ( $items as $item ) {
                $hashes[] = DueRunStore::hash( $trigger->id(), $item['id'] );
            }
            $found = $this->runs->live_due( $hashes, array_map( fn( array $take ) => (int) $take[0]['id'], $takes ) );
            if ( null === $found ) {
                // Unread, a run already on an item would be doubled: the chain stops unswept, and the next sweep catches up.
                return null;
            }
            $live = [];
            foreach ( $found as $run ) {
                $live[ $run['item_hash'] ][ $run['workflow_id'] ][] = $run;
            }
            $type = (string) $trigger->due()['type'];
            // A workflow with a live run on the item starts none: a waiting one on another date follows this one.
            foreach ( $items as $item ) {
                $args    = DueList::facts( $item ) + $item['args'];
                $context = $trigger->context( $args );
                $refs    = $context ? $trigger->resolved_refs( $args ) : null;
                if ( null === $refs ) {
                    continue;
                }
                foreach ( $takes as list( $workflow, $timing, $fire ) ) {
                    $node = GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] );
                    if ( ! DueTiming::ahead( $timing['when'], $item, $today, $now ) ) {
                        continue;
                    }
                    $runs = $live[ DueRunStore::hash( $trigger->id(), $item['id'] ) ][ (int) $workflow['id'] ] ?? [];
                    if ( DueList::YEARLY === $type ) {
                        // Another year's run is another occurrence: it neither blocks this one nor follows it.
                        $runs = array_filter( $runs, fn( array $run ) => 0 === strncmp( (string) $run['due_on'], $due_day, 4 ) );
                    }
                    if ( $runs && ! $this->follow_live( $runs, $trigger, $item, $due_day, $follow ) ) {
                        continue;
                    }
                    if ( ! $trigger->matches( $context, $node['data']['config'] ) ) {
                        continue;
                    }
                    list( $key, $expires ) = DueTiming::claim( $type, $trigger->id(), $item['id'], $due_day, $fire );
                    if ( ! $this->runs->claim_subject( (int) $workflow['id'], $key, 0, $expires ) ) {
                        continue;
                    }
                    $run_id = 0;
                    try {
                        $run_id = $this->start_run(
                            $workflow,
                            $trigger,
                            $args,
                            null,
                            [
                                DueTiming::ITEM      => $item['id'],
                                DueTiming::CLAIM_KEY => $key,
                            ] + $refs
                        );
                    } finally {
                        if ( ! $run_id ) {
                            $this->runs->release_subject( (int) $workflow['id'], $key );
                        }
                    }
                    if ( $run_id ) {
                        ++$counts['started'];
                        // Before its job: a move reported once the run is queued finds it. A failed link leaves it to the start check.
                        $this->runs->link_due( $run_id, (int) $workflow['id'], DueRunStore::hash( $trigger->id(), $item['id'] ), $due_day );
                        $this->queue_run( $run_id );
                    } else {
                        ++$counts['refused'];
                    }
                }
            }
        } catch ( \Throwable $e ) {
            Logger::error( "Could not start due-date runs for {$trigger->id()}: " . $e->getMessage() );
        }
        return $counts;
    }

    private function dispatch( Trigger $trigger, array $args, ?array $parent_run ): void {
        try {
            // Cheapest check first: most events have no workflow, so skip claiming (a write) and loading.
            $workflows = $this->active_for( $trigger );
            if ( ! $workflows ) {
                return;
            }
            if ( ! $trigger->claim( $args ) ) {
                $reason = $trigger->skip_reason( $args );
                if ( null !== $reason ) {
                    $this->skip_runs( $workflows, $trigger, $args, $reason, $parent_run );
                }
                return;
            }
            $context = $trigger->context( $args );
            $refs    = $context ? $trigger->resolved_refs( $args ) : null;
            if ( ! $context || null === $refs ) {
                return;
            }
            // Read once per event, after a match: most events match no workflow.
            $aliases = null;
            foreach ( $workflows as $workflow ) {
                $node = GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] );
                if ( ! $this->listens( $workflow, $trigger ) || ! $trigger->matches( $context, $node['data']['config'] ) ) {
                    continue;
                }
                $claims = $trigger->claims_per_workflow( $node['data']['config'] );
                $key    = $claims ? $trigger->claim_key( $args ) : '';
                if ( $claims && $this->claimed_elsewhere( $trigger, $args, (int) $workflow['id'], $aliases ) ) {
                    continue;
                }
                if ( $claims && ! $this->runs->claim_subject( (int) $workflow['id'], $key, $trigger->claim_cooldown( $node['data']['config'] ), self::claim_expiry( $trigger ) ) ) {
                    continue;
                }
                // Only the run that took the claim names it, so the Worker never frees another run's claim; `$refs` serves every workflow.
                $run_refs = $claims && ! isset( $refs[ DueTiming::CLAIM_KEY ] ) ? $refs + [ DueTiming::CLAIM_KEY => $key ] : $refs;
                $run_id   = 0;
                try {
                    $run_id = $this->start_run( $workflow, $trigger, $args, $parent_run, $run_refs );
                } finally {
                    // A run that never started must not use up the claim: the next event retries.
                    if ( $claims && ! $run_id ) {
                        $this->runs->release_subject( (int) $workflow['id'], $key );
                    }
                }
                if ( $run_id ) {
                    $this->queue_run( $run_id );
                }
            }
        } catch ( \Throwable $e ) {
            Logger::error( "Could not start workflows for {$trigger->id()}: " . $e->getMessage(), [ 'args' => self::loggable( $args ) ] );
        }
    }

    /**
     * Whether the workflow holds a claim under another key of the event's subject; a failed read counts as held, so this workflow starts nothing.
     *
     * @param Trigger       $trigger
     * @param array         $args
     * @param int           $workflow_id
     * @param string[]|null $aliases The event's other keys once read; null before.
     */
    private function claimed_elsewhere( Trigger $trigger, array $args, int $workflow_id, ?array &$aliases ): bool {
        try {
            $aliases = $aliases ?? $trigger->claim_aliases( $args );
            return $aliases && $this->runs->claimed_any( $workflow_id, $aliases );
        } catch ( \Throwable $e ) {
            Logger::error( "Workflow {$workflow_id} not started for {$trigger->id()}: " . $e->getMessage(), [ 'args' => self::loggable( $args ) ] );
            return true;
        }
    }

    /**
     * The store date a claim of this trigger expires on; null for one kept as long as its workflow.
     *
     * @param Trigger $trigger
     */
    private static function claim_expiry( Trigger $trigger ): ?string {
        $days = $trigger->claim_days();
        // Before DB 21 `trigger_claims` has no `expires_on`: such a claim is kept, as it can't be written with one.
        return $days > 0 && Schema::due_ready() ? wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS ) : null;
    }

    /**
     * Moves the waiting runs already on this item to `$due_day`; true when they all ended so the item starts fresh (a far move).
     *
     * @param array[]          $runs Live, of one workflow.
     * @param ExtensionTrigger $trigger
     * @param array            $item
     * @param string           $due_day
     * @param DueFollow        $follow
     */
    private function follow_live( array $runs, ExtensionTrigger $trigger, array $item, string $due_day, DueFollow $follow ): bool {
        $ended = true;
        foreach ( $runs as $run ) {
            $answer = RunStore::STATUS_WAITING === $run['status'] && $run['due_on'] !== $due_day ? $follow->move( (int) $run['run_id'], $trigger, $item, true ) : DueRunStore::SAME;
            $ended  = $ended && DueRunStore::ENDED === $answer;
        }
        return $ended;
    }

    /**
     * A finished skipped run, with the reason, for each workflow the refused event would have started.
     *
     * @param array[]    $workflows
     * @param Trigger    $trigger
     * @param array      $args
     * @param string     $reason
     * @param array|null $parent_run
     */
    private function skip_runs( array $workflows, Trigger $trigger, array $args, string $reason, ?array $parent_run ): void {
        $context = $trigger->context( $args );
        $refs    = $context ? $trigger->resolved_refs( $args ) : null;
        if ( ! $context || null === $refs ) {
            return;
        }
        $scope   = ( new Scope( [ 'trigger' => $refs ], null, [] ) )->to_array();
        $subject = $trigger->subject( $args );
        foreach ( $workflows as $workflow ) {
            $id = (int) $workflow['id'];
            if ( isset( $this->paused[ $id ] ) || ! $this->listens( $workflow, $trigger )
                || ! $trigger->matches( $context, GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['config'] ) ) {
                continue;
            }
            $version_id = $this->workflows->live_version_id( $id );
            if ( ! $version_id ) {
                continue;
            }
            $this->runs->create_run(
                [
                    'workflow_id'   => $id,
                    'version_id'    => $version_id,
                    'trigger_id'    => $trigger->id(),
                    'subject'       => $subject,
                    'scope'         => $scope,
                    'status'        => RunStore::STATUS_SKIPPED,
                    'error'         => $reason,
                    'parent_run_id' => $parent_run ? (int) $parent_run['id'] : 0,
                    'root_run_id'   => $parent_run ? (int) $parent_run['root_run_id'] : 0,
                    'depth'         => $parent_run ? (int) $parent_run['depth'] + 1 : 0,
                ]
            );
        }
    }

    /**
     * Whether the workflow's trigger node is this trigger with a valid config.
     *
     * @param array   $workflow
     * @param Trigger $trigger
     */
    private function listens( array $workflow, Trigger $trigger ): bool {
        $node = GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] );
        return $node && $node['data']['block'] === $trigger->id() && true === $trigger->validate( $node['data']['config'] );
    }

    /**
     * Without a queue the run goes now; if queueing fails, it stays queued.
     *
     * @param int $run_id
     */
    private function queue_run( int $run_id ): void {
        if ( ! $this->queue->available() ) {
            ( $this->run_inline )( $run_id );
            return;
        }
        if ( ! $this->queue->enqueue( $run_id ) ) {
            Logger::error( "Run {$run_id}: could not queue it.", [ 'run_id' => $run_id ] );
        }
    }

    /**
     * Whether the workflow already ran in the chain of runs that led here.
     *
     * @param int $workflow_id
     * @param int $run_id      Parent run.
     */
    private function in_chain( int $workflow_id, int $run_id ): bool {
        for ( $hops = 0; $run_id > 0 && $hops <= self::MAX_DEPTH; $hops++ ) {
            $run = $this->runs->find_run( $run_id );
            if ( ! $run ) {
                return false;
            }
            if ( (int) $run['workflow_id'] === $workflow_id ) {
                return true;
            }
            $run_id = (int) $run['parent_run_id'];
        }
        return false;
    }

    /**
     * Event args for a log line, emails left out: a log isn't erased with the person.
     *
     * @param array $args
     */
    private static function loggable( array $args ): array {
        return array_map( fn( $value ) => is_string( $value ) && false !== strpos( $value, '@' ) ? '[email]' : $value, $args );
    }
}
