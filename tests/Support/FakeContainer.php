<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\StepResult;

/** A container with `items` items (config) and handles `body` and `done`; `invalid` fails it, `fail` fails it after its first item, `fail_entry` at once, while `failing`; the run goes on. */
final class FakeContainer extends Action implements Container {

    /** @var array[]|null[] The state each next() call got. */
    public $calls = [];

    /** @var bool False lets the `fail` and `fail_entry` configs pass. */
    public $failing = true;

    /** @var string */
    public $on_error = self::ON_ERROR_CONTINUE;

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
        return $this->on_error;
    }

    /**
     * The body, then `done`, or the exits `$config['exits']` names.
     *
     * @param array $config
     */
    public function handles( array $config ): array {
        $exits = (array) ( $config['exits'] ?? [ 'done' ] );
        return [ Container::BODY => 'Each item' ] + array_combine( $exits, $exits );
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
        if ( null !== $state && ! empty( $config['fail'] ) && $this->failing ) {
            throw new \RuntimeException( 'Page 2 failed.' );
        }
        if ( null === $state && ! empty( $config['fail_entry'] ) && $this->failing ) {
            throw new \RuntimeException( 'Entry failed.' );
        }
        $index = null === $state ? 0 : $state['index'] + 1;
        return $index < (int) ( $config['items'] ?? 0 ) ? [ 'index' => $index ] : null;
    }

    public function item_type( array $config ): ?string {
        return null;
    }

    public function item( array $state ): ?Ref {
        return null;
    }

    public function batch_read( array $state ): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok( [], 'done' );
    }
}
