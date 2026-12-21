<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\StepResult;

/** A container over the refs of its config (`type`, `ids`), one per pass, with handles `body` and `done`. */
final class FakeListContainer extends Action implements Container {

    public function id(): string {
        return 'list_of';
    }

    public function label(): string {
        return 'List of';
    }

    public function description(): string {
        return '';
    }

    public function icon(): string {
        return 'split';
    }

    public function fields(): array {
        return [];
    }

    public function summary(): string {
        return '';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function handles( array $config ): array {
        return [
            Container::BODY => 'Each item',
            'done'          => 'Done',
        ];
    }

    /** @param mixed $config */
    public function sanitize( $config ): array {
        return is_array( $config ) ? $config : [];
    }

    public function next( Scope $scope, array $config, ?array $state ): ?array {
        $at = null === $state ? 0 : $state['at'] + 1;
        return $at < count( $config['ids'] ) ? [
            'at'   => $at,
            'type' => $config['type'],
            'id'   => $config['ids'][ $at ],
        ] : null;
    }

    public function item_type( array $config ): ?string {
        return $config['type'];
    }

    public function item( array $state ): ?Ref {
        return new Ref( $state['type'], $state['id'] );
    }

    public function batch_read( array $state ): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok( [ 'count' => 0 ], 'done' );
    }
}
