<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\EndsRun;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/** Ends the run as completed, with its reason as the run's note. */
class Stop extends Action implements EndsRun {

    public const ID = 'stop';

    public const REASON_MAX = 200;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Stop', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'End the run here as completed.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'circle-check';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            // Plain text: the reason is stored on the run, where the privacy tools read it.
            Field::text( 'reason', __( 'Reason', 'yaymatik-automation-for-woocommerce' ) )
                ->placeholder( self::default_reason() )
                ->help( __( 'Shown in the run’s history.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        return '{{ config.reason }}';
    }

    public function validate( array $config ) {
        if ( mb_strlen( $config['reason'] ) > self::REASON_MAX ) {
            /* translators: %d: most characters allowed */
            return $this->invalid( sprintf( __( 'Use at most %d characters for the reason.', 'yaymatik-automation-for-woocommerce' ), self::REASON_MAX ), 'reason' );
        }
        return parent::validate( $config );
    }

    public function has_effects(): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok();
    }

    /**
     * @param array $config
     */
    public function reason( array $config ): string {
        $reason = trim( (string) ( $config['reason'] ?? '' ) );
        return '' === $reason ? self::default_reason() : $reason;
    }

    private static function default_reason(): string {
        return __( 'The workflow stopped the run.', 'yaymatik-automation-for-woocommerce' );
    }
}
