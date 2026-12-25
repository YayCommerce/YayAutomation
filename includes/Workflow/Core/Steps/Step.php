<?php
namespace YayMatik\Workflow\Core\Steps;

use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Data\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * One workflow step type; PHP `fields()` is the one source of its settings.
 *
 * @internal Experimental: may change before Extension API v1.
 */
abstract class Step {

    public const KIND_TRIGGER   = 'trigger';
    public const KIND_CONDITION = 'condition';
    public const KIND_ACTION    = 'action';

    /** A failed step ends the run. */
    public const ON_ERROR_STOP = 'stop';

    /** A failed step is recorded and the run goes on with the next step. */
    public const ON_ERROR_CONTINUE = 'continue';

    abstract public function id(): string;

    abstract public function kind(): string;

    /** Name in the editor, e.g. "Add order note". */
    abstract public function label(): string;

    /** One sentence on what the step does, for the picker. */
    abstract public function description(): string;

    /** A name from `StepIcons::NAMES`. */
    abstract public function icon(): string;

    /** @return Field[] In form order. */
    abstract public function fields(): array;

    /** Card text with `{{ config.<field key> }}` placeholders, e.g. "Set to {{ config.status }}". */
    abstract public function summary(): string;

    /**
     * What later steps can read at `steps.<id>.<key>`.
     *
     * @param array $config Sanitized.
     * @return array Key => [ 'label' => string, 'type' => Data\Type, 'options'? => value => label ].
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- for steps whose outputs depend on their settings.
        return [];
    }

    /**
     * Where a wait this step started goes when its due date moved: core shifted it to `$shifted`; never before `$now`.
     *
     * @param array $config Sanitized.
     * @param int   $shifted
     * @param int   $now
     * @param array $output The waiting row's output.
     * @return array `[ 'until' => int, 'output' => array ]`.
     */
    public function moved_wait( array $config, int $shifted, int $now, array $output ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- for steps whose wait depends on their settings.
        return [
            'until'  => max( $shifted, $now ),
            'output' => $output,
        ];
    }

    /**
     * Does the step's work and says how it went.
     *
     * @param Scope $scope
     * @param array $config Sanitized, valid config.
     */
    abstract public function run( Scope $scope, array $config ): StepResult;

    /**
     * The paths that leave this step, handle id => label; none = one unnamed path.
     *
     * @param array $config
     */
    public function handles( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- for steps whose paths depend on their settings.
        return [];
    }

    /**
     * The plugin, off now, whose data the step's settings read; null when none. The step is skipped then, and the workflow can't be turned on.
     *
     * @param array $config Sanitized.
     */
    public function inactive_plugin( array $config ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- for steps whose settings read other plugins' data.
        return null;
    }

    /** What happens to the run when this step fails: ON_ERROR_STOP or ON_ERROR_CONTINUE. */
    public function on_error(): string {
        return self::ON_ERROR_STOP;
    }

    /** Whether a failure of this step may pass, so the editor offers Retries. */
    public function retryable(): bool {
        return false;
    }

    /** What a retry of this step may do that the owner should know, shown under Retries; '' for nothing. */
    public function retry_note(): string {
        return '';
    }

    /**
     * Raw input as the stored config shape. Never fails; `validate()` decides if it's usable.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        return Field::sanitize_all( $this->fields(), $config );
    }

    /**
     * Whether a sanitized config can run; a step adds the checks fields can't express.
     *
     * @param array $config
     * @return true|\WP_Error Error data holds the `field` it is about, when there is one.
     */
    public function validate( array $config ) {
        return $this->field_error( $config ) ?? true;
    }

    /**
     * Checks that need the data and variables (fn(): string[]) the step can read there; null when fine. Called after `validate()`.
     *
     * @param array       $config
     * @param array       $available Data item ids from the trigger, plus the ones always there.
     * @param FieldSource $fields
     * @param callable    $variables
     */
    public function context_error( array $config, array $available, FieldSource $fields, callable $variables ): ?\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- for steps whose settings depend on where they are.
        return null;
    }

    /** Why this step can't run on this site, shown when activating; null when it can. */
    public function setup_issue(): ?string {
        return null;
    }

    /** The issue code of `setup_issue()`; the editor may link it to a fix. */
    public function setup_issue_code(): string {
        return 'setup_issue';
    }

    /**
     * Data items this step reads with the config; the trigger must supply them.
     *
     * @param array $config
     */
    public function uses( array $config ): array {
        return [];
    }

    /**
     * Made-up outputs for previews of later steps; empty = they read empty.
     *
     * @param array $config
     */
    public function sample_outputs( array $config ): array {
        return [];
    }

    /** Extra facts merged into this step's catalog entry. */
    public function client_meta(): array {
        return [];
    }

    /**
     * The fields' first broken rule as an error, or null.
     *
     * @param array $config
     */
    protected function field_error( array $config ): ?\WP_Error {
        $error = Field::first_error( $this->fields(), $config, $this->label() );
        return $error ? $this->invalid( $error['message'], $error['field'] ) : null;
    }

    /**
     * @param string $message
     * @param string $field
     * @param array  $data More about where, e.g. `rule` => a rule's path in a condition.
     */
    protected function invalid( string $message, string $field = '', array $data = [] ): \WP_Error {
        return new \WP_Error( 'yaymatik_invalid_config', $message, '' === $field ? '' : [ 'field' => $field ] + $data );
    }

    /**
     * Raw input as trimmed text; '' for arrays and objects.
     *
     * @param mixed $value
     */
    protected static function scalar( $value ): string {
        return is_scalar( $value ) ? trim( (string) $value ) : '';
    }
}
