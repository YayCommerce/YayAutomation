<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** A named lock that doesn't wait: taken or not. */
interface Lock {

    /**
     * @param string $name
     */
    public function take( string $name ): bool;

    /**
     * @param string $name
     */
    public function release( string $name ): void;
}
