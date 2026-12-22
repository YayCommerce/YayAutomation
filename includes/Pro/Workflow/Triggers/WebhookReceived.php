<?php
namespace YayMatik\Pro\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\LearnedFields;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Another service calls the workflow's incoming webhook (`IncomingHooks`). Event args hold `body` (the call's fields) and `call` (its `id` field, '' without one). */
class WebhookReceived extends Trigger {

    public const ID = 'webhook_received';

    /** @var array[] Fields learned from a test call, of the node this copy was made for. */
    private $fields = [];

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Webhook received', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when another service calls this workflow’s incoming webhook.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'webhook';
    }

    public function category(): string {
        return 'flow';
    }

    public function summary(): string {
        return __( 'When another service calls this workflow’s incoming webhook', 'yaymatik-automation-for-woocommerce' );
    }

    public function provides(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::inputs( 'fields', __( 'Fields from a test call', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config           = parent::sanitize( $config );
        $config['fields'] = LearnedFields::sanitize( $config['fields'] );
        return $config;
    }

    /**
     * @param array $config
     */
    public function configured( array $config ): self {
        $copy         = clone $this;
        $copy->fields = $this->sanitize( $config )['fields'];
        return $copy;
    }

    public function facts(): array {
        return LearnedFields::facts( $this->fields );
    }

    /** The test call's body, nested as it came. */
    public function sample_facts(): array {
        return LearnedFields::body( $this->fields );
    }

    public function test_pick(): ?string {
        return '';
    }

    /**
     * @param int $id
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- nothing is picked.
        return [
            'body' => $this->sample_facts(),
            'call' => 'test',
        ];
    }

    public function listen( callable $emit ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- `IncomingHooks::receive()` starts the runs, nothing hooks this trigger.

    /**
     * Never empty: the Dispatcher takes an empty context for a subject that is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        return [ 'call' => (string) ( $args['call'] ?? '' ) ];
    }

    /**
     * The call's fields, nested: `trigger.customer.email` walks them.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        return (array) ( $args['body'] ?? [] );
    }

    /**
     * @param array $args
     */
    public function subject( array $args ): string {
        return 'hook:' . (string) ( $args['call'] ?? '' );
    }
}
