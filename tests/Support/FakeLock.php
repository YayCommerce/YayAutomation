<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Runtime\Lock;

/** Locks a test holds: a name in `$held` can't be taken. */
final class FakeLock implements Lock {

    /** @var true[] Name => held. */
    public $held = [];

    /** @var string[] Names taken, in order. */
    public $taken = [];

    public function take( string $name ): bool {
        if ( isset( $this->held[ $name ] ) ) {
            return false;
        }
        $this->held[ $name ] = true;
        $this->taken[]       = $name;
        return true;
    }

    public function release( string $name ): void {
        unset( $this->held[ $name ] );
    }
}
