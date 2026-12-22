<?php
namespace YayMatik\Pro\Workflow\Core\Http;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** "All trigger data": each data item the trigger supplies with its plain fields (`order.total`), then the trigger's facts. */
final class TriggerPayload {

    /**
     * @param Values       $values
     * @param Trigger|null $trigger
     */
    public static function of( Values $values, ?Trigger $trigger ): array {
        if ( ! $trigger ) {
            return [];
        }
        $payload = [];
        $items   = DataRegistry::items();
        foreach ( array_diff( $trigger->resolved_provides(), DataRegistry::ALWAYS ) as $id ) {
            $item = $items[ $id ] ?? null;
            if ( $item ) {
                $fields = self::fields( $values, $item );
                if ( null !== $fields ) {
                    $payload[ $id ] = $fields;
                }
            }
        }
        foreach ( array_keys( $trigger->facts() ) as $key ) {
            $value = self::read( $values, 'trigger.' . $key );
            if ( null !== $value ) {
                self::put( $payload, explode( '.', (string) $key ), $value );
            }
        }
        return $payload;
    }

    /**
     * The item's fields that hold one plain value; null when its record is gone.
     *
     * @param Values   $values
     * @param DataItem $item
     */
    private static function fields( Values $values, DataItem $item ): ?array {
        $fields = [];
        try {
            foreach ( $item->fields() as $key => $field ) {
                /** @var Type $type */
                $type = $field['value_type'];
                if ( $field['block'] || $field['meta'] || ! $field['merge_tag'] || $type->is( Type::ENTITY ) || $type->is( Type::LIST ) ) {
                    continue;
                }
                $value = $values->get( 'trigger.' . $item->id() . '.' . $key );
                if ( null === $value || is_scalar( $value ) ) {
                    $fields[ $key ] = $value;
                }
            }
        } catch ( GoneEntity $gone ) {
            return null;
        }
        return $fields;
    }

    /**
     * @param Values $values
     * @param string $path
     * @return mixed A plain value or a nested array; null otherwise.
     */
    private static function read( Values $values, string $path ) {
        try {
            $value = $values->get( $path );
        } catch ( GoneEntity $gone ) {
            return null;
        }
        return is_scalar( $value ) || is_array( $value ) ? $value : null;
    }

    /**
     * @param array    $payload
     * @param string[] $segments
     * @param mixed    $value
     */
    private static function put( array &$payload, array $segments, $value ): void {
        $node = &$payload;
        foreach ( $segments as $segment ) {
            if ( isset( $node[ $segment ] ) && ! is_array( $node[ $segment ] ) ) {
                return;
            }
            $node = &$node[ $segment ];
        }
        $node = $value;
    }
}
