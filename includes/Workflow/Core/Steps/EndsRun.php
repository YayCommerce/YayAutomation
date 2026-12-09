<?php
namespace YayMatik\Workflow\Core\Steps;

defined( 'ABSPATH' ) || exit;

/** A step with no way out: once it completes, the run ends `completed`, its pending paths and open loops included. */
interface EndsRun {

    /**
     * Why the run ended, kept as the run's note.
     *
     * @param array $config Sanitized.
     */
    public function reason( array $config ): string;
}
