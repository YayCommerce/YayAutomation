<?php
namespace YayMatik\Tests\Unit\Core\Query;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\OrderEntity;
use YayMatik\Workflow\Core\Query\QuerySource;
use YayMatik\Workflow\Core\Query\Runner;
use YayMatik\Workflow\DataItems\OrderData;

/** A query read a page at a time by id. */
final class QuerySourceTest extends TestCase {

    private function source( array $ids, array &$seen ): QuerySource {
        $runner = new class( $ids, $seen ) implements Runner {
            /** @var string[] */
            private $ids;
            /** @var array */
            private $seen;

            public function __construct( array $ids, array &$seen ) {
                $this->ids  = $ids;
                $this->seen =& $seen;
            }

            public function col( string $sql, array $params ): array {
                $this->seen[] = [ $sql, $params ];
                $cursor       = null;
                if ( false !== strpos( $sql, ' < %d' ) ) {
                    $cursor = $params[ count( $params ) - 2 ];
                }
                $limit = (int) end( $params );
                $rows  = array_values( array_filter( $this->ids, fn( $id ) => null === $cursor || (int) $id < $cursor ) );
                return array_slice( $rows, 0, $limit );
            }

            public function value( string $sql, array $params ) {
                return null;
            }
        };
        $fields = ( new OrderData() )->fields();
        $entity = new OrderEntity( true, [ 'orders' => 'o' ] + array_fill_keys( [ 'addresses', 'operational', 'meta', 'posts', 'postmeta' ], 'x' ), [ 'wc-processing' ], 'USD', fn() => false );
        return new QuerySource( $entity, new Compiler( $entity, fn( string $key ) => $fields[ substr( $key, 6 ) ] ?? null, new \DateTimeZone( 'UTC' ) ), $runner, [ 'sort' => 'desc' ] );
    }

    public function test_pages_follow_the_last_id_and_end_with_no_cursor(): void {
        $seen   = [];
        $source = $this->source( [ '9', '8', '7', '5', '4' ], $seen );
        $first  = $source->page( null, 2 );
        $this->assertSame( [ 'order:9', 'order:8' ], array_map( fn( $ref ) => $ref->key(), $first['items'] ) );
        $this->assertSame( '8', $first['cursor'] );
        $second = $source->page( $first['cursor'], 2 );
        $this->assertSame( [ 'order:7', 'order:5' ], array_map( fn( $ref ) => $ref->key(), $second['items'] ) );
        $this->assertSame( '5', $second['cursor'] );
        $third = $source->page( $second['cursor'], 2 );
        $this->assertSame( [ 'order:4' ], array_map( fn( $ref ) => $ref->key(), $third['items'] ) );
        $this->assertNull( $third['cursor'] );
        // One more than the page is asked for, to know whether another follows.
        $this->assertSame( 3, end( $seen[0][1] ) );
    }

    public function test_a_page_of_exactly_the_size_has_no_cursor(): void {
        $seen = [];
        $page = $this->source( [ '3', '2' ], $seen )->page( null, 2 );
        $this->assertCount( 2, $page['items'] );
        $this->assertNull( $page['cursor'] );
    }

    public function test_a_row_deleted_between_pages_skips_nothing_and_repeats_nothing(): void {
        $seen   = [];
        $first  = $this->source( [ '9', '8', '7', '6' ], $seen )->page( null, 2 );
        $later  = $this->source( [ '9', '7', '6' ], $seen )->page( $first['cursor'], 2 );
        $this->assertSame( [ 'order:7', 'order:6' ], array_map( fn( $ref ) => $ref->key(), $later['items'] ) );
    }

    public function test_an_empty_list_is_one_empty_page(): void {
        $seen = [];
        $page = $this->source( [], $seen )->page( null, 50 );
        $this->assertSame( [], $page['items'] );
        $this->assertNull( $page['cursor'] );
    }
}
