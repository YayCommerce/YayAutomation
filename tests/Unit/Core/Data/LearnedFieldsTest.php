<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\LearnedFields;

/** Fields learned from a test call: flattening, types, what a tag can't read, and the body rebuilt for a test run. */
final class LearnedFieldsTest extends TestCase {

    public function test_nested_keys_flatten_with_dots_and_lists_by_their_first_item(): void {
        $fields = LearnedFields::of(
            [
                'event'    => 'points.redeemed',
                'customer' => [
                    'email' => 'mia@example.com',
                    'vip'   => true,
                ],
                'points'   => 250,
                'items'    => [
                    [ 'sku' => 'A1' ],
                    [ 'sku' => 'B2' ],
                ],
                'tags'     => [ 'new', 'vip' ],
                'bad key'  => 'skipped',
                'note'     => null,
            ]
        );
        $this->assertSame(
            [
                [ 'event', 'text', 'points.redeemed' ],
                [ 'customer.email', 'email', 'mia@example.com' ],
                [ 'customer.vip', 'boolean', 'true' ],
                [ 'points', 'number', '250' ],
                [ 'items.0.sku', 'text', 'A1' ],
                [ 'tags.0', 'text', 'new' ],
                [ 'note', 'text', '' ],
            ],
            array_map( fn( array $field ) => [ $field['key'], $field['type'], $field['sample'] ], $fields )
        );
    }

    public function test_stops_at_the_most_fields_and_the_deepest_level(): void {
        $wide = [];
        for ( $i = 0; $i < 80; $i++ ) {
            $wide[ "k{$i}" ] = $i;
        }
        $this->assertCount( 50, LearnedFields::of( $wide ) );
        $deep = [
            'a' => [
                'b' => [
                    'c' => [
                        'd' => [
                            'e' => 1,
                            'f' => [ 'g' => 2 ],
                        ],
                    ],
                ],
            ],
        ];
        $this->assertSame( [ 'a.b.c.d.e' ], array_column( LearnedFields::of( $deep ), 'key' ) );
    }

    public function test_sanitize_keeps_valid_fields_once(): void {
        $fields = LearnedFields::sanitize(
            [
                [
                    'key'    => 'customer.email',
                    'type'   => 'email',
                    'sample' => 'a@b.co',
                ],
                [
                    'key'  => 'customer.email',
                    'type' => 'text',
                ],
                [
                    'key'  => 'has space',
                    'type' => 'text',
                ],
                [
                    'key'  => 'points',
                    'type' => 'weird',
                ],
                'junk',
            ]
        );
        $this->assertSame( [ 'customer.email', 'points' ], array_column( $fields, 'key' ) );
        $this->assertSame( 'text', $fields[1]['type'] );
    }

    public function test_facts_are_typed_and_the_body_nests_again(): void {
        $fields = LearnedFields::of(
            [
                'customer' => [ 'email' => 'mia@example.com' ],
                'points'   => 250,
                'vip'      => false,
            ]
        );
        $facts  = LearnedFields::facts( $fields );
        $this->assertSame( DataItem::TYPE_STRING, $facts['customer.email']['type'] );
        $this->assertSame( DataItem::TYPE_NUMBER, $facts['points']['type'] );
        $this->assertSame( DataItem::TYPE_BOOLEAN, $facts['vip']['type'] );
        $this->assertSame( 'customer.email', $facts['customer.email']['label'] );
        $this->assertSame(
            [
                'customer' => [ 'email' => 'mia@example.com' ],
                'points'   => 250,
                'vip'      => false,
            ],
            LearnedFields::body( $fields )
        );
    }

    public function test_clean_drops_every_ref_shape(): void {
        $this->assertSame(
            [
                'a' => [ 'b' => 1 ],
                'c' => [],
            ],
            LearnedFields::clean(
                [
                    '__ref' => [
                        'type' => 'customer',
                        'id'   => 1,
                    ],
                    'a'     => [ 'b' => 1 ],
                    'c'     => [
                        '__ref' => [
                            'type' => 'order',
                            'id'   => 2,
                        ],
                    ],
                ]
            )
        );
    }
}
