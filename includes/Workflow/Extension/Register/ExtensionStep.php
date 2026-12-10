<?php
namespace YayMatik\Workflow\Extension\Register;

use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Extension\Run\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * What extension triggers and actions share: the declared keys of §5.2.
 *
 * @internal
 */
trait ExtensionStep {

    /** @var string */
    protected $module;

    /** @var string */
    protected $id;

    /** @var array From `Declaration`. */
    protected $args;

    public function id(): string {
        return $this->id;
    }

    public function label(): string {
        return $this->args['label'];
    }

    public function description(): string {
        return $this->args['description'];
    }

    /** '' = the editor draws the kind's icon. */
    public function icon(): string {
        return $this->args['icon'] ?? '';
    }

    public function fields(): array {
        return $this->args['settings'];
    }

    public function summary(): string {
        return $this->args['summary'] ?? '';
    }

    public function category(): string {
        return $this->args['category'] ?? '';
    }

    public function setup_issue(): ?string {
        if ( ! isset( $this->args['setup_issue'] ) ) {
            return null;
        }
        return Guard::call(
            $this->module,
            'setup_issue',
            function () {
                $issue = ( $this->args['setup_issue'] )();
                return is_string( $issue ) && '' !== $issue ? $issue : null;
            },
            fn() => null
        );
    }

    /**
     * The declared `validate( $config, $available, $variables )`: its first `[ field => message ]`.
     *
     * @param array       $config
     * @param array       $available
     * @param FieldSource $fields
     * @param callable    $variables
     */
    public function context_error( array $config, array $available, FieldSource $fields, callable $variables ): ?\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the declared callable gets the public `( $config, $available, $variables )`.
        if ( ! isset( $this->args['validate'] ) ) {
            return null;
        }
        // Core's list, built before the guard: a failure there isn't the plugin's.
        $paths = $variables();
        return Guard::call(
            $this->module,
            'validate',
            function () use ( $config, $available, $paths ) {
                $errors = ( $this->args['validate'] )( $config, $available, $paths );
                if ( ! is_array( $errors ) || ! $errors ) {
                    return null;
                }
                $field = array_key_first( $errors );
                return $this->invalid( (string) $errors[ $field ], is_string( $field ) ? $field : '' );
            },
            fn() => $this->invalid( __( 'This step’s settings couldn’t be checked.', 'yaymatik-automation-for-woocommerce' ) )
        );
    }
}
