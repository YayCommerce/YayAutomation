<?php
namespace YayMatik\Workflow\Core\Tags;

use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Which workflows use which tag keys, live or draft. */
final class TagUsage {

    /** The tag steps; each stores its key in `config.tag`. */
    private const STEPS = [ 'add_customer_tag', 'remove_customer_tag', 'add_order_tag', 'remove_order_tag', 'customer_tag_added' ];

    /** @var array[]|null Key => [ [ id, name ] ], once per request. */
    private static $by_key = null;

    /**
     * Workflows that use a key: `id`, `name`.
     *
     * @param string $key
     */
    public static function of( string $key ): array {
        if ( null === self::$by_key ) {
            self::$by_key = [];
            foreach ( WorkflowStore::all() as $workflow ) {
                $keys = array_unique( array_merge( self::keys( $workflow['graph'] ), self::keys( (array) ( $workflow['draft'] ?? [] ) ) ) );
                foreach ( $keys as $used ) {
                    self::$by_key[ $used ][] = [
                        'id'   => (string) $workflow['id'],
                        'name' => (string) $workflow['name'],
                    ];
                }
            }
        }
        return self::$by_key[ $key ] ?? [];
    }

    /**
     * The tag keys a graph stores: the tag steps' settings and the values of rules on `customer.tags` or `order.tags`, at any depth.
     *
     * @param array $graph
     * @return string[]
     */
    public static function keys( array $graph ): array {
        $keys = [];
        foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : [] as $node ) {
            $config = is_array( $node['data']['config'] ?? null ) ? $node['data']['config'] : [];
            if ( in_array( $node['data']['block'] ?? '', self::STEPS, true ) && is_string( $config['tag'] ?? null ) && '' !== $config['tag'] ) {
                $keys[] = $config['tag'];
            }
            $keys = array_merge( $keys, self::rule_keys( $config ) );
        }
        return array_values( array_unique( $keys ) );
    }

    /**
     * Values of tag rules anywhere in a config: conditions, Switch cases, Get data filters, groups.
     *
     * @param array $config
     * @return string[]
     */
    private static function rule_keys( array $config ): array {
        $keys = [];
        if ( is_string( $config['field'] ?? null ) && preg_match( '/(^|\.)(customer|order)\.tags$/', $config['field'] ) ) {
            $keys = array_values( array_filter( (array) ( $config['value'] ?? [] ), 'is_string' ) );
        }
        foreach ( $config as $value ) {
            if ( is_array( $value ) ) {
                $keys = array_merge( $keys, self::rule_keys( $value ) );
            }
        }
        return $keys;
    }
}
