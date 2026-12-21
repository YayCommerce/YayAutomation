<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\StepResult;

/** An action whose run() a test supplies. */
final class FakeStep extends Action {

    /** @var string */
    private $id;

    /** @var callable|null fn( Scope, array $config ): StepResult; null = ok( [ 'to' => 'a@x.com' ] ). */
    private $runner;

    /** @var string */
    private $on_error;

    /** @var int */
    public $runs = 0;

    /** @var bool */
    public $retryable = false;

    /** @var bool False: a read step, which a test run runs for real. */
    public $effects = true;

    public function __construct( string $id, ?callable $runner = null, string $on_error = self::ON_ERROR_STOP ) {
        $this->id       = $id;
        $this->runner   = $runner;
        $this->on_error = $on_error;
    }

    public function id(): string {
        return $this->id;
    }

    public function label(): string {
        return 'Fake';
    }

    public function description(): string {
        return '';
    }

    public function icon(): string {
        return 'mail';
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

    public function outputs( array $config ): array {
        return [
            'to' => [
                'label' => 'To',
                'type'  => Type::string(),
            ],
        ];
    }

    public function has_effects(): bool {
        return $this->effects;
    }

    public function retryable(): bool {
        return $this->retryable;
    }

    public function on_error(): string {
        return $this->on_error;
    }

    /** @param mixed $config */
    public function sanitize( $config ): array {
        if ( ! empty( $config['sanitize_throws'] ) ) {
            throw new \RuntimeException( 'Bad stored config.' );
        }
        return is_array( $config ) ? $config : [];
    }

    public function validate( array $config ) {
        return empty( $config['invalid'] ) ? true : new \WP_Error( 'invalid', 'Fake needs a recipient.' );
    }

    public function run( Scope $scope, array $config ): StepResult {
        ++$this->runs;
        return $this->runner ? ( $this->runner )( $scope, $config ) : StepResult::ok( [ 'to' => 'a@x.com' ] );
    }
}
