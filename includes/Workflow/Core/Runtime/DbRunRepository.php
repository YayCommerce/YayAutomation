<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

defined( 'ABSPATH' ) || exit;

/** `RunRepository` over the plugin's tables. */
final class DbRunRepository implements RunRepository {

    public function create_run( array $run ): int {
        return RunStore::create( $run );
    }

    public function find_run( int $id ): ?array {
        return RunStore::find( $id );
    }

    public function claim_run( int $id, array $from ): bool {
        return RunStore::claim( $id, $from );
    }

    public function save_run( int $id, array $fields ): bool {
        return RunStore::save( $id, $fields );
    }

    public function recent_counts( int $workflow_id, int $seconds ): array {
        return RunStore::recent_counts( $workflow_id, $seconds );
    }

    public function fail_run( int $id, array $fields ): bool {
        return RunStore::fail( $id, $fields );
    }

    public function requeue_run( int $id, ?array $position ): bool {
        return RunStore::requeue( $id, $position );
    }

    public function started_since( int $workflow_id, int $seconds, int $cap ): int {
        return RunStore::started_since( $workflow_id, $seconds, $cap );
    }

    public function note_refused_starts( int $workflow_id, int $since, int $count, int $last ): void {
        RefusedStarts::add( new MysqlLock(), $workflow_id, $since, $count, $last );
    }

    public function tree_size( int $root_run_id ): int {
        return RunStore::tree_size( $root_run_id );
    }

    public function run_by_subject( int $workflow_id, string $subject ): int {
        return RunStore::run_by_subject( $workflow_id, $subject );
    }

    public function has_unfinished( int $workflow_id ): bool {
        return RunStore::has_unfinished( $workflow_id );
    }

    public function person_keys( int $run_id ): array {
        return RunStore::person_keys( $run_id );
    }

    public function start_step( int $run_id, string $step_id, int $iteration, array $input, string $path = '' ): int {
        return RunStepStore::start( $run_id, $step_id, $iteration, $input, $path );
    }

    public function finish_step( int $id, string $status, array $output = [], ?string $error = null, ?string $handle = null ): bool {
        return RunStepStore::finish( $id, $status, $output, $error, $handle );
    }

    public function wait_step( int $id, string $error ): bool {
        return RunStepStore::wait_retry( $id, $error );
    }

    public function reopen_step( int $id, int $attempt ): bool {
        return RunStepStore::reopen( $id, $attempt );
    }

    public function step( int $run_id, string $step_id, int $iteration ): ?array {
        return RunStepStore::find( $run_id, $step_id, $iteration );
    }

    public function failed_step( int $run_id, string $error ): ?array {
        return RunStepStore::failed_at( $run_id, $error );
    }

    public function close_steps( int $run_id, string $status, string $error ): bool {
        return RunStepStore::close_open( $run_id, $status, $error );
    }

    public function steps( int $run_id ): array {
        return RunStepStore::for_run( $run_id );
    }

    public function claim_subject( int $workflow_id, string $subject, int $cooldown = 0, ?string $expires_on = null ): bool {
        return TriggerClaimStore::claim( $workflow_id, $subject, $cooldown, $expires_on );
    }

    public function move_due( int $run_id, string $expect, callable $build ): array {
        return DueRunStore::move( $run_id, $expect, $build );
    }

    public function release_subject( int $workflow_id, string $subject ): void {
        TriggerClaimStore::release( $workflow_id, $subject );
    }

    public function claimed_any( int $workflow_id, array $keys ): bool {
        return TriggerClaimStore::any( $workflow_id, $keys );
    }

    public function link_due( int $run_id, int $workflow_id, string $item_hash, string $due_on ): bool {
        return DueRunStore::link( $run_id, $workflow_id, $item_hash, $due_on );
    }

    public function live_due( array $item_hashes, ?array $workflow_ids ): ?array {
        return DueRunStore::live_for_items( $item_hashes, $workflow_ids );
    }
}
