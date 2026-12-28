<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Runtime\Queue;

/** Records queued jobs instead of scheduling them. */
final class FakeQueue implements Queue {

    /** @var array[] [ run_id, at ]. */
    public $jobs = [];

    /** @var int[] Run ids of recovery jobs. */
    public $recoveries = [];

    /** @var bool False acts as if no queue is available. */
    public $available = true;

    /** @var bool False makes enqueue() fail while available. */
    public $succeeds = true;

    /** @var bool Like Action Scheduler: enqueue() keeps a run's pending job, whatever its time. */
    public $dedupe = false;

    /** @var array[] [ run_id, at ] per reschedule(). */
    public $reschedules = [];

    public function available(): bool {
        return $this->available;
    }

    public function enqueue( int $run_id, ?int $at = null ): bool {
        if ( ! $this->available || ! $this->succeeds ) {
            return false;
        }
        if ( $this->dedupe && in_array( $run_id, array_column( $this->jobs, 0 ), true ) ) {
            return true;
        }
        $this->jobs[] = [ $run_id, $at ];
        return true;
    }

    public function reschedule( int $run_id, int $at ): bool {
        if ( ! $this->available || ! $this->succeeds ) {
            return false;
        }
        $this->jobs          = array_values( array_filter( $this->jobs, fn( array $job ) => $job[0] !== $run_id ) );
        $this->jobs[]        = [ $run_id, $at ];
        $this->reschedules[] = [ $run_id, $at ];
        return true;
    }

    public function recover( int $run_id ): bool {
        $this->recoveries[] = $run_id;
        return $this->available;
    }
}
