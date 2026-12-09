<?php
namespace YayMatik\Workflow\Conditions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/**
 * Switch: the path of the first case whose rules match, else `default`. Named SwitchCases as `switch` is reserved in PHP.
 */
class SwitchCases extends Step {

    public const ID = 'switch';

    public const DEFAULT = 'default';

    public const MAX_CASES = 10;

    public const LABEL_MAX = 40;

    public function id(): string {
        return self::ID;
    }

    public function kind(): string {
        return self::KIND_CONDITION;
    }

    public function label(): string {
        return __( 'Switch', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Take the path of the first case whose rules match, otherwise the Otherwise path.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'list-checks';
    }

    public function fields(): array {
        $rules = self::rules_step();
        return [
            Field::paths(
                'cases',
                __( 'Cases', 'yaymatik-automation-for-woocommerce' ),
                array_merge( [ Field::text( 'label', __( 'Name', 'yaymatik-automation-for-woocommerce' ) ) ], $rules->fields() )
            ),
        ];
    }

    public function summary(): string {
        return '{{ config.cases }}';
    }

    /**
     * Each case in order, then Otherwise.
     *
     * @param array $config
     */
    public function handles( array $config ): array {
        $handles = [];
        foreach ( $config['cases'] ?? [] as $index => $case ) {
            $handles[ (string) $case['id'] ] = '' !== $case['label'] ? $case['label']
                /* translators: %d: case number, starting at 1 */
                : sprintf( __( 'Case %d', 'yaymatik-automation-for-woocommerce' ), $index + 1 );
        }
        $handles[ self::DEFAULT ] = __( 'Otherwise', 'yaymatik-automation-for-woocommerce' );
        return $handles;
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config = is_array( $config ) ? $config : [];
        $rules  = self::rules_step();
        $cases  = [];
        foreach ( is_array( $config['cases'] ?? null ) ? $config['cases'] : [] as $case ) {
            $case    = is_array( $case ) ? $case : [];
            $cases[] = [
                'id'    => self::scalar( $case['id'] ?? '' ),
                'label' => sanitize_text_field( self::scalar( $case['label'] ?? '' ) ),
            ] + $rules->sanitize( $case );
        }
        return [ 'cases' => $cases ];
    }

    public function validate( array $config ) {
        $count = count( $config['cases'] );
        if ( ! $count ) {
            return $this->invalid( __( 'Add a case.', 'yaymatik-automation-for-woocommerce' ), 'cases' );
        }
        if ( $count > self::MAX_CASES ) {
            /* translators: %d: most cases allowed */
            return $this->invalid( sprintf( __( 'Use at most %d cases.', 'yaymatik-automation-for-woocommerce' ), self::MAX_CASES ), 'cases' );
        }
        $ids = array_column( $config['cases'], 'id' );
        foreach ( $config['cases'] as $index => $case ) {
            // The editor makes ids; a broken one means the config didn't come from it.
            if ( ! GraphSchema::is_valid_id( $case['id'] ) || self::DEFAULT === $case['id'] || 1 !== count( array_keys( $ids, $case['id'], true ) ) ) {
                return $this->invalid( __( 'Each case needs its own id.', 'yaymatik-automation-for-woocommerce' ), 'cases', [ 'case' => $index ] );
            }
            if ( mb_strlen( $case['label'] ) > self::LABEL_MAX ) {
                /* translators: %d: most characters allowed */
                return $this->invalid( sprintf( __( 'Use at most %d characters for a case name.', 'yaymatik-automation-for-woocommerce' ), self::LABEL_MAX ), 'cases', [ 'case' => $index ] );
            }
            $error = self::rules_step()->validate( self::rules_of( $case ) );
            if ( is_wp_error( $error ) ) {
                return self::in_case( $error, $index );
            }
        }
        return true;
    }

    /**
     * @param array        $config
     * @param array        $available
     * @param Trigger|null $trigger
     * @param callable     $variables
     */
    public function context_error( array $config, array $available, ?Trigger $trigger, callable $variables ): ?\WP_Error {
        foreach ( $config['cases'] as $index => $case ) {
            $error = self::rules_step()->context_error( self::rules_of( $case ), $available, $trigger, $variables );
            if ( $error ) {
                return self::in_case( $error, $index );
            }
        }
        return null;
    }

    /**
     * @param array $config
     */
    public function uses( array $config ): array {
        $items = [];
        foreach ( $config['cases'] as $case ) {
            $items = array_merge( $items, self::rules_step()->uses( self::rules_of( $case ) ) );
        }
        return array_values( array_unique( $items ) );
    }

    /**
     * @param array $config
     */
    public function inactive_plugin( array $config ): ?string {
        foreach ( $config['cases'] as $case ) {
            $plugin = self::rules_step()->inactive_plugin( self::rules_of( $case ) );
            if ( $plugin ) {
                return $plugin;
            }
        }
        return null;
    }

    public function run( Scope $scope, array $config ): StepResult {
        foreach ( $config['cases'] as $case ) {
            $result = self::rules_step()->run( $scope, self::rules_of( $case ) );
            if ( ! $result->is_ok() ) {
                return $result;
            }
            if ( Criteria::THEN === $result->handle() ) {
                return StepResult::ok( [], $case['id'] );
            }
        }
        return StepResult::ok( [], self::DEFAULT );
    }

    /** The condition step whose rules the cases use: Criteria, or YayMatik Pro's. */
    private static function rules_step(): Criteria {
        $step = StepRegistry::get( Criteria::ID );
        return $step instanceof Criteria ? $step : new Criteria();
    }

    /**
     * A case as the condition step's config.
     *
     * @param array $item
     */
    private static function rules_of( array $item ): array {
        return array_diff_key(
            $item,
            [
                'id'    => true,
                'label' => true,
            ]
        );
    }

    /**
     * A rules error placed in its case, where the form draws it.
     *
     * @param \WP_Error $error
     * @param int       $index
     */
    private static function in_case( \WP_Error $error, int $index ): \WP_Error {
        $data = (array) $error->get_error_data();
        return new \WP_Error(
            $error->get_error_code(),
            $error->get_error_message(),
            [
                'field' => 'cases',
                'case'  => $index,
            ] + array_diff_key( $data, [ 'field' => true ] )
        );
    }
}
