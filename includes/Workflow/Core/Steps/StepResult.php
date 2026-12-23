<?php
namespace YayMatik\Workflow\Core\Steps;

defined( 'ABSPATH' ) || exit;

/**
 * What a step's `run()` returns: ok, skipped (not an error), failed or wait.
 */
final class StepResult {

    public const OK      = 'ok';
    public const SKIPPED = 'skipped';
    public const FAILED  = 'failed';
    public const WAIT    = 'wait';

    /** @var string */
    private $status;

    /** @var array Output key => value. */
    private $outputs = [];

    /** @var string Why it was skipped or failed. */
    private $message = '';

    /** @var string|null The handle whose path goes on; null for a step without handles. */
    private $handle;

    /** @var int Unix time to resume at, when waiting. */
    private $until = 0;

    /** @var bool A failure that may pass: the step may be tried again. */
    private $retry = false;

    /** @var array What run history shows of the step's work, ok or failed; later steps can't read it. */
    private $detail = [];

    /** @var bool A failure to read email consent: tried again on its own delays, whatever the step's Retries. */
    private $unavailable = false;

    private function __construct( string $status ) {
        $this->status = $status;
    }

    /**
     * @param array       $outputs As the step's `outputs()` declares them.
     * @param string|null $handle
     */
    public static function ok( array $outputs = [], ?string $handle = null ): self {
        $result          = new self( self::OK );
        $result->outputs = $outputs;
        $result->handle  = $handle;
        return $result;
    }

    public static function skipped( string $reason ): self {
        $result          = new self( self::SKIPPED );
        $result->message = $reason;
        return $result;
    }

    /**
     * @param string $message
     * @param bool   $retry
     */
    public static function failed( string $message, bool $retry = false ): self {
        $result          = new self( self::FAILED );
        $result->message = $message;
        $result->retry   = $retry;
        return $result;
    }

    /**
     * A failed consent read: never read as "no record", so the step fails and the Executor tries it again.
     *
     * @param string $message
     */
    public static function unavailable( string $message ): self {
        $result              = new self( self::FAILED );
        $result->message     = $message;
        $result->unavailable = true;
        return $result;
    }

    /**
     * @param int   $until   Unix time to resume at.
     * @param array $outputs As the step's `outputs()` declares them.
     */
    public static function wait( int $until, array $outputs = [] ): self {
        $result          = new self( self::WAIT );
        $result->until   = $until;
        $result->outputs = $outputs;
        return $result;
    }

    /**
     * The same result with run history's detail.
     *
     * @param array $detail
     */
    public function with_detail( array $detail ): self {
        $this->detail = $detail;
        return $this;
    }

    public function status(): string {
        return $this->status;
    }

    public function is_ok(): bool {
        return self::OK === $this->status;
    }

    public function is_skipped(): bool {
        return self::SKIPPED === $this->status;
    }

    public function is_failed(): bool {
        return self::FAILED === $this->status;
    }

    public function is_wait(): bool {
        return self::WAIT === $this->status;
    }

    public function outputs(): array {
        return $this->outputs;
    }

    /** Why the step was skipped or failed; '' otherwise. */
    public function message(): string {
        return $this->message;
    }

    /** Whether a failure may pass. */
    public function retry(): bool {
        return $this->retry;
    }

    /** Whether the failure is a consent read that failed. */
    public function is_unavailable(): bool {
        return $this->unavailable;
    }

    /** The chosen handle; null unless ok on a step with handles. */
    public function handle(): ?string {
        return $this->handle;
    }

    /** What run history shows of the step's work; empty for most steps. */
    public function detail(): array {
        return $this->detail;
    }

    /** Unix time to resume at; 0 unless waiting. */
    public function until(): int {
        return $this->until;
    }
}
