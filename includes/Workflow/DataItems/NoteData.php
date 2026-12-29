<?php
namespace YayMatik\Workflow\DataItems;

use YayMatik\Workflow\Core\Data\DataItem;

defined( 'ABSPATH' ) || exit;

/** An order note (\WP_Comment of type `order_note`), supplied by Order note added; read when used, never stored in the run. */
final class NoteData extends DataItem {

    public const ID = 'note';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Order note', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'The order note that started the run: its text and type.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'sticky-note';
    }

    /** Type slug => label, as Order note added names them. */
    public static function types(): array {
        return [
            'private'  => __( 'Private note', 'yaymatik-automation-for-woocommerce' ),
            'customer' => __( 'Note to customer', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    protected function define(): array {
        return [
            'text' => [
                'label' => __( 'Note text', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'value' => fn( \WP_Comment $note ) => self::plain( (string) $note->comment_content ),
            ],
            'type' => [
                'label'   => __( 'Note type', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_ENUM,
                'value'   => fn( \WP_Comment $note ) => self::type_of( $note ),
                'options' => [ self::class, 'types' ],
            ],
        ];
    }

    /**
     * The note with this id, while it is an order note.
     *
     * @param int $note_id
     */
    public static function find( int $note_id ): ?\WP_Comment {
        $note = $note_id > 0 ? get_comment( $note_id ) : null;
        return $note instanceof \WP_Comment && 'order_note' === $note->comment_type ? $note : null;
    }

    /**
     * @param \WP_Comment $note
     */
    public static function type_of( \WP_Comment $note ): string {
        return get_comment_meta( (int) $note->comment_ID, 'is_customer_note', true ) ? 'customer' : 'private';
    }

    /**
     * The text with its tags stripped and its entities decoded.
     *
     * @param string $text
     */
    public static function plain( string $text ): string {
        return html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
    }

    public function sample(): array {
        return [
            'text' => __( 'Sample note', 'yaymatik-automation-for-woocommerce' ),
            'type' => 'private',
        ];
    }
}
