<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\FieldSource;

defined( 'ABSPATH' ) || exit;

/** The lists a Get data step hands to For each: its list output's key, the entity behind it and how to read it. */
final class Lists {

    /** List output key => entity type id. */
    private const ENTITIES = [
        'orders'    => 'order',
        'customers' => 'customer',
        'products'  => 'product',
        'coupons'   => 'coupon',
    ];

    /**
     * The list key and step of a path `steps.<id>.<key>` that names a Get data list, or null.
     *
     * @param string $path
     * @return array{step: string, key: string}|null
     */
    public static function parse( string $path ): ?array {
        $found = preg_match( '/^steps\.([A-Za-z0-9_-]+)\.(' . implode( '|', array_keys( self::ENTITIES ) ) . ')$/', $path, $parts );
        return $found ? [
            'step' => $parts[1],
            'key'  => $parts[2],
        ] : null;
    }

    /**
     * The entity type of the items of a list key, null when it isn't one.
     *
     * @param string $key
     */
    public static function entity_type( string $key ): ?string {
        return self::ENTITIES[ $key ] ?? null;
    }

    /**
     * The entity a list key reads, on this site now.
     *
     * @param string $key
     */
    public static function entity( string $key ): ?Entity {
        switch ( $key ) {
            case 'orders':
                return OrderEntity::current();
            case 'customers':
                return CustomerEntity::current();
            case 'products':
                return PostEntity::products();
            case 'coupons':
                return PostEntity::coupons();
        }
        return null;
    }

    /**
     * The compiler of a list key's entity.
     *
     * @param string $key
     */
    public static function compiler( string $key ): ?Compiler {
        $entity = self::entity( $key );
        return $entity ? new Compiler( $entity, [ FieldSource::entity( $entity->type() ), 'field' ], wp_timezone() ) : null;
    }

    /**
     * The source of a stored query. A stored query is data: it is checked again by the compiler on every read.
     *
     * @param string $key
     * @param array  $query
     */
    public static function source( string $key, array $query ): ?QuerySource {
        $entity   = self::entity( $key );
        $compiler = self::compiler( $key );
        return $entity && $compiler ? new QuerySource( $entity, $compiler, new WpdbRunner(), $query ) : null;
    }

    /**
     * A row as a person reads it: an order's number and name, an account's name and email, a product's title, a coupon's code.
     *
     * @param string $key
     * @param int    $id
     */
    public static function label( string $key, int $id ): string {
        switch ( $key ) {
            case 'orders':
                $order = wc_get_order( $id );
                $name  = $order ? trim( $order->get_formatted_billing_full_name() ) : '';
                return $order ? trim( '#' . $order->get_order_number() . ( '' === $name ? '' : ' · ' . $name ) ) : '#' . $id;
            case 'customers':
                $user = get_userdata( $id );
                return $user ? $user->display_name . ' · ' . $user->user_email : '#' . $id;
        }
        $title = get_the_title( $id );
        return '' === $title ? '#' . $id : $title;
    }
}
