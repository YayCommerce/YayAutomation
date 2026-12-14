<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Query\Lists;

defined( 'ABSPATH' ) || exit;

/** The lists For each can run over: core's data fields marked `for_each`, each a list of entities (`order.items`, `cart.line_items`). */
final class ListSources {

    /**
     * Path => [ label, item ] of every list field of the data items, `item` being the entity type of its items.
     *
     * @return array[]
     */
    public static function paths(): array {
        $paths = [];
        foreach ( DataRegistry::items() as $id => $item ) {
            foreach ( $item->fields() as $key => $field ) {
                $entity = $field['for_each'] ? self::entity_of( $field['value_type'] ) : null;
                if ( null !== $entity ) {
                    $paths[ "$id.$key" ] = [
                        'label' => $field['label'],
                        'item'  => $entity,
                    ];
                }
            }
        }
        return $paths;
    }

    /**
     * The source behind a path, or null when the path holds no list.
     *
     * @param Scope  $scope
     * @param string $path
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public static function from( Scope $scope, string $path ): ?ListSource {
        $query = Lists::parse( $path );
        if ( $query ) {
            $stored = $scope->get( $path );
            return is_array( $stored ) ? Lists::source( $query['key'], $stored ) : null;
        }
        if ( ! isset( self::paths()[ $path ] ) ) {
            return null;
        }
        $value = $scope->get( $path );
        if ( ! is_array( $value ) ) {
            return null;
        }
        return new RefList( array_values( array_filter( $value, fn( $each ) => $each instanceof Ref ) ) );
    }

    /**
     * The entity type of the items a path lists: a core list field's, or a Get data step's list.
     *
     * @param string $path
     */
    public static function item_of( string $path ): ?string {
        $query = Lists::parse( $path );
        return $query ? Lists::entity_type( $query['key'] ) : ( self::paths()[ $path ]['item'] ?? null );
    }

    /**
     * The entity type of a `list<entity<…>>`, else null.
     *
     * @param mixed $type
     */
    private static function entity_of( $type ): ?string {
        $item = $type instanceof Type && $type->is( Type::LIST ) ? $type->item_type() : null;
        return $item && $item->is( Type::ENTITY ) ? $item->entity_type() : null;
    }
}
