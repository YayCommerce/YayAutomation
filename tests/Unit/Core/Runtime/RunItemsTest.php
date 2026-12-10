<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Runtime\RunPresenter;

/** A run's loop rows in run detail: their items, paged, nested loops inside them, and the item a running loop is on. */
final class RunItemsTest extends TestCase {

    /** @var array[] Every row of the run, as stored. */
    private $rows = [];

    /** Trigger → loop (order items) → body: note `n`, inner loop `inner` → body: note `deep`; after: `done`. */
    private const GRAPH = [
        'nodes' => [
            [
                'id'   => 't',
                'data' => [
                    'block'  => 'order_created',
                    'config' => [],
                ],
            ],
            [
                'id'   => 'loop',
                'data' => [
                    'block'  => 'for_each',
                    'config' => [ 'source' => 'order.items' ],
                ],
            ],
            [
                'id'       => 'n',
                'parentId' => 'loop',
                'data'     => [
                    'block'  => 'add_order_note',
                    'config' => [ 'note' => 'x' ],
                ],
            ],
            [
                'id'       => 'inner',
                'parentId' => 'loop',
                'data'     => [
                    'block'  => 'for_each',
                    'config' => [ 'source' => 'order.items' ],
                ],
            ],
            [
                'id'       => 'deep',
                'parentId' => 'inner',
                'data'     => [
                    'block'  => 'add_order_note',
                    'config' => [ 'note' => 'y' ],
                ],
            ],
            [
                'id'   => 'done',
                'data' => [
                    'block'  => 'add_order_note',
                    'config' => [ 'note' => 'z' ],
                ],
            ],
        ],
        'edges' => [],
    ];

    /**
     * @param string      $step_id
     * @param string|null $path
     * @param string      $status
     */
    private function add( string $step_id, ?string $path, string $status = 'completed' ): void {
        $this->rows[] = [
            'id'          => count( $this->rows ) + 1,
            'run_id'      => 19,
            'step_id'     => $step_id,
            'iteration'   => null === $path ? 0 : (int) substr( (string) strrchr( '.' . $path, '.' ), 1 ),
            'status'      => $status,
            'path'        => $path,
            'input'       => [],
            'output'      => [],
            'error'       => null,
            'handle'      => null,
            'attempt'     => 1,
            'started_at'  => '2026-10-12 08:03:04',
            'finished_at' => null,
        ];
    }

    /** `RunStepStore::item_page()` over `$this->rows`. */
    private function pages(): callable {
        return function ( array $body, string $prefix, int $page ): array {
            $paths = [];
            foreach ( $this->rows as $row ) {
                $path = (string) $row['path'];
                $deep = '' === $prefix ? false === strpos( $path, '.' ) : 0 === strpos( $path, $prefix . '.' ) && substr_count( $path, '.' ) === substr_count( $prefix, '.' ) + 1;
                if ( in_array( $row['step_id'], $body, true ) && null !== $row['path'] && $deep ) {
                    $paths[ $path ] = true;
                }
            }
            $all   = array_keys( $paths );
            $shown = array_map( 'strval', array_slice( $all, ( $page - 1 ) * RunPresenter::ITEMS_PER_PAGE, RunPresenter::ITEMS_PER_PAGE ) );
            return [
                'total' => count( $all ),
                'paths' => $shown,
                'rows'  => array_values( array_filter( $this->rows, fn( $row ) => in_array( $row['step_id'], $body, true ) && in_array( (string) $row['path'], $shown, true ) ) ),
            ];
        };
    }

    /**
     * @param string $status
     * @param array  $position
     */
    private function detail( string $status = 'completed', array $position = [] ): array {
        $run = [
            'id'            => 19,
            'workflow_id'   => 1,
            'version_id'    => 2,
            'trigger_id'    => 'order_created',
            'subject'       => 'order:0',
            'status'        => $status,
            'position'      => $position,
            'scope'         => [],
            'wait_until'    => null,
            'error'         => null,
            'parent_run_id' => 0,
            'root_run_id'   => 19,
            'depth'         => 0,
            'started_at'    => '2026-10-12 08:03:04',
            'finished_at'   => null,
        ];
        $top = array_values( array_filter( $this->rows, fn( $row ) => null === $row['path'] ) );
        return RunPresenter::detail( $run, $top, self::GRAPH, $this->pages() );
    }

    public function test_a_loop_row_lists_its_items_with_their_steps_and_a_loop_in_an_item_reads_its_own_by_page(): void {
        $this->add( 'loop', null );
        foreach ( [ '1', '2' ] as $item ) {
            $this->add( 'n', $item );
            $this->add( 'inner', $item );
            $this->add( 'deep', "$item.1" );
            $this->add( 'deep', "$item.2" );
        }
        $this->add( 'done', null );

        $steps = $this->detail()['steps'];
        $this->assertSame( [ 'loop', 'done' ], array_column( $steps, 'stepId' ), 'rows in a loop are not top-level rows' );
        $items = $steps[0]['items'];
        $this->assertSame( [ 2, 1, 1 ], [ $items['count'], $items['page'], $items['pages'] ] );
        $this->assertSame( [ 1, 2 ], array_column( $items['list'], 'index' ) );
        $this->assertSame( [ 'n', 'inner' ], array_column( $items['list'][1]['steps'], 'stepId' ) );
        $this->assertNull( $items['list'][1]['steps'][1]['items'], 'a loop in an item reads its items when shown' );
        $inner_row = array_values( array_filter( $this->rows, fn( $row ) => 'inner' === $row['step_id'] && '2' === $row['path'] ) )[0];
        $inner     = RunPresenter::items( [ 'position' => [] ], $inner_row, self::GRAPH, $this->pages(), 1 );
        $this->assertSame( [ '2.1', '2.2' ], array_column( $inner['list'], 'path' ) );
        $this->assertSame( [ 'deep' ], array_column( $inner['list'][0]['steps'], 'stepId' ) );
        $this->assertArrayNotHasKey( 'items', $steps[1], 'a step that is no loop has no items' );
    }

    public function test_45_items_come_20_a_page(): void {
        $this->add( 'loop', null );
        for ( $i = 1; $i <= 45; $i++ ) {
            $this->add( 'n', (string) $i );
        }
        $row = $this->rows[0];

        $first = $this->detail()['steps'][0]['items'];
        $this->assertSame( [ 45, 3 ], [ $first['count'], $first['pages'] ] );
        $this->assertSame( range( 1, 20 ), array_column( $first['list'], 'index' ) );

        $second = RunPresenter::items( [ 'position' => [] ], $row, self::GRAPH, $this->pages(), 2 );
        $this->assertSame( range( 21, 40 ), array_column( $second['list'], 'index' ) );
        $this->assertSame( 2, $second['page'] );
        $this->assertSame( range( 41, 45 ), array_column( RunPresenter::items( [ 'position' => [] ], $row, self::GRAPH, $this->pages(), 3 )['list'], 'index' ) );
    }

    public function test_a_running_loop_row_says_which_item_it_is_on(): void {
        $this->add( 'loop', null, 'running' );
        $this->add( 'n', '1' );
        $this->add( 'n', '2', 'waiting' );
        $position = [
            'frames' => [
                [
                    'step'  => 'loop',
                    'index' => 2,
                ],
            ],
        ];

        $this->assertSame( 2, $this->detail( 'waiting', $position )['steps'][0]['currentItem'] );
        $this->rows[0]['status'] = 'completed';
        $this->assertNull( $this->detail( 'completed' )['steps'][0]['currentItem'] );
    }

    public function test_rows_saved_before_loops_have_no_path_and_stay_top_level(): void {
        $this->add( 'n', null );
        $this->add( 'done', null );

        $this->assertSame( [ 'n', 'done' ], array_column( $this->detail()['steps'], 'stepId' ) );
    }
}
