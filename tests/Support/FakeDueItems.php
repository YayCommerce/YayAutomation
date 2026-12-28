<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Register\Extensions;

/** A plugin's due dates in memory, and the due-date trigger `acme_reward_expires` that lists and finds them. */
final class FakeDueItems {

    public const TRIGGER = 'acme_reward_expires';

    /** @var array[] Item id => [ 'due' => string, 'user_id' => int, 'year' => ?int ]; listed in (due, id) order, ids compared as numbers. */
    public $items = [];

    /** @var array[] The ranges `list` was called with. */
    public $lists = [];

    /** @var string[] The ids `find` was called with. */
    public $finds = [];

    /** @var \Throwable|null Thrown by `list`. */
    public $list_throws = null;

    /** @var \Throwable|null Thrown by `find`. */
    public $find_throws = null;

    /** @var callable|null fn( array $range ) replacing `list`'s answer. */
    public $list = null;

    /** @var callable|null fn( string $id ) replacing `find`'s answer. */
    public $find = null;

    /**
     * Declares the trigger.
     *
     * @param string $type
     * @param array  $due  Added to `due`, e.g. `when`.
     */
    public function trigger( string $type = 'date', array $due = [] ): ExtensionTrigger {
        $module = Extensions::collect(
            [],
            function ( $registrar ) use ( $type, $due ) {
                $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme Rewards',
                    ]
                )->trigger(
                    self::TRIGGER,
                    [
                        'label'       => 'Reward expires',
                        'description' => 'Starts before, on or after a reward expires.',
                        'provides'    => [ 'customer' ],
                        'facts'       => [
                            'points' => [
                                'label' => 'Points',
                                'type'  => 'number',
                            ],
                        ],
                        'due'         => $due + [
                            'label' => 'Reward expiry',
                            'type'  => $type,
                            'list'  => [ $this, 'list' ],
                            'find'  => [ $this, 'find' ],
                        ],
                    ]
                );
            }
        )[0];
        return $module->triggers()[0];
    }

    /**
     * @param array $range
     * @return mixed What a plugin's `list` may return, also a wrong type.
     */
    public function list( array $range ) {
        $this->lists[] = $range;
        if ( $this->list_throws ) {
            throw $this->list_throws;
        }
        if ( $this->list ) {
            return ( $this->list )( $range );
        }
        $items = [];
        foreach ( $this->items as $id => $item ) {
            $date    = strlen( $item['due'] ) > 10;
            $inside  = $date ? $item['due'] >= $range['from_utc'] && $item['due'] < $range['to_utc'] : $item['due'] >= $range['from'] && $item['due'] <= $range['to'];
            $is_next = null === $range['after'] || $item['due'] > $range['after']['due'] || ( $item['due'] === $range['after']['due'] && (int) $id > (int) $range['after']['id'] );
            if ( $inside && $is_next ) {
                $items[] = $this->item( (string) $id );
            }
        }
        usort( $items, fn( array $a, array $b ) => [ $a['due'], (int) $a['id'] ] <=> [ $b['due'], (int) $b['id'] ] );
        return array_slice( $items, 0, $range['limit'] );
    }

    /**
     * @param string $id
     * @return mixed What a plugin's `find` may return, also a wrong type.
     */
    public function find( string $id ) {
        $this->finds[] = $id;
        if ( $this->find_throws ) {
            throw $this->find_throws;
        }
        if ( $this->find ) {
            return ( $this->find )( $id );
        }
        if ( ! isset( $this->items[ $id ] ) ) {
            return null;
        }
        $item = $this->item( $id );
        unset( $item['id'] );
        return $item;
    }

    /**
     * @param string $id
     */
    private function item( string $id ): array {
        return [
            'id'      => $id,
            'due'     => $this->items[ $id ]['due'],
            'payload' => [
                'user_id' => $this->items[ $id ]['user_id'] ?? 5,
                'points'  => $this->items[ $id ]['points'] ?? 100,
            ],
        ] + array_intersect_key( $this->items[ $id ], [ 'year' => true ] );
    }
}
