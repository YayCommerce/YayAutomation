<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\DataItems\NoteData;

defined( 'ABSPATH' ) || exit;

/** Fires when a note is added to an order: by the store, WooCommerce (status changes) or a workflow. */
class OrderNoteAdded extends OrderTrigger {

    public const ID = 'order_note_added';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Order note added', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when a note is added to an order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-square';
    }

    public function fields(): array {
        return [
            Field::select( 'note_type', __( 'Note type', 'yaymatik-automation-for-woocommerce' ), self::types() )->default( 'any' ),
            Field::text( 'contains', __( 'Note contains', 'yaymatik-automation-for-woocommerce' ) )
                ->placeholder( __( 'Any text', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Not case sensitive. Leave empty for any note.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::toggle( 'skip_yaymatik', __( 'Skip notes added by YayMatik workflows', 'yaymatik-automation-for-woocommerce' ) )
                ->default( true )
                ->help( __( 'Keeps a workflow from starting itself when a step adds a note or changes the order status.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.note_type }}: which notes count, e.g. "Private note" or "Any note"; keep {{ … }} as it is. */
        return __( '{{ config.note_type }} added to an order', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Each note, and whether a run was being run when it was added.
     *
     * @param callable $emit
     */
    public function listen( callable $emit ): void {
        // A note WooCommerce adds for a status change carries no mark of who caused it.
        add_action(
            'woocommerce_order_note_added',
            function ( $note_id, $order = null ) use ( $emit ) {
                if ( ! $order instanceof \WC_Order ) {
                    return;
                }
                $worker = Runtime::worker();
                $emit(
                    [
                        'order_id' => (int) $order->get_id(),
                        'note_id'  => (int) $note_id,
                        'by_run'   => $worker && null !== $worker->current(),
                    ]
                );
            },
            10,
            2
        );
    }

    public function provides(): array {
        return array_merge( parent::provides(), [ NoteData::ID ] );
    }

    /**
     * Adds the note's type and text, read with its tags stripped; null when the note is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        $context = parent::context( $args );
        $note    = NoteData::find( absint( $args['note_id'] ?? 0 ) );
        if ( ! $context || ! $note || (int) $note->comment_post_ID !== (int) $args['order_id'] ) {
            return null;
        }
        return $context + [
            'note_type' => NoteData::type_of( $note ),
            'note_text' => NoteData::plain( (string) $note->comment_content ),
            'by_run'    => ! empty( $args['by_run'] ),
        ];
    }

    /**
     * The note by its id only: its text is read when a step uses it.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $refs    = parent::refs( $args );
        $note_id = absint( $args['note_id'] ?? 0 );
        return $refs && $note_id > 0 ? $refs + [ NoteData::ID => new Ref( NoteData::ID, $note_id ) ] : $refs;
    }

    public function matches( array $context, array $config ): bool {
        if ( $context['by_run'] && $config['skip_yaymatik'] ) {
            return false;
        }
        if ( 'any' !== $config['note_type'] && $context['note_type'] !== $config['note_type'] ) {
            return false;
        }
        // Saving the setting turns a lone `<` into `&lt;`, and a note may hold either form.
        $contains = NoteData::plain( $config['contains'] );
        return '' === $contains || false !== strpos( wc_strtolower( $context['note_text'] ), wc_strtolower( $contains ) );
    }

    public function fires_for_own_runs( array $config ): bool {
        return ! ( $config['skip_yaymatik'] ?? true );
    }

    private static function types(): array {
        return [ 'any' => __( 'Any note', 'yaymatik-automation-for-woocommerce' ) ] + NoteData::types();
    }
}
