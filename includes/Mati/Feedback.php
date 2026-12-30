<?php
namespace YayMatik\Mati;

defined( 'ABSPATH' ) || exit;

/** What testers said about Mati's answers and its coming screens: the last 200, for Jack. */
final class Feedback {

    private const OPTION = 'yaymatik_mati_feedback';

    private const KEEP = 200;

    /**
     * @param string $item  Roadmap item, e.g. `MT1`.
     * @param bool   $yes
     * @param string $note
     * @param string $ref   What it was about: a run id, the owner's request.
     */
    public static function add( string $item, bool $yes, string $note, string $ref ): void {
        $all   = self::all();
        $all[] = [
            'at'   => gmdate( 'Y-m-d H:i' ),
            'user' => get_current_user_id(),
            'item' => $item,
            'yes'  => $yes,
            'note' => $note,
            'ref'  => $ref,
        ];
        update_option( self::OPTION, array_slice( $all, -self::KEEP ), false );
    }

    /** @return array[] */
    private static function all(): array {
        return (array) get_option( self::OPTION, [] );
    }

    /**
     * `wp yaymatik mati feedback`: prints every entry, oldest first.
     *
     * @param array $args
     * @param array $assoc
     */
    public static function command( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI's signature.
        $rows = array_map(
            static function ( array $entry ): array {
                $entry['yes'] = $entry['yes'] ? 'yes' : 'no';
                return $entry;
            },
            self::all()
        );
        \WP_CLI\Utils\format_items( 'table', $rows, [ 'at', 'user', 'item', 'yes', 'note', 'ref' ] );
    }
}
