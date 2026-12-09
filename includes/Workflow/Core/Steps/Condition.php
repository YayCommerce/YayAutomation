<?php
namespace YayMatik\Workflow\Core\Steps;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;

defined( 'ABSPATH' ) || exit;

/** Output `result` `yes` takes the `then` handle, `no` takes `otherwise`. */
abstract class Condition extends Step {

    public function kind(): string {
        return self::KIND_CONDITION;
    }

    /**
     * Declared here so the result survives the Executor, which keeps declared outputs only.
     *
     * @param array $config
     */
    public function outputs( array $config ): array {
        return [
            'result' => [
                'label'   => __( 'Result', 'yaymatik-automation-for-woocommerce' ),
                'type'    => Type::enum(),
                'options' => [
                    'yes' => __( 'Yes', 'yaymatik-automation-for-woocommerce' ),
                    'no'  => __( 'No', 'yaymatik-automation-for-woocommerce' ),
                ],
            ],
        ];
    }

    public const THEN      = 'then';
    public const OTHERWISE = 'otherwise';

    /**
     * Yes and No.
     *
     * @param array $config
     */
    public function handles( array $config ): array {
        return [
            self::THEN      => __( 'Yes', 'yaymatik-automation-for-woocommerce' ),
            self::OTHERWISE => __( 'No', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    /**
     * Whether the config's rules match.
     *
     * @param Scope $scope
     * @param array $config
     */
    abstract public function evaluate( Scope $scope, array $config ): bool;

    public function run( Scope $scope, array $config ): StepResult {
        $yes = $this->evaluate( $scope, $config );
        return StepResult::ok( [ 'result' => $yes ? 'yes' : 'no' ], $yes ? self::THEN : self::OTHERWISE );
    }
}
