<?php
namespace YayMatik\Workflow\Core\Steps;

use YayMatik\Workflow\Core\Data\Ref;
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

    /**
     * The entity type of its items (`order_item`), whose fields `loop.item.*` reads; null when unknown.
     *
     * @param array $config
     */
    public function item_type( array $config ): ?string;

    /**
     * The item a state stands for, read as `loop.item`; null when it has none.
     *
     * @param array $state
     */
    public function item( array $state ): ?Ref;

    /**
     * Whether `next()` read a new batch of items to reach this state, so the slice ends before its pass.
     *
     * @param array $state
     */
    public function batch_read( array $state ): bool;
}
