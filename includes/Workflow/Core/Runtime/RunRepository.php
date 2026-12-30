<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** The `runs`, `run_steps` and `trigger_claims` operations of the runtime, over `RunStore`, `RunStepStore` and `TriggerClaimStore`, and the refused-starts counter. */
interface RunRepository {

    /**
     * @param array $run
     * @return int Run id; 0 when it couldn't be saved.
     */
    public function create_run( array $run ): int;

    public function find_run( int $id ): ?array;

    /**
     * @param int      $id
     * @param string[] $from Statuses it may be taken from.
     */
    public function claim_run( int $id, array $from ): bool;

    /**
     * @param int   $id
     * @param array $fields `position`, `scope`, `status`, `wait_until`, `error`.
     */
    public function save_run( int $id, array $fields ): bool;

    /**
     * Saves the fields with the status `failed`, unless the run already is; true when this call failed it.
     *
     * @param int   $id
     * @param array $fields `error`, `position`, `scope`, `wait_until`.
     */
    public function fail_run( int $id, array $fields ): bool;

    /**
     * Failed → queued once: false when the run isn't failed (any more).
     *
     * @param int        $id
     * @param array|null $position
     */
    public function requeue_run( int $id, ?array $position ): bool;

    /**
     * Live runs only, as `started_since()`, `run_by_subject()` and `has_unfinished()`: a test run never counts. `tree_size()` counts every run.
     *
     * @param int $workflow_id
     * @param int $seconds
     * @return array `direct` (depth 0), `chained` (depth > 0), `subjects` (subject => its chained runs).
     */
    public function recent_counts( int $workflow_id, int $seconds ): array;

    /**
     * Runs the workflow started in the last `$seconds`, counted up to `$cap`; skipped rows are no starts.
     *
     * @param int $workflow_id
     * @param int $seconds
     * @param int $cap
     * @throws \RuntimeException When the query fails.
     */
    public function started_since( int $workflow_id, int $seconds, int $cap ): int;

    /**
     * Adds starts refused over the workflow's run limit to its counter.
     *
     * @param int $workflow_id
     * @param int $since       Unix time the workflow was turned on.
     * @param int $count
     * @param int $last        Unix time of the latest refusal.
     */
    public function note_refused_starts( int $workflow_id, int $since, int $count, int $last ): void;

    /**
     * Runs in a root run's tree, the root included.
     *
     * @param int $root_run_id
     */
    public function tree_size( int $root_run_id ): int;

    /**
     * The workflow's live run on this subject, 0 when it has none.
     *
     * @param int    $workflow_id
     * @param string $subject
     */
    public function run_by_subject( int $workflow_id, string $subject ): int;

    /**
     * Whether the workflow has a live run queued, running or waiting.
     *
     * @param int $workflow_id
     */
    public function has_unfinished( int $workflow_id ): bool;

    /**
     * The index keys of the people a run is about (`order:12`, `user:7`), for the runs it calls.
     *
     * @param int $run_id
     * @return string[]
     */
    public function person_keys( int $run_id ): array;

    /**
     * @param int    $run_id
     * @param string $step_id
     * @param int    $iteration
     * @param array  $input
     * @param string $path
     * @return int Row id; 0 when it couldn't be saved.
     */
    public function start_step( int $run_id, string $step_id, int $iteration, array $input, string $path = '' ): int;

    public function finish_step( int $id, string $status, array $output = [], ?string $error = null, ?string $handle = null ): bool;

    /**
     * Puts a still running row to wait for its next try; false when it was closed meanwhile.
     *
     * @param int    $id
     * @param string $error
     */
    public function wait_step( int $id, string $error ): bool;

    /**
     * Runs a row again: its next try.
     *
     * @param int $id
     * @param int $attempt
     */
    public function reopen_step( int $id, int $attempt ): bool;

    /**
     * The step a run failed at (its last failed row with the run's error), or null.
     *
     * @param int    $run_id
     * @param string $error
     */
    public function failed_step( int $run_id, string $error ): ?array;

    /**
     * The latest row of a step in one iteration, or null.
     *
     * @param int    $run_id
     * @param string $step_id
     * @param int    $iteration
     */
    public function step( int $run_id, string $step_id, int $iteration ): ?array;

    /**
     * @param int    $run_id
     * @param string $status The run's end status.
     * @param string $error
     */
    public function close_steps( int $run_id, string $status, string $error ): bool;

    /**
     * @param int $run_id
     * @return array[] In the order they ran.
     */
    public function steps( int $run_id ): array;

    /**
     * @param int         $workflow_id
     * @param string      $subject
     * @param int         $cooldown   Seconds after which the subject may be claimed again; 0 = never.
     * @param string|null $expires_on Store date after which the claim is deleted; null = never.
     * @return bool True for the first claim, or one past its cooldown.
     */
    public function claim_subject( int $workflow_id, string $subject, int $cooldown = 0, ?string $expires_on = null ): bool;

    /**
     * `DueRunStore::move()`: a due run moved to its item's new date, or ended, decided on its locked row.
     *
     * @param int      $run_id
     * @param string   $expect
     * @param callable $build
     * @return array `[ 'answer', 'scope'? ]`.
     */
    public function move_due( int $run_id, string $expect, callable $build ): array;

    /**
     * @param int    $workflow_id
     * @param string $subject
     */
    public function release_subject( int $workflow_id, string $subject ): void;

    /**
     * Whether the workflow holds a claim under any of these keys.
     *
     * @param int      $workflow_id
     * @param string[] $keys
     * @throws \RuntimeException When the read fails.
     */
    public function claimed_any( int $workflow_id, array $keys ): bool;

    /**
     * Links a due run to its item and due day; false when the write failed.
     *
     * @param int    $run_id
     * @param int    $workflow_id
     * @param string $item_hash
     * @param string $due_on
     */
    public function link_due( int $run_id, int $workflow_id, string $item_hash, string $due_on ): bool;

    /**
     * The queued, running and waiting due runs of these items, of these workflows (null: any); null when it couldn't be read.
     *
     * @param string[]   $item_hashes
     * @param int[]|null $workflow_ids
     * @return array[]|null `[ run_id, workflow_id, item_hash, due_on, status ]` rows.
     */
    public function live_due( array $item_hashes, ?array $workflow_ids ): ?array;
}
