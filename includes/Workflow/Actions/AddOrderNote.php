<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Triggers\OrderNoteAdded;

defined( 'ABSPATH' ) || exit;

/** Adds a note to the order; WooCommerce emails a customer note to the customer. */
class AddOrderNote extends Action {

    public const ID = 'add_order_note';

    /** Comment meta on a note a workflow added: the step's key. */
    private const META_KEY = '_yaymatik_step_key';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add order note', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Add a private note to the order, or a note the customer gets by email.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-square';
    }

    public function category(): string {
        return self::CATEGORY_ORDER;
    }

    public function requires(): array {
        return [ OrderData::ID ];
    }

    public function emits(): array {
        return [ OrderNoteAdded::ID ];
    }

    public function fields(): array {
        return [
            Field::select( 'type', __( 'Note type', 'yaymatik-automation-for-woocommerce' ), self::types() )->default( 'private' ),
            Field::textarea( 'note', __( 'Note', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name, e.g. "Add order note"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a note.', 'yaymatik-automation-for-woocommerce' ) )
                ->variables(),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.type }}: note type (private or to the customer), {{ config.note }}: the note text; keep {{ … }} as it is. */
        return __( '{{ config.type }}: {{ config.note }}', 'yaymatik-automation-for-woocommerce' );
    }

    public function outputs( array $config ): array {
        return [
            'type' => [
                'label'   => __( 'Note type', 'yaymatik-automation-for-woocommerce' ),
                'type'    => Type::enum(),
                'options' => self::types(),
            ],
        ];
    }

    /**
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the contract every action shares.
        return $scope->entity( OrderData::ID ) ? null : StepResult::skipped( __( 'There is no order to add the note to.', 'yaymatik-automation-for-woocommerce' ) );
    }

    public function run( Scope $scope, array $config ): StepResult {
        $stop = $this->precheck( $scope, $config );
        if ( $stop ) {
            return $stop;
        }
        $order = $scope->entity( OrderData::ID );
        $key   = $scope->step_key();
        // The note a first try saved: adding it again would repeat it, and a customer note its email.
        if ( null !== $scope->reopened() && self::saved( $order, $key ) ) {
            return StepResult::ok( [ 'type' => $config['type'] ] );
        }
        // WooCommerce shows notes through wp_kses_post() but emails a customer note as is.
        $note = wp_kses_post( self::render( $config['note'], $scope ) );
        // The key goes in with the note: add_order_note() emails a customer note before it returns, so a key added after could be lost to a crash in that mail.
        $keyed = function ( $data ) use ( $key, &$keyed ) {
            remove_filter( 'woocommerce_new_order_note_data', $keyed, 10 );
            $data['comment_meta'] = array_merge( (array) ( $data['comment_meta'] ?? [] ), [ self::META_KEY => $key ] );
            return $data;
        };
        add_filter( 'woocommerce_new_order_note_data', $keyed, 10, 1 );
        try {
            $order->add_order_note( $note, 'customer' === $config['type'] ? 1 : 0 );
        } finally {
            remove_filter( 'woocommerce_new_order_note_data', $keyed, 10 );
        }
        return StepResult::ok( [ 'type' => $config['type'] ] );
    }

    /**
     * @param \WC_Order $order
     * @param string    $key
     */
    private static function saved( $order, string $key ): bool {
        // WooCommerce hides its order notes from every comment query, as `wc_get_order_notes()` undoes for its own.
        $hide = [ 'WC_Comments', 'exclude_order_comments' ];
        remove_filter( 'comments_clauses', $hide, 10 );
        try {
            return (bool) get_comments(
                [
                    'post_id'    => $order->get_id(),
                    'type'       => 'order_note',
                    'number'     => 1,
                    'fields'     => 'ids',
                    'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only on a second try.
                    'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- only on a second try.
                ]
            );
        } finally {
            add_filter( 'comments_clauses', $hide, 10, 1 );
        }
    }

    private static function types(): array {
        return [
            'private'  => __( 'Private note', 'yaymatik-automation-for-woocommerce' ),
            'customer' => __( 'Note to customer', 'yaymatik-automation-for-woocommerce' ),
        ];
    }
}
