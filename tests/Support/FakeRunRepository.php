<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Runtime\RunRepository;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\DueRunStore;

/** In-memory `runs` and `run_steps`, with the same rules as the stores (claim, finished_at, root id). */
class FakeRunRepository implements RunRepository {

    /** @var array[] Run id => row. */
    public $runs = [];

    /** @var array[] Step row id => row. */
    public $steps = [];

    /** @var array[] Workflow id => extra recent runs [ 'direct' => n, 'chained' => n, 'subjects' => [ subject => n ] ], added to the stored ones. */
    public $recent = [];

    /** @var int[] Root run id => extra runs in its tree, added to the stored ones. */
    public $tree = [];

    /** @var int How many recent_counts() and tree_size() calls were made. */
    public $count_queries = 0;

    /** @var string "Now" for claim_run(), GMT `Y-m-d H:i:s`. */
    public $now = '2026-10-12 10:00:00';

    /** @var array[] Each started_since() call: [ workflow id, seconds, cap ]. */
    public $started_queries = [];

    /** @var bool started_since() throws, as a failing query does. */
    public $started_fails = false;

    /** @var array[] Each note_refused_starts() call: [ workflow id, since, count, last ]. */
    public $refused_starts = [];

    /** @var int How many save_run() calls were made. */
    public $saves = 0;

    /** @var true[] `<workflow id>|<subject>` => held claim. */
    public $claims = [];

    /** @var string[] `<workflow id>|<subject>` => when it was claimed, GMT `Y-m-d H:i:s` (from `$now`). */
    public $claimed_at = [];

    /** @var string[] Claim key => its expiry, for claims that have one. */
    public $expires = [];

    /** @var array[] Run id => due link `[ workflow_id, item_hash, due_on ]`. */
    public $links = [];

    /** @var int `claimed_any()` calls. */
    public $alias_lookups = 0;

    /** @var int `live_due()` calls. */
    public $live_lookups = 0;

    /** @var bool `live_due()` reads null. */
    public $live_fails = false;

    /** @var int The next moves that fail as a failed query would. */
    public $move_fails = 0;

    /** @var int How many move_due() calls were made. */
    public $moves = 0;

    public function create_run( array $run ): int {
        $skipped           = RunStore::STATUS_SKIPPED === ( $run['status'] ?? '' );
        $id                = count( $this->runs ) + 1;
        $this->runs[ $id ] = [
            'id'            => $id,
            'workflow_id'   => (int) $run['workflow_id'],
            'version_id'    => (int) $run['version_id'],
            'trigger_id'    => (string) ( $run['trigger_id'] ?? '' ),
            'subject'       => (string) ( $run['subject'] ?? '' ),
            'status'        => $skipped ? RunStore::STATUS_SKIPPED : RunStore::STATUS_QUEUED,
            'position'      => null,
            'scope'         => $run['scope'] ?? [],
            'wait_until'    => null,
            'error'         => $skipped ? (string) ( $run['error'] ?? '' ) : null,
            'parent_run_id' => (int) ( $run['parent_run_id'] ?? 0 ),
            'root_run_id'   => (int) ( $run['root_run_id'] ?? 0 ) ? (int) $run['root_run_id'] : $id,
            'depth'         => (int) ( $run['depth'] ?? 0 ),
            'mode'          => RunStore::MODE_TEST === ( $run['mode'] ?? '' ) ? RunStore::MODE_TEST : RunStore::MODE_LIVE,
            'started_at'    => '2026-10-12 10:00:00',
            'finished_at'   => $skipped ? '2026-10-12 10:00:00' : null,
            'about'         => array_values( (array) ( $run['about'] ?? [] ) ),
        ];
        return $id;
    }

    public function find_run( int $id ): ?array {
        return $this->runs[ $id ] ?? null;
    }

    public function claim_run( int $id, array $from ): bool {
        $run = $this->runs[ $id ] ?? null;
        if ( ! $run || ! in_array( $run['status'], $from, true ) ) {
            return false;
        }
        // Like RunStore: a waiting run only once its time has come; wait_until stays.
        if ( RunStore::STATUS_WAITING === $run['status'] && null !== $run['wait_until'] && $run['wait_until'] > $this->now ) {
            return false;
        }
        $this->runs[ $id ]['status'] = RunStore::STATUS_RUNNING;
        return true;
    }

    public function save_run( int $id, array $fields ): bool {
        if ( ! isset( $this->runs[ $id ] ) ) {
            return false;
        }
        ++$this->saves;
        foreach ( [ 'position', 'scope', 'status', 'wait_until', 'error' ] as $key ) {
            if ( array_key_exists( $key, $fields ) ) {
                // Through JSON, as the table stores it.
                $this->runs[ $id ][ $key ] = json_decode( (string) wp_json_encode( $fields[ $key ] ), true );
            }
        }
        if ( in_array( $fields['status'] ?? '', RunStore::FINISHED, true ) ) {
            $this->runs[ $id ]['finished_at'] = '2026-10-12 10:00:01';
        }
        return true;
    }

    public function fail_run( int $id, array $fields ): bool {
        if ( ! isset( $this->runs[ $id ] ) || RunStore::STATUS_FAILED === $this->runs[ $id ]['status'] || in_array( $this->runs[ $id ]['status'], RunStore::FINISHED, true ) ) {
            return false;
        }
        return $this->save_run( $id, [ 'status' => RunStore::STATUS_FAILED ] + $fields );
    }

    public function requeue_run( int $id, ?array $position ): bool {
        if ( ! isset( $this->runs[ $id ] ) || RunStore::STATUS_FAILED !== $this->runs[ $id ]['status'] ) {
            return false;
        }
        $this->runs[ $id ]['status']      = RunStore::STATUS_QUEUED;
        $this->runs[ $id ]['error']       = null;
        $this->runs[ $id ]['finished_at'] = null;
        $this->runs[ $id ]['wait_until']  = null;
        $this->runs[ $id ]['position']    = null === $position ? null : json_decode( (string) wp_json_encode( $position ), true );
        return true;
    }

    public function recent_counts( int $workflow_id, int $seconds ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- interface signature.
        ++$this->count_queries;
        $stored   = array_filter( $this->live(), fn( array $run ) => $run['workflow_id'] === $workflow_id );
        $extra    = $this->recent[ $workflow_id ] ?? [];
        $chained  = array_filter( $stored, fn( array $run ) => $run['depth'] > 0 );
        $subjects = $extra['subjects'] ?? [];
        foreach ( $chained as $run ) {
            // One bucket for every call, as RunStore groups them.
            $bucket              = 0 === strpos( $run['subject'], 'call:' ) ? 'call:' : $run['subject'];
            $subjects[ $bucket ] = ( $subjects[ $bucket ] ?? 0 ) + 1;
        }
        return [
            'direct'   => count( $stored ) - count( $chained ) + ( $extra['direct'] ?? 0 ),
            'chained'  => count( $chained ) + ( $extra['chained'] ?? 0 ),
            'subjects' => $subjects,
        ];
    }

    public function started_since( int $workflow_id, int $seconds, int $cap ): int {
        $this->started_queries[] = [ $workflow_id, $seconds, $cap ];
        if ( $this->started_fails ) {
            throw new \RuntimeException( 'Could not read the runs' );
        }
        $cutoff  = strtotime( $this->now . ' UTC' ) - $seconds;
        $started = array_filter(
            $this->live(),
            fn( array $run ) => $run['workflow_id'] === $workflow_id && RunStore::STATUS_SKIPPED !== $run['status'] && strtotime( $run['started_at'] . ' UTC' ) >= $cutoff
        );
        return min( $cap, count( $started ) );
    }

    public function note_refused_starts( int $workflow_id, int $since, int $count, int $last ): void {
        $this->refused_starts[] = [ $workflow_id, $since, $count, $last ];
    }

    public function tree_size( int $root_run_id ): int {
        ++$this->count_queries;
        return count( array_filter( $this->runs, fn( array $run ) => $run['root_run_id'] === $root_run_id ) ) + ( $this->tree[ $root_run_id ] ?? 0 );
    }

    public function run_by_subject( int $workflow_id, string $subject ): int {
        foreach ( $this->live() as $run ) {
            if ( $run['workflow_id'] === $workflow_id && $run['subject'] === $subject ) {
                return $run['id'];
            }
        }
        return 0;
    }

    public function person_keys( int $run_id ): array {
        return $this->runs[ $run_id ]['about'] ?? [];
    }

    public function has_unfinished( int $workflow_id ): bool {
        foreach ( $this->live() as $run ) {
            if ( $run['workflow_id'] === $workflow_id && in_array( $run['status'], [ RunStore::STATUS_QUEUED, RunStore::STATUS_RUNNING, RunStore::STATUS_WAITING ], true ) ) {
                return true;
            }
        }
        return false;
    }

    public function start_step( int $run_id, string $step_id, int $iteration, array $input, string $path = '' ): int {
        $id                 = count( $this->steps ) + 1;
        $this->steps[ $id ] = [
            'id'          => $id,
            'run_id'      => $run_id,
            'step_id'     => $step_id,
            'iteration'   => $iteration,
            'status'      => RunStepStore::STATUS_RUNNING,
            'handle'      => null,
            'path'        => '' === $path ? null : $path,
            'input'       => json_decode( (string) wp_json_encode( $input ), true ),
            'output'      => [],
            'error'       => null,
            'attempt'     => 1,
            'started_at'  => '2026-10-12 10:00:00',
            'finished_at' => null,
        ];
        return $id;
    }

    public function finish_step( int $id, string $status, array $output = [], ?string $error = null, ?string $handle = null ): bool {
        if ( ! isset( $this->steps[ $id ] ) ) {
            return false;
        }
        $this->steps[ $id ]['status'] = $status;
        $this->steps[ $id ]['handle'] = $handle;
        $this->steps[ $id ]['output'] = json_decode( (string) wp_json_encode( $output ), true );
        $this->steps[ $id ]['error']  = $error;
        if ( ! in_array( $status, [ RunStepStore::STATUS_RUNNING, RunStepStore::STATUS_WAITING ], true ) ) {
            $this->steps[ $id ]['finished_at'] = '2026-10-12 10:00:01';
        }
        return true;
    }

    public function wait_step( int $id, string $error ): bool {
        if ( RunStepStore::STATUS_RUNNING !== ( $this->steps[ $id ]['status'] ?? '' ) ) {
            return false;
        }
        $this->steps[ $id ]['status'] = RunStepStore::STATUS_WAITING;
        $this->steps[ $id ]['error']  = $error;
        return true;
    }

    public function reopen_step( int $id, int $attempt ): bool {
        if ( ! isset( $this->steps[ $id ] ) ) {
            return false;
        }
        $this->steps[ $id ]['status']      = RunStepStore::STATUS_RUNNING;
        $this->steps[ $id ]['attempt']     = $attempt;
        $this->steps[ $id ]['error']       = null;
        $this->steps[ $id ]['finished_at'] = null;
        return true;
    }

    public function close_steps( int $run_id, string $status, string $error ): bool {
        foreach ( $this->steps as $id => $row ) {
            if ( $row['run_id'] === $run_id && in_array( $row['status'], RunStepStore::OPEN, true ) ) {
                $this->finish_step( $id, $status, $row['output'], $error );
            }
        }
        return true;
    }

    public function steps( int $run_id ): array {
        return array_values( array_filter( $this->steps, fn( array $row ) => $row['run_id'] === $run_id ) );
    }

    public function step( int $run_id, string $step_id, int $iteration ): ?array {
        $rows = array_filter( $this->steps, fn( array $row ) => $row['run_id'] === $run_id && $row['step_id'] === $step_id && $row['iteration'] === $iteration );
        return $rows ? $rows[ max( array_keys( $rows ) ) ] : null;
    }

    public function failed_step( int $run_id, string $error ): ?array {
        $rows = array_filter( $this->steps, fn( array $row ) => $row['run_id'] === $run_id && 'failed' === $row['status'] && (string) $row['error'] === $error );
        return $rows ? array_diff_key(
            $rows[ max( array_keys( $rows ) ) ],
            [
                'input'  => 1,
                'output' => 1,
            ]
        ) : null;
    }

    public function claim_subject( int $workflow_id, string $subject, int $cooldown = 0, ?string $expires_on = null ): bool {
        $key = "{$workflow_id}|{$subject}";
        if ( null !== $expires_on && ! isset( $this->claims[ $key ] ) ) {
            $this->expires[ $key ] = $expires_on;
        }
        $now = strtotime( $this->now . ' UTC' );
        // Like TriggerClaimStore: a held claim is taken again only past its cooldown.
        if ( isset( $this->claims[ $key ] ) && ( $cooldown <= 0 || strtotime( $this->claimed_at[ $key ] . ' UTC' ) >= $now - $cooldown ) ) {
            return false;
        }
        $this->claims[ $key ]     = true;
        $this->claimed_at[ $key ] = $this->now;
        return true;
    }

    /** Like RunStore: counts and lookups read live runs only. */
    private function live(): array {
        return array_filter( $this->runs, fn( array $run ) => RunStore::MODE_TEST !== $run['mode'] );
    }

    public function claimed_any( int $workflow_id, array $keys ): bool {
        ++$this->alias_lookups;
        foreach ( $keys as $key ) {
            if ( isset( $this->claims[ "{$workflow_id}|{$key}" ] ) ) {
                return true;
            }
        }
        return false;
    }

    public function release_subject( int $workflow_id, string $subject ): void {
        unset( $this->claims[ "{$workflow_id}|{$subject}" ], $this->claimed_at[ "{$workflow_id}|{$subject}" ], $this->expires[ "{$workflow_id}|{$subject}" ] );
    }

    public function link_due( int $run_id, int $workflow_id, string $item_hash, string $due_on ): bool {
        $this->links[ $run_id ] = [ $workflow_id, $item_hash, $due_on ];
        return true;
    }

    public function live_due( array $item_hashes, ?array $workflow_ids ): ?array {
        ++$this->live_lookups;
        if ( $this->live_fails ) {
            return null;
        }
        $rows = [];
        foreach ( $this->links as $run_id => list( $workflow_id, $hash, $due_on ) ) {
            $status = (string) ( $this->runs[ $run_id ]['status'] ?? '' );
            if ( in_array( $hash, $item_hashes, true ) && ( null === $workflow_ids || in_array( $workflow_id, $workflow_ids, true ) )
                && in_array( $status, [ RunStore::STATUS_QUEUED, RunStore::STATUS_RUNNING, RunStore::STATUS_WAITING ], true ) ) {
                $rows[] = [
                    'run_id'      => $run_id,
                    'workflow_id' => $workflow_id,
                    'item_hash'   => $hash,
                    'due_on'      => $due_on,
                    'status'      => $status,
                ];
            }
        }
        return $rows;
    }

    /**
     * Like DueRunStore::move(): decided on the run as it is now; a failed write puts everything back.
     *
     * @param int      $run_id
     * @param string   $expect
     * @param callable $build
     */
    public function move_due( int $run_id, string $expect, callable $build ): array {
        ++$this->moves;
        $kept = [ $this->claims, $this->claimed_at, $this->expires, $this->runs, $this->links, $this->steps ];
        if ( $this->move_fails ) {
            --$this->move_fails;
            return [ 'answer' => DueRunStore::FAILED ];
        }
        $run = $this->runs[ $run_id ] ?? null;
        if ( ! $run || $run['status'] !== $expect ) {
            return [ 'answer' => DueRunStore::LOST ];
        }
        $steps = (bool) $this->steps( $run_id );
        $plan  = $build( $run, $steps );
        $do    = $plan['do'] ?? '';
        if ( 'same' === $do ) {
            return [ 'answer' => DueRunStore::SAME ];
        }
        if ( 'end' === $do ) {
            $this->end_due( $run, $steps, (string) $plan['reason'] );
            return [ 'answer' => DueRunStore::ENDED ];
        }
        if ( 'move' !== $do ) {
            return [ 'answer' => DueRunStore::LEFT ];
        }
        $workflow = (int) $run['workflow_id'];
        $old_key  = (string) ( $run['scope']['trigger']['claim_key'] ?? '' );
        if ( $plan['key'] !== $old_key ) {
            if ( isset( $this->claims[ "{$workflow}|{$plan['key']}" ] ) ) {
                if ( isset( $plan['taken'] ) ) {
                    $this->end_due( $run, $steps, (string) $plan['taken'] );
                }
                return [ 'answer' => DueRunStore::TAKEN ];
            }
            $this->release_subject( $workflow, $old_key );
            $this->claim_subject( $workflow, (string) $plan['key'], 0, (string) $plan['expires'] );
        }
        $base                   = isset( $plan['base'] ) ? (array) $plan['base'] : (array) $run['scope'];
        $base['trigger']        = (array) $plan['trigger'];
        $this->links[ $run_id ] = [ $workflow, (string) $plan['item_hash'], (string) $plan['due_on'] ];
        if ( ! $this->save_run( $run_id, [ 'scope' => $base ] + (array) ( $plan['fields'] ?? [] ) ) ) {
            list( $this->claims, $this->claimed_at, $this->expires, $this->runs, $this->links, $this->steps ) = $kept;
            return [ 'answer' => DueRunStore::FAILED ];
        }
        if ( isset( $plan['row'] ) ) {
            $id = (int) $plan['row']['id'];
            foreach ( [ 'status', 'error', 'output' ] as $key ) {
                if ( array_key_exists( $key, $plan['row'] ) ) {
                    $this->steps[ $id ][ $key ] = $plan['row'][ $key ];
                }
            }
        }
        return [
            'answer' => DueRunStore::MOVED,
            'scope'  => $base['trigger'],
        ];
    }

    /**
     * Like DueRunStore: cancelled with its open rows; the claim goes only when no step ran.
     *
     * @param array  $run
     * @param bool   $steps
     * @param string $reason
     */
    private function end_due( array $run, bool $steps, string $reason ): void {
        $this->save_run(
            (int) $run['id'],
            [
                'status'     => RunStore::STATUS_CANCELLED,
                'error'      => $reason,
                'wait_until' => null,
            ]
        );
        $this->close_steps( (int) $run['id'], RunStepStore::STATUS_CANCELLED, $reason );
        if ( ! $steps ) {
            $this->release_subject( (int) $run['workflow_id'], (string) ( $run['scope']['trigger']['claim_key'] ?? '' ) );
        }
    }
}
