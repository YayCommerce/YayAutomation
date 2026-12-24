<?php
namespace YayMatik\Workflow\Core\Apps;

defined( 'ABSPATH' ) || exit;

/** The app types, by id. Core only: YayMatik Pro adds its own on `yaymatik_app_types`; other plugins can't. */
final class AppTypes {

    /** @return AppType[] By id; the first claim of an id wins. */
    public static function all(): array {
        $types = [];
        /** @internal YayMatik Pro's filter, not the Extension API. */
        foreach ( (array) apply_filters( 'yaymatik_app_types', [] ) as $class ) {
            $type = is_string( $class ) && is_subclass_of( $class, AppType::class ) ? new $class() : $class;
            if ( $type instanceof AppType && ! isset( $types[ $type->id() ] ) ) {
                $types[ $type->id() ] = $type;
            }
        }
        return $types;
    }

    /**
     * @param string $id
     */
    public static function get( string $id ): ?AppType {
        return self::all()[ $id ] ?? null;
    }
}
