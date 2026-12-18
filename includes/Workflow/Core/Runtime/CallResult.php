<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** How a call to another workflow ended: a run started, a refusal (the step is skipped), or a failure. */
final class CallResult {

    /** @var int */
    private $run_id = 0;

    /** @var string */
    private $reason = '';

    /** @var bool */
    private $failed = false;

    public static function started( int $run_id ): self {
        $result         = new self();
        $result->run_id = $run_id;
        return $result;
    }

    public static function skipped( string $reason ): self {
        $result         = new self();
        $result->reason = $reason;
        return $result;
    }

    public static function failed( string $reason ): self {
        $result         = new self();
        $result->reason = $reason;
        $result->failed = true;
        return $result;
    }

    /** The child's run id; 0 unless it started. */
    public function run_id(): int {
        return $this->run_id;
    }

    /** Why the call was refused or failed; '' when it started. */
    public function reason(): string {
        return $this->reason;
    }

    public function is_failed(): bool {
        return $this->failed;
    }
}
