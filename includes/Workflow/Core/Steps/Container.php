<?php
namespace YayMatik\Workflow\Core\Steps;

use YayMatik\Workflow\Core\Data\Scope;

defined( 'ABSPATH' ) || exit;

/** A step whose `body` handle leads to steps it runs once per item; its other handles go on after the last item. */
interface Container {

    public const BODY = 'body';

    /**
     * The next item's state, saved in the run's position, from the previous item's (null before the first); null at the end.
     *
     * @param Scope      $scope
     * @param array      $config
     * @param array|null $state
     */
    public function next( Scope $scope, array $config, ?array $state ): ?array;
}
