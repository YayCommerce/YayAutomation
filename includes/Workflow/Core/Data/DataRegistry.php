<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\DataItems\SiteData;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Every data item, and fields by their full key (`order.total`); the admin app gets them through `to_client()`.
 */
final class DataRegistry {

    /** Items available in every workflow, whatever the trigger supplies. */
    public const ALWAYS = [ SiteData::ID ];

    /** @var DataItem[]|null By item id. */
    private static $items = null;

    /** @var DataItem[]|null By entity type id. */
    private static $entities = null;

    /** @return DataItem[] */
    public static function items(): array {
        if ( null !== self::$items ) {
            return self::$items;
        }
        $items = array_filter( self::entities(), fn( DataItem $item ) => $item->standalone() );
        if ( ! Extensions::registering() ) {
            self::$items = $items;
        }
        return $items;
    }

    /**
     * Every entity type a Scope can read: the items, plus those reached only through a relation.
     *
     * @return DataItem[]
     */
    public static function entities(): array {
        if ( null !== self::$entities ) {
            return self::$entities;
        }
        $entities = ModuleRegistry::data( ModuleRegistry::modules() );
        // Read from a `yaymatik_register` callback: other plugins' modules are still missing, so not kept.
        if ( ! Extensions::registering() ) {
            self::$entities = $entities;
        }
        return $entities;
    }

    /**
     * What an item of a For each list provides to the steps in its body: its own data item id (`order`) when it is one, and the data items its relations point at (`customer`).
     *
     * @param string          $type     Entity type id of the list's items.
     * @param DataItem[]|null $entities Null = `entities()`.
     * @return string[] Data item id => the relation field that leads to it ('' for the item itself).
     */
    public static function loop_provides( string $type, ?array $entities = null ): array {
        $entities = $entities ?? self::entities();
        $entity   = $entities[ $type ] ?? null;
        if ( ! $entity ) {
            return [];
        }
        $standalone = array_filter( $entities, fn( DataItem $item ) => $item->standalone() );
        $provides   = isset( $standalone[ $type ] ) ? [ $type => '' ] : [];
        foreach ( $entity->fields() as $key => $field ) {
            $value_type = $field['value_type'];
            $target     = $value_type instanceof Type && $value_type->is( Type::ENTITY ) ? $value_type->entity_type() : null;
            if ( null !== $target && isset( $standalone[ $target ] ) && ! isset( $provides[ $target ] ) ) {
                $provides[ $target ] = (string) $key;
            }
        }
        return $provides;
    }

    /**
     * Field definition by full key, or null when unknown; `trigger.<fact>` is the given trigger's.
     *
     * @param string       $key
     * @param Trigger|null $trigger
     */
    public static function field( string $key, ?Trigger $trigger = null ): ?array {
        list( $item, $field ) = array_pad( explode( '.', $key, 2 ), 2, '' );
        if ( 'trigger' === $item ) {
            return $trigger ? ( $trigger->facts()[ $field ] ?? null ) : null;
        }
        $item = self::items()[ $item ] ?? null;
        return $item ? ( $item->fields()[ $field ] ?? null ) : null;
    }

    /**
     * The item a full key belongs to: `order.total` → `order`.
     *
     * @param string $key
     */
    public static function item_of( string $key ): string {
        return explode( '.', $key, 2 )[0];
    }

    /**
     * Shape must match `DataItemMeta` in apps/admin-page/src/types/localize.d.ts.
     */
    public static function to_client(): array {
        return array_values( array_map( [ self::class, 'client' ], self::items() ) );
    }

    /** The entities a step reads through a list, never on their own (`order_item`); shaped as `to_client()`. */
    public static function entities_to_client(): array {
        return array_values( array_map( [ self::class, 'client' ], array_diff_key( self::entities(), self::items() ) ) );
    }

    /**
     * @param DataItem $item
     */
    private static function client( DataItem $item ): array {
        $fields    = [];
        $relations = [];
        foreach ( $item->fields() as $key => $field ) {
            /** @var Type $type */
            $type = $field['value_type'];
            // A relation to one entity isn't a field: its fields are the related item's.
            if ( $type->is( Type::ENTITY ) ) {
                $relations[] = [
                    'key'   => $item->id() . '.' . $key,
                    'label' => $field['label'],
                    'item'  => $type->entity_type(),
                ];
                continue;
            }
            $client = [
                'key'         => $item->id() . '.' . $key,
                'label'       => $field['label'],
                'type'        => $field['type'],
                'valueType'   => $type->to_string(),
                'conditional' => $field['conditional'],
            ];
            if ( $field['options'] ) {
                $client['options'] = Catalog::options( ( $field['options'] )() );
            }
            if ( $field['block'] ) {
                $client['block'] = true;
            }
            if ( ! empty( $field['query'] ) ) {
                $client['queryable'] = true;
            }
            if ( $field['help'] ) {
                $client['help'] = $field['help'];
            }
            if ( $field['search'] ) {
                $client['search'] = $field['search'];
            }
            if ( ! $field['merge_tag'] ) {
                $client['mergeTag'] = false;
            }
            $fields[] = $client;
        }
        return [
            'id'          => $item->id(),
            'label'       => $item->label(),
            'description' => $item->description(),
            'icon'        => $item->icon(),
            'provides'    => array_keys( self::loop_provides( $item->id() ) ),
            'sources'     => Lists::sources( $item->id() ),
            'fields'      => $fields,
            'relations'   => $relations,
        ];
    }
}
