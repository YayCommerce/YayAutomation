<?php
namespace YayMatik\Pro\Workflow\Conditions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/**
 * A/B split: sends each run down one path, by weight.
 */
class AbSplit extends Step {

    public const ID = 'ab_split';

    public const MIN_PATHS = 2;

    public const MAX_PATHS = 5;

    public const LABEL_MAX = 40;

    public function id(): string {
        return self::ID;
    }

    public function kind(): string {
        return self::KIND_CONDITION;
    }

    public function label(): string {
        return __( 'A/B split', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Send each run down one path at random, by weight.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'split';
    }

    public function fields(): array {
        return [
            Field::paths( 'variants', __( 'Paths', 'yaymatik-automation-for-woocommerce' ) )->default( self::defaults() ),
        ];
    }

    public function summary(): string {
        return '{{ config.variants }}';
    }

    /**
     * Each path, in order.
     *
     * @param array $config
     */
    public function handles( array $config ): array {
        $handles = [];
        foreach ( $config['variants'] ?? [] as $index => $variant ) {
            $handles[ (string) $variant['id'] ] = '' !== $variant['label'] ? $variant['label']
                /* translators: %d: path number, starting at 1 */
                : sprintf( __( 'Path %d', 'yaymatik-automation-for-woocommerce' ), $index + 1 );
        }
        return $handles;
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config = is_array( $config ) ? $config : [];
        if ( ! is_array( $config['variants'] ?? null ) ) {
            return [ 'variants' => self::defaults() ];
        }
        $variants = [];
        foreach ( $config['variants'] as $variant ) {
            $variant    = is_array( $variant ) ? $variant : [];
            $weight     = $variant['weight'] ?? 0;
            $variants[] = [
                'id'     => self::scalar( $variant['id'] ?? '' ),
                'label'  => sanitize_text_field( self::scalar( $variant['label'] ?? '' ) ),
                // A non-whole share stays wrong, so the check names it; a whole one (50.0, "50") is an int, as in the editor.
                'weight' => is_numeric( $weight ) ? self::share( $weight + 0 ) : 0,
            ];
        }
        return [ 'variants' => $variants ];
    }

    public function validate( array $config ) {
        $count = count( $config['variants'] );
        if ( $count < self::MIN_PATHS || $count > self::MAX_PATHS ) {
            /* translators: 1: fewest paths, 2: most paths */
            return $this->invalid( sprintf( __( 'Use %1$d to %2$d paths.', 'yaymatik-automation-for-woocommerce' ), self::MIN_PATHS, self::MAX_PATHS ), 'variants' );
        }
        $ids = array_column( $config['variants'], 'id' );
        foreach ( $config['variants'] as $index => $variant ) {
            // The editor makes ids; a broken one means the config didn't come from it.
            if ( ! GraphSchema::is_valid_id( $variant['id'] ) || 1 !== count( array_keys( $ids, $variant['id'], true ) ) ) {
                return $this->invalid( __( 'Each path needs its own id.', 'yaymatik-automation-for-woocommerce' ), 'variants', [ 'path' => $index ] );
            }
            if ( mb_strlen( $variant['label'] ) > self::LABEL_MAX ) {
                /* translators: %d: most characters allowed */
                return $this->invalid( sprintf( __( 'Use at most %d characters for a path name.', 'yaymatik-automation-for-woocommerce' ), self::LABEL_MAX ), 'variants', [ 'path' => $index ] );
            }
            if ( ! is_int( $variant['weight'] ) || $variant['weight'] < 1 || $variant['weight'] > 99 ) {
                return $this->invalid( __( 'Each share is a whole number from 1 to 99.', 'yaymatik-automation-for-woocommerce' ), 'variants', [ 'path' => $index ] );
            }
        }
        if ( 100 !== array_sum( array_column( $config['variants'], 'weight' ) ) ) {
            return $this->invalid( __( 'The shares must add up to 100%.', 'yaymatik-automation-for-woocommerce' ), 'variants' );
        }
        return true;
    }

    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok( [], self::pick( $config['variants'], (string) $scope->get( 'run.id' ), (string) $scope->get( 'run.step' ), (string) $scope->get( 'run.path' ) ) );
    }

    /**
     * The path for this run, step and item position, the same on every replay.
     *
     * @param array[] $variants
     * @param string  $run_id
     * @param string  $step_id
     * @param string  $path
     */
    public static function pick( array $variants, string $run_id, string $step_id, string $path ): string {
        $bucket = hexdec( substr( md5( "{$run_id}:{$step_id}:{$path}" ), 0, 8 ) ) % 100;
        $upto   = 0;
        foreach ( $variants as $variant ) {
            $upto += $variant['weight'];
            if ( $bucket < $upto ) {
                return (string) $variant['id'];
            }
        }
        return (string) end( $variants )['id'];
    }

    /**
     * @param int|float $weight
     * @return int|float
     */
    private static function share( $weight ) {
        return is_float( $weight ) && floor( $weight ) === $weight && abs( $weight ) < PHP_INT_MAX ? (int) $weight : $weight;
    }

    private static function defaults(): array {
        return [
            [
                'id'     => 'a',
                'label'  => 'A',
                'weight' => 50,
            ],
            [
                'id'     => 'b',
                'label'  => 'B',
                'weight' => 50,
            ],
        ];
    }
}
