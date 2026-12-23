<?php
namespace YayMatik\Pro\Workflow\Core\Segments;

use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Extension\Register\ExtensionModule;

defined( 'ABSPATH' ) || exit;

/** Ready-made segments: core's, then active plugins'. Use copies one into the editor; a template is never saved. */
final class SegmentTemplates {

    /**
     * Templates whose rules check now, `{ id, label, description, plugin, match, rules }`; `plugin` is empty for core's.
     *
     * @return array[]
     */
    public static function all(): array {
        $list = [];
        foreach ( self::core() as $id => $args ) {
            $list[] = self::entry( $id, $args, '' );
        }
        foreach ( ModuleRegistry::modules() as $module ) {
            if ( $module instanceof ExtensionModule ) {
                foreach ( $module->segment_templates() as $id => $args ) {
                    $list[] = self::entry( $id, $args, $module->label() );
                }
            }
        }
        return array_values( array_filter( $list ) );
    }

    /**
     * @param string $id
     * @param array  $args
     * @param string $plugin
     */
    private static function entry( string $id, array $args, string $plugin ): ?array {
        $criteria = Segments::check(
            [
                'match' => $args['match'],
                'rules' => $args['rules'],
            ]
        );
        if ( is_wp_error( $criteria ) || count( $criteria['rules'] ) !== count( $args['rules'] ) ) {
            return null;
        }
        return [
            'id'          => $id,
            'label'       => $args['label'],
            'description' => $args['description'],
            'plugin'      => $plugin,
        ] + $criteria;
    }

    /**
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     * @param array  $more
     */
    private static function rule( string $field, string $operator, $value, array $more = [] ): array {
        return $more + [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    /** @return array[] By id. */
    private static function core(): array {
        return [
            'vip'        => [
                'label'       => __( 'VIP', 'yaymatik-automation-for-woocommerce' ),
                'description' => __( 'Customers who spent the most with you.', 'yaymatik-automation-for-woocommerce' ),
                'match'       => 'all',
                'rules'       => [ self::rule( 'customer.total_spent', 'greater_than', '500' ) ],
            ],
            'lapsed'     => [
                'label'       => __( 'Lapsed', 'yaymatik-automation-for-woocommerce' ),
                'description' => __( 'Customers who bought before but not lately.', 'yaymatik-automation-for-woocommerce' ),
                'match'       => 'all',
                'rules'       => [
                    self::rule( 'customer.paid_order_count', 'greater_than', '0' ),
                    self::rule( 'customer.last_order_date', 'not_in_last', '90', [ 'unit' => 'days' ] ),
                ],
            ],
            'first_time' => [
                'label'       => __( 'First-time buyers', 'yaymatik-automation-for-woocommerce' ),
                'description' => __( 'Customers whose first and only order is recent.', 'yaymatik-automation-for-woocommerce' ),
                'match'       => 'all',
                'rules'       => [
                    self::rule( 'customer.paid_order_count', 'equal', '1' ),
                    self::rule( 'customer.last_order_date', 'in_last', '30', [ 'unit' => 'days' ] ),
                ],
            ],
            'repeat'     => [
                'label'       => __( 'Repeat buyers', 'yaymatik-automation-for-woocommerce' ),
                'description' => __( 'Customers who came back to buy again.', 'yaymatik-automation-for-woocommerce' ),
                'match'       => 'all',
                'rules'       => [ self::rule( 'customer.paid_order_count', 'greater_than', '1' ) ],
            ],
        ];
    }
}
