<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\StepResult;

/** A container with `items` items (config) and handles `body` and `done`; config `invalid` fails it, and the run goes on. */
final class FakeContainer extends Action implements Container {

    /** @var array[]|null[] The state each next() call got. */
    public $calls = [];

    public function id(): string {
        return 'fake_container';
    }

    public function label(): string {
        return 'Fake container';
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
        return self::CATEGORY_ORDER;
    }

    public function requires(): array {
        return [];
    }

    public function on_error(): string {
        return self::ON_ERROR_CONTINUE;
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

    public function validate( array $config ) {
        return empty( $config['invalid'] ) ? true : new \WP_Error( 'invalid', 'Fake container is broken.' );
    }

    public function next( Scope $scope, array $config, ?array $state ): ?array {
        $this->calls[] = $state;
        $index         = null === $state ? 0 : $state['index'] + 1;
        return $index < (int) ( $config['items'] ?? 0 ) ? [ 'index' => $index ] : null;
    }

    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok( [], 'done' );
    }
}
