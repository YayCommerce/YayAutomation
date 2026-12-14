<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** The fields a rule may compare at one step: data items, facts, `loop.item.*`, `loop.index` and `steps.<id>.<key>`. */
final class FieldSource {

    /** @var Trigger|null */
    private $trigger;

    /** @var array|null `item` => entity type id or null; null outside loops. */
    private $loop;

    /** @var array[] `steps.<id>.<key>` => field definition. */
    private $outputs;

    /** @var string[] `steps.<id>.<key>` of the list outputs of Get data steps, for For each. */
    private $lists = [];

    /** @var string|null The one entity whose fields this source reads, for the filters of a query. */
    private $only = null;

    /**
     * @param Trigger|null $trigger
     * @param array|null   $loop
     * @param array[]      $outputs
     */
    public function __construct( ?Trigger $trigger = null, ?array $loop = null, array $outputs = [] ) {
        $this->trigger = $trigger;
        $this->loop    = $loop;
        $this->outputs = [];
        foreach ( $outputs as $key => $output ) {
            if ( ! empty( $output['list'] ) ) {
                $this->lists[] = (string) $key;
            }
            $field = self::from_output( $output );
            if ( $field ) {
                $this->outputs[ $key ] = $field;
            }
        }
    }

    /**
     * The fields of one entity only (`order.total`), whatever the workflow's trigger gives.
     *
     * @param string $type An entity type id.
     */
    public static function entity( string $type ): self {
        $source       = new self();
        $source->only = $type;
        return $source;
    }

    /**
     * The lists For each can run over that come from a step: their paths.
     *
     * @return string[]
     */
    public function lists(): array {
        return $this->lists;
    }

    public function trigger(): ?Trigger {
        return $this->trigger;
    }

    /**
     * Field definition by full key, or null when this step can't compare it.
     *
     * @param string $key
     */
    public function field( string $key ): ?array {
        $segments = explode( '.', $key );
        if ( null !== $this->only ) {
            $entity = DataRegistry::entities()[ $this->only ] ?? null;
            return $entity && 2 === count( $segments ) && $segments[0] === $this->only ? ( $entity->fields()[ $segments[1] ] ?? null ) : null;
        }
        if ( 'steps' === $segments[0] ) {
            return $this->outputs[ $key ] ?? null;
        }
        if ( Scope::LOOP !== $segments[0] ) {
            return DataRegistry::field( $key, $this->trigger );
        }
        if ( null === $this->loop ) {
            return null;
        }
        if ( 'loop.index' === $key ) {
            return DataItem::with_defaults(
                [
                    'label' => __( 'Item number', 'yaymatik-automation-for-woocommerce' ),
                    'type'  => DataItem::TYPE_NUMBER,
                ]
            );
        }
        $entity = DataRegistry::entities()[ (string) $this->loop['item'] ] ?? null;
        if ( 'item' !== ( $segments[1] ?? '' ) || ! $entity || count( $segments ) < 3 ) {
            return null;
        }
        // Relations are followed like merge tags: `loop.item.product.name`.
        foreach ( array_slice( $segments, 2 ) as $i => $segment ) {
            $field = $entity ? ( $entity->fields()[ $segment ] ?? null ) : null;
            if ( ! $field ) {
                return null;
            }
            if ( count( $segments ) - 1 === 2 + $i ) {
                return $field;
            }
            /** @var Type $type */
            $type   = $field['value_type'];
            $entity = $type->is( Type::ENTITY ) ? ( DataRegistry::entities()[ $type->entity_type() ] ?? null ) : null;
        }
        return null;
    }

    /**
     * A step output as a comparable field: text, number, money, enum and yes/no; null for others.
     *
     * @param array $output
     */
    private static function from_output( array $output ): ?array {
        $type = $output['type'] ?? null;
        if ( ! $type instanceof Type ) {
            return null;
        }
        $types = [
            Type::STRING  => DataItem::TYPE_STRING,
            Type::NUMBER  => DataItem::TYPE_NUMBER,
            Type::MONEY   => DataItem::TYPE_NUMBER,
            Type::ENUM    => DataItem::TYPE_ENUM,
            Type::BOOLEAN => DataItem::TYPE_BOOLEAN,
        ];
        foreach ( $types as $name => $condition ) {
            if ( $type->is( $name ) ) {
                $options = $output['options'] ?? null;
                return DataItem::with_defaults(
                    [
                        'label'      => (string) $output['label'],
                        'type'       => $condition,
                        'value_type' => $type,
                        'options'    => is_callable( $options ) ? $options : fn() => (array) $options,
                    ]
                );
            }
        }
        return null;
    }
}
