<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\DataItems\SiteData;

defined( 'ABSPATH' ) || exit;

/**
 * What a run's steps read, by path: `trigger.*` (Refs or plain values), `steps.<id>.*`, `run.*`, `site.*`, and inside a loop `loop.item` / `loop.index`.
 */
final class Scope implements Values {

    public const SECTIONS = [ 'trigger', 'steps', 'run' ];

    /** Set from the innermost loop before each step, never stored. */
    public const LOOP = 'loop';

    /** @var array[] */
    private $data = [];

    /** @var RefResolver */
    private $resolver;

    /** @var DataItem[] By entity type id. */
    private $entities;

    /** @var callable|null fn( string $step_id, string $key, array $outputs, bool $html ): ?string */
    private $output_display = null;

    /** @var Trigger|null The run's trigger: it defines the `trigger.<fact>` values. */
    private $trigger = null;

    /** @var FieldSource|null */
    private $fields = null;

    /** @var array `item` (a Ref) and `index` of the innermost loop's item; empty outside loops. */
    private $loop = [];

    /** @var Ref[] The item of every loop the step is in, outermost first. */
    private $loops = [];

    /** @var array[] Entity type id => `DataRegistry::loop_provides()`. */
    private $provided = [];

    /** @var string The key of the step running now (`StepKey`); not stored. */
    private $key = '';

    /** @var array|null The stored output of the step's row on a second try or replay; not stored. */
    private $reopened;

    /** @var bool A test run: steps do nothing real. Set from the run's `mode`; not stored. */
    private $test = false;

    /** @var bool The workflow's Transactional emails only switch, read each slice; not stored. */
    private $transactional = false;

    /** @var int The run's workflow; 0 outside a run. Not stored. */
    private $workflow_id = 0;

    /**
     * @param array            $data     Section => values; values may hold Refs.
     * @param RefResolver|null $resolver Null = a new one (one per slice).
     * @param DataItem[]|null  $entities Null = `DataRegistry::entities()`.
     */
    public function __construct( array $data = [], ?RefResolver $resolver = null, ?array $entities = null ) {
        foreach ( self::SECTIONS as $section ) {
            $this->data[ $section ] = is_array( $data[ $section ] ?? null ) ? $data[ $section ] : [];
        }
        $this->resolver = $resolver ?? new RefResolver();
        $this->entities = $entities ?? DataRegistry::entities();
    }

    /**
     * A scope stored by `to_array()`.
     *
     * @param array            $stored
     * @param RefResolver|null $resolver
     * @param DataItem[]|null  $entities
     */
    public static function from_array( array $stored, ?RefResolver $resolver = null, ?array $entities = null ): self {
        // Only the trigger holds refs. Elsewhere a value shaped like one stays plain data, so a stored
        // step output can never point the run at another entity.
        if ( isset( $stored['trigger'] ) ) {
            $stored['trigger'] = self::decode( $stored['trigger'] );
        }
        return new self( $stored, $resolver, $entities );
    }

    /** JSON-safe form: Refs become `{ "__ref": { type, id } }`; `from_array()` reads them back in the trigger only. */
    public function to_array(): array {
        return self::encode( $this->data );
    }

    /**
     * What a step gave later steps.
     *
     * @param string $step_id
     * @param array  $outputs
     */
    public function set_step_outputs( string $step_id, array $outputs ): void {
        $this->data['steps'][ $step_id ] = $outputs;
    }

    /**
     * Forgets steps' outputs, so a loop's next item doesn't read the last item's.
     *
     * @param string[] $step_ids
     */
    public function forget_step_outputs( array $step_ids ): void {
        $this->data['steps'] = array_diff_key( $this->data['steps'], array_flip( $step_ids ) );
    }

    /**
     * The items of the loops the step is in, outermost first, and the innermost's index; none outside loops.
     *
     * @param (Ref|null)[] $items
     * @param int          $index
     */
    public function set_loop( array $items, int $index ): void {
        $items       = array_values( $items );
        $this->loops = array_values( array_filter( $items, fn( $item ) => $item instanceof Ref ) );
        $this->loop  = $index > 0 && $items ? [
            'item'  => end( $items ),
            'index' => $index,
        ] : [];
    }

    /**
     * The item of every loop the step is in, outermost first.
     *
     * @return Ref[]
     */
    public function loop_items(): array {
        return $this->loops;
    }

    /** The innermost loop's item, or null outside loops. */
    public function loop_item(): ?Ref {
        return $this->loop['item'] ?? null;
    }

    /**
     * The data item ids the loops the step is in provide, so `order` inside a loop over orders is the item's.
     *
     * @return string[]
     */
    public function loop_provides(): array {
        $ids = [];
        foreach ( $this->loops as $item ) {
            $ids = array_merge( $ids, array_keys( $this->provided_by( $item ) ) );
        }
        return array_values( array_unique( $ids ) );
    }

    /**
     * Display text of step outputs that have their own (a coupon box), built when read, never stored.
     *
     * @param callable $display fn( string $step_id, string $key, array $outputs, bool $html ): ?string; null = none of its own.
     */
    public function set_output_display( callable $display ): void {
        $this->output_display = $display;
    }

    /**
     * The run's trigger.
     *
     * @param Trigger|null $trigger
     */
    public function set_trigger( ?Trigger $trigger ): void {
        $this->trigger = $trigger;
    }

    public function trigger(): ?Trigger {
        return $this->trigger;
    }

    /** The stored `trigger` section: refs and trigger-time facts. */
    public function trigger_data(): array {
        return $this->data['trigger'];
    }

    /**
     * Replaces the `trigger` section with one read again, in its stored form.
     *
     * @param array $stored
     */
    public function set_trigger_data( array $stored ): void {
        $this->data['trigger'] = self::decode( $stored );
    }

    /**
     * What rules may compare at the step running now.
     *
     * @param FieldSource $fields
     */
    public function set_fields( FieldSource $fields ): void {
        $this->fields = $fields;
    }

    /** The fields of `set_fields()`; outside a run, the data items and the trigger's facts. */
    public function fields(): FieldSource {
        return $this->fields ?? new FieldSource( $this->trigger );
    }

    /**
     * The run and the step running now, as `run.id`, `run.step` and `run.path`, and its key.
     *
     * @param int        $run_id
     * @param string     $step_id
     * @param string     $key
     * @param string     $path     The step's item position in the loops it is in, e.g. `3.1`; '' outside loops.
     * @param array|null $reopened The stored output of a row on its second try or replay; null on its first.
     */
    public function set_current_step( int $run_id, string $step_id, string $key, string $path, ?array $reopened = null ): void {
        $this->data['run']['id']   = $run_id;
        $this->data['run']['step'] = $step_id;
        $this->data['run']['path'] = $path;
        $this->key                 = $key;
        $this->reopened            = $reopened;
    }

    /**
     * @param bool $test
     */
    public function set_test( bool $test ): void {
        $this->test = $test;
    }

    /**
     * @param bool $transactional
     */
    public function set_transactional( bool $transactional ): void {
        $this->transactional = $transactional;
    }

    /**
     * @param int $workflow_id
     */
    public function set_workflow( int $workflow_id ): void {
        $this->workflow_id = $workflow_id;
    }

    /** The run's workflow; 0 outside a run. */
    public function workflow_id(): int {
        return $this->workflow_id;
    }

    /** The workflow sends transactional emails only: no consent check, no unsubscribe link. */
    public function is_transactional(): bool {
        return $this->transactional;
    }

    /** Whether this is a test run: what a step changes or sends must not happen. */
    public function is_test(): bool {
        return $this->test;
    }

    /** What the step's row held when this try began; null when this is its first try. */
    public function reopened(): ?array {
        return $this->reopened;
    }

    /** The key of the step running now (`StepKey`); '' outside a run. */
    public function step_key(): string {
        return $this->key;
    }

    /**
     * Typed value at a path: a field's value, a Ref for a relation, a plain value. Null when missing.
     *
     * @param string $path
     * @return mixed
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public function get( string $path ) {
        $found = $this->resolve( $path );
        if ( ! $found ) {
            return null;
        }
        return $found['field'] ? ( $found['field']['value'] )( $found['object'] ) : self::fact_value( DataRegistry::field( $path, $this->trigger ), $found['value'] );
    }

    /**
     * A plain value as rules, tags and the run detail read it: a date fact stored as a Unix time is its `Y-m-d` in store time.
     *
     * @param array|null $fact
     * @param mixed      $value
     * @return mixed
     */
    public static function fact_value( ?array $fact, $value ) {
        return is_int( $value ) && DataItem::TYPE_DATE === ( $fact['type'] ?? null ) ? wp_date( 'Y-m-d', $value ) : $value;
    }

    /**
     * The exact moment a date path holds: a field's `timestamp`, or a date fact stored as a Unix time; null when only a day is known.
     *
     * @param string $path
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public function moment( string $path ): ?int {
        $found = $this->resolve( $path );
        if ( ! $found ) {
            return null;
        }
        if ( $found['field'] ) {
            return $found['field']['timestamp'] ? ( $found['field']['timestamp'] )( $found['object'] ) : null;
        }
        return $this->fact_moment( $path, $found['value'] );
    }

    /**
     * The moment a date field stands for: its `timestamp`, else 00:00 store time on its date; null when it has none.
     *
     * @param string $path
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public function timestamp( string $path ): ?int {
        $found = $this->resolve( $path );
        $field = $found['field'] ?? null;
        if ( $field && $field['timestamp'] ) {
            return ( $field['timestamp'] )( $found['object'] );
        }
        $moment = $found && ! $field ? $this->fact_moment( $path, $found['value'] ) : null;
        if ( null !== $moment ) {
            return $moment;
        }
        if ( $field ) {
            $day = (string) ( $field['value'] )( $found['object'] );
        } elseif ( DataItem::TYPE_DATE === ( DataRegistry::field( $path, $this->trigger )['type'] ?? null ) && is_string( $found['value'] ?? null ) ) {
            // A date fact of the run's trigger: a plain `Y-m-d` it stored.
            $day = $found['value'];
        } else {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
        return $date ? $date->getTimestamp() : null;
    }

    /**
     * A custom field of the entity behind a meta field; '' when there's none.
     *
     * @param string $path
     * @param string $key
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public function meta( string $path, string $key ): string {
        $found = $this->resolve( $path );
        return empty( $found['field']['meta'] ) ? '' : (string) ( $found['field']['meta'] )( $found['object'], $key );
    }

    /**
     * The loaded entity a path points to, or null.
     *
     * @param string $path
     * @return object|null
     * @throws GoneEntity When the entity no longer exists.
     */
    public function entity( string $path ) {
        $value = $this->get( $path );
        return $value instanceof Ref ? $this->resolver->load( $value ) : null;
    }

    /**
     * A field's display text; a plain value as text.
     *
     * @param string $path
     * @param bool   $html Safe HTML instead of plain text.
     * @throws GoneEntity When an entity on the path no longer exists.
     */
    public function text( string $path, bool $html ): string {
        $output = $this->output_text( $path, $html );
        if ( null !== $output ) {
            return $output;
        }
        $found = $this->resolve( $path );
        if ( ! $found ) {
            return '';
        }
        if ( $found['field'] ) {
            return DataItem::display( $found['field'], $found['object'], $html );
        }
        $fact  = DataRegistry::field( $path, $this->trigger );
        $value = self::fact_value( $fact, $found['value'] );
        if ( DataItem::TYPE_ENUM === ( $fact['type'] ?? null ) || ( ( $fact['value_type'] ?? null ) instanceof Type && $fact['value_type']->is( Type::MONEY ) ) ) {
            return DataItem::display( [ 'value' => fn() => $value ] + $fact, null, $html );
        }
        $text = Template::to_text( $value );
        return $html ? esc_html( $text ) : $text;
    }

    /**
     * A step output's own display text (`steps.<id>.<key>`), or null when it has none.
     *
     * @param string $path
     * @param bool   $html
     */
    private function output_text( string $path, bool $html ): ?string {
        $segments = explode( '.', $path );
        if ( ! $this->output_display || 3 !== count( $segments ) || 'steps' !== $segments[0] ) {
            return null;
        }
        $outputs = $this->data['steps'][ $segments[1] ] ?? null;
        // A step that didn't run has no outputs, so its display text reads empty.
        if ( ! is_array( $outputs ) ) {
            return null;
        }
        $text = ( $this->output_display )( $segments[1], $segments[2], $outputs, $html );
        return null === $text ? null : (string) $text;
    }

    /**
     * A date fact of the run's trigger stored as a Unix time, else null.
     *
     * @param string $path
     * @param mixed  $value
     */
    private function fact_moment( string $path, $value ): ?int {
        return is_int( $value ) && DataItem::TYPE_DATE === ( DataRegistry::field( $path, $this->trigger )['type'] ?? null ) ? $value : null;
    }

    /**
     * The nearest enclosing loop whose item provides a data item, and the relation to follow from its item.
     *
     * @param string $id
     * @return array{item: Ref, relation: string}|null
     */
    private function from_loop( string $id ): ?array {
        foreach ( array_reverse( $this->loops ) as $item ) {
            $provided = $this->provided_by( $item );
            if ( isset( $provided[ $id ] ) ) {
                return [
                    'item'     => $item,
                    'relation' => $provided[ $id ],
                ];
            }
        }
        return null;
    }

    /**
     * @param Ref $item
     * @return string[] `DataRegistry::loop_provides()`
     */
    private function provided_by( Ref $item ): array {
        $this->provided[ $item->type() ] = $this->provided[ $item->type() ] ?? DataRegistry::loop_provides( $item->type(), $this->entities );
        return $this->provided[ $item->type() ];
    }

    /**
     * Walks a path; null when missing. An entity field comes back unread, with its object: text() may need only its display.
     *
     * @param string $path
     */
    private function resolve( string $path ): ?array {
        $segments = explode( '.', $path );
        $root     = $segments[0];
        $data     = SiteData::ID !== $root && self::LOOP !== $root && ! in_array( $root, self::SECTIONS, true );
        // Inside a loop, a data item its item provides is the item's, not the trigger's.
        $from_loop = $data ? $this->from_loop( $root ) : null;
        // Anything the trigger supplied reads without `trigger.`: `order.total` is `trigger.order.total`.
        if ( ! $from_loop && $data && array_key_exists( $root, $this->data['trigger'] ) ) {
            array_unshift( $segments, 'trigger' );
        }
        $root = array_shift( $segments );

        $value  = null;
        $entity = null;
        $object = null;
        if ( $from_loop ) {
            $value = $from_loop['item'];
            if ( '' !== $from_loop['relation'] ) {
                array_unshift( $segments, $from_loop['relation'] );
            }
        } elseif ( SiteData::ID === $root ) {
            $entity = $this->entities[ SiteData::ID ] ?? null;
        } elseif ( self::LOOP === $root ) {
            $value = $this->loop ? $this->loop : null;
        } elseif ( in_array( $root, self::SECTIONS, true ) ) {
            $value = $this->data[ $root ];
        }
        if ( ! $entity && null === $value ) {
            return null;
        }

        $last = count( $segments ) - 1;
        foreach ( $segments as $i => $segment ) {
            if ( $value instanceof Ref ) {
                $entity = $this->entities[ $value->type() ] ?? null;
                if ( ! $entity ) {
                    return null;
                }
                $object = $this->resolver->load( $value );
            }
            if ( $entity ) {
                $field = $entity->fields()[ $segment ] ?? null;
                if ( ! $field ) {
                    return null;
                }
                // Found even when its value is empty, so the field's display text still applies.
                if ( $i === $last ) {
                    return [
                        'value'  => null,
                        'field'  => $field,
                        'object' => $object,
                    ];
                }
                $value  = ( $field['value'] )( $object );
                $entity = null;
                continue;
            }
            if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
                return null;
            }
            $value = $value[ $segment ];
        }

        if ( null === $value ) {
            return null;
        }
        return [
            'value'  => $value,
            'field'  => null,
            'object' => null,
        ];
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function encode( $value ) {
        if ( $value instanceof Ref ) {
            return $value->to_json();
        }
        return is_array( $value ) ? array_map( [ self::class, 'encode' ], $value ) : $value;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function decode( $value ) {
        $ref = Ref::from_json( $value );
        if ( $ref ) {
            return $ref;
        }
        return is_array( $value ) ? array_map( [ self::class, 'decode' ], $value ) : $value;
    }
}
