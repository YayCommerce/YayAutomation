<?php
namespace YayMatik\Workflow\Core\Steps;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * The step that starts a workflow: it hooks its own events and reports each one.
 */
abstract class Trigger extends Step {

    public function kind(): string {
        return self::KIND_TRIGGER;
    }

    /** Picker section; empty for none. */
    public function category(): string {
        return '';
    }

    /** Data items every run context of this trigger holds. */
    abstract public function provides(): array;

    /**
     * Plain values true only at event time, read as `trigger.<key>`.
     *
     * @return array[] Key => data field definition (`DataItem`), with every default set.
     */
    public function facts(): array {
        return [];
    }

    /**
     * This trigger as one workflow's trigger node sets it up, for a trigger whose facts follow its settings; any other is itself.
     *
     * @param array $config
     */
    public function configured( array $config ): self { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers whose facts depend on their settings.
        return $this;
    }

    /** @return array Fact key => preview value. */
    public function sample_facts(): array {
        return [];
    }

    /**
     * Data items available from this trigger, including additions on `yaymatik_trigger_provides`.
     *
     * @internal The filter isn't the Extension API: other plugins use `yaymatik_register`.
     */
    final public function resolved_provides(): array {
        $items = (array) apply_filters( 'yaymatik_trigger_provides', $this->provides(), $this );
        return array_values( array_unique( array_filter( $items, 'is_string' ) ) );
    }

    /**
     * Hooks the events; calls `$emit( $args )` once per event.
     *
     * @param callable $emit fn( array $args ): void. Args must survive JSON (they go through Action Scheduler).
     */
    abstract public function listen( callable $emit ): void;

    /**
     * Run context for an event, or null when its subject is gone.
     *
     * @param array $args
     */
    abstract public function context( array $args ): ?array;

    /**
     * The run's `trigger` scope section, or null when the subject is gone.
     *
     * @param array $args
     * @return array|null Key => Ref or plain value (a fact only true at trigger time); never whole objects.
     */
    abstract public function refs( array $args ): ?array;

    /**
     * The trigger scope after `yaymatik_trigger_refs` added refs or snapshots; a missing subject stays missing.
     *
     * @internal The filter isn't the Extension API: other plugins use `yaymatik_register`.
     * @param array $args
     */
    final public function resolved_refs( array $args ): ?array {
        $refs = $this->refs( $args );
        if ( null === $refs ) {
            return null;
        }
        return (array) apply_filters( 'yaymatik_trigger_refs', $refs, $this, $args );
    }

    /**
     * The time a relative date filter counts back from; null for now.
     *
     * @param array $refs The run's stored trigger section.
     */
    public function as_of( array $refs ): ?int {
        return null;
    }

    /**
     * What the event is about, e.g. `order:12`.
     *
     * @param array $args
     */
    abstract public function subject( array $args ): string;

    /**
     * Whether a workflow with this config runs for the event.
     *
     * @param array $context
     * @param array $config
     */
    public function matches( array $context, array $config ): bool {
        return true;
    }

    /**
     * Last check before the event's workflows are queued, once per event.
     *
     * @param array $args
     */
    public function claim( array $args ): bool {
        return true;
    }

    /**
     * Why `claim()` refuses these args, recorded as a skipped run of each listening workflow; null records nothing.
     *
     * @param array $args
     */
    public function skip_reason( array $args ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers whose claim can refuse.
        return null;
    }

    /**
     * Once per workflow per claim key, recorded in `trigger_claims`.
     *
     * @param array $config
     */
    public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers with a setting for it.
        return false;
    }

    /** Days a claim lives before the daily cleanup deletes it; 0 = as long as the workflow exists. */
    public function claim_days(): int {
        return 0;
    }

    /**
     * Seconds after which `claims_per_workflow()` may claim the same key again; 0 = once for as long as the workflow exists.
     *
     * @param array $config
     */
    public function claim_cooldown( array $config ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers with a setting for it.
        return 0;
    }

    /**
     * What `claims_per_workflow()` claims once: the subject, or another key a trigger counts by.
     *
     * @param array $args
     */
    public function claim_key( array $args ): string {
        return $this->subject( $args );
    }

    /**
     * Other claim keys of the same subject, for a trigger without a cooldown: a claim under one refuses the start, and none is written.
     *
     * @param array $args
     * @return string[]
     */
    public function claim_aliases( array $args ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers whose subject has more than one key.
        return [];
    }

    /**
     * Whether a workflow with this config reacts to events its own runs cause.
     *
     * @param array $config
     */
    public function fires_for_own_runs( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers with a setting for it.
        return true;
    }

    /**
     * Why a run about this subject must stop before its next step, or null to go on.
     *
     * @param string $subject
     * @param array  $config  The trigger node's config in the run's version.
     * @param bool   $woke    The first check after the run resumed from a pause or a replay.
     */
    public function stop_reason( string $subject, array $config, bool $woke ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers whose subject can end a run.
        return null;
    }

    /** Whether a workflow over the run ceiling is turned off; false refuses the start and leaves the workflow on. */
    public function pauses_at_ceiling(): bool {
        return true;
    }

    /** What a test run starts on: `order` or `customer` (an id the user picks), '' for nothing to pick, null when this trigger offers no test run. */
    public function test_pick(): ?string {
        return null;
    }

    /**
     * The event a test run starts from, on the picked id (0 when nothing is picked).
     *
     * @param int $id
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- for triggers that offer a test run.
        return [];
    }

    /**
     * Nothing to do: what the trigger supplies is already in the Scope.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the contract every step shares.
        return StepResult::ok();
    }

    public function client_meta(): array {
        $meta = [ 'provides' => $this->resolved_provides() ];
        if ( '' !== $this->category() ) {
            $meta['category'] = $this->category();
        }
        foreach ( $this->facts() as $key => $fact ) {
            $client = [
                'key'         => 'trigger.' . $key,
                'label'       => $fact['label'],
                'type'        => $fact['type'],
                'valueType'   => $fact['value_type']->to_string(),
                'conditional' => true,
            ];
            if ( $fact['options'] ) {
                $client['options'] = Catalog::options( ( $fact['options'] )() );
            }
            $meta['facts'][] = $client;
        }
        return $meta;
    }
}
