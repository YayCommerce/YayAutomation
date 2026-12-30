<?php
namespace YayMatik\Tests\Unit\Mati;

use PHPUnit\Framework\TestCase;
use YayMatik\Mati\Client;
use YayMatik\Mati\Draft;

require_once dirname( __DIR__, 2 ) . '/Support/http-stubs.php';
require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Draft from a prompt: the catalog in the prompt, the draft checked as saving would, one repair, refusals kept. */
final class DraftTest extends TestCase {

    /** @var array[] Request bodies sent. */
    private $sent = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'], $GLOBALS['yaymatik_test_transients'] );
    }

    /**
     * The model answers each call with the next reply.
     *
     * @param array[] $replies
     */
    private function replies( array $replies ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$replies ) {
            $this->sent[] = json_decode( $args['body'], true );
            return [
                'response' => [
                    'code'    => 200,
                    'message' => '',
                ],
                'body'     => wp_json_encode( [ 'choices' => [ [ 'message' => [ 'content' => wp_json_encode( array_shift( $replies ) ) ] ] ] ] ),
            ];
        };
    }

    /**
     * @param array $note_config
     */
    private static function note_draft( array $note_config ): array {
        return [
            'possible' => true,
            'reason'   => 'Adds a note to each new order.',
            'name'     => 'Note new orders',
            'nodes'    => [
                [
                    'id'     => 'trigger',
                    'kind'   => 'trigger',
                    'block'  => 'order_created',
                    'config' => '{}',
                ],
                [
                    'id'     => 'note',
                    'kind'   => 'action',
                    'block'  => 'add_order_note',
                    'config' => wp_json_encode( $note_config ),
                ],
            ],
            'edges'    => [
                [
                    'id'           => 'e1',
                    'source'       => 'trigger',
                    'target'       => 'note',
                    'sourceHandle' => '',
                ],
            ],
        ];
    }

    private static function draft(): array {
        return Draft::run( new Client( 'groq', 'm', 'k' ), 'Add a note to every new order' );
    }

    public function test_a_valid_draft_comes_back_ready_for_the_editor(): void {
        $this->replies( [ self::note_draft( [ 'note' => 'Thanks!' ] ) ] );
        $draft = self::draft();

        $this->assertSame( [], $draft['issues'] );
        $this->assertSame( 'Note new orders', $draft['name'] );
        $this->assertSame( [ 'Thanks!' ], array_column( array_column( array_column( $draft['graph']['nodes'], 'data' ), 'config' ), 'note' ) );
        $this->assertSame( [ 0, 170 ], array_column( array_column( $draft['graph']['nodes'], 'position' ), 'y' ) );
        $this->assertArrayNotHasKey( 'sourceHandle', $draft['graph']['edges'][0] );
        $this->assertCount( 1, $this->sent );
    }

    public function test_the_prompt_carries_the_catalog_and_the_schema_lists_its_steps(): void {
        $this->replies( [ self::note_draft( [ 'note' => 'Thanks!' ] ) ] );
        self::draft();

        $this->assertStringContainsString( '- add_order_note [action', $this->sent[0]['messages'][0]['content'] );
        $this->assertContains( 'order_created', $this->sent[0]['response_format']['json_schema']['schema']['properties']['nodes']['items']['properties']['block']['enum'] );
    }

    public function test_issues_go_back_once_for_a_repair(): void {
        $this->replies( [ self::note_draft( [] ), self::note_draft( [ 'note' => 'Fixed' ] ) ] );
        $draft = self::draft();

        $this->assertCount( 2, $this->sent );
        $this->assertSame( [ 'user', 'assistant', 'user' ], array_column( array_slice( $this->sent[1]['messages'], 1 ), 'role' ) );
        $this->assertStringContainsString( 'node note', $this->sent[1]['messages'][3]['content'] );
        $this->assertSame( [], $draft['issues'] );
    }

    public function test_issues_left_after_the_repair_are_returned(): void {
        $this->replies( [ self::note_draft( [] ), self::note_draft( [] ) ] );
        $this->assertNotEmpty( self::draft()['issues'] );
    }

    public function test_a_repair_that_gives_up_keeps_the_first_draft(): void {
        $refusal = [
            'possible' => false,
            'reason'   => 'Cannot.',
        ];
        $this->replies( [ self::note_draft( [] ), $refusal ] );
        $draft = self::draft();

        $this->assertTrue( $draft['possible'] );
        $this->assertSame( 'Note new orders', $draft['name'] );
        $this->assertNotEmpty( $draft['issues'] );
    }

    public function test_config_sent_as_an_object_is_kept(): void {
        $reply                       = self::note_draft( [] );
        $reply['nodes'][1]['config'] = [ 'note' => 'As an object' ];
        $reply['nodes'][]            = 'not a node';
        $this->replies( [ $reply ] );

        $this->assertSame( [], self::draft()['issues'] );
    }

    public function test_a_request_the_catalog_cannot_meet_is_refused_without_a_repair(): void {
        $this->replies(
            [
                [
                    'possible' => false,
                    'reason'   => 'YayMatik has no step that prints labels.',
                    'name'     => '',
                    'nodes'    => [],
                    'edges'    => [],
                ],
            ]
        );
        $this->assertSame(
            [
                'possible' => false,
                'reason'   => 'YayMatik has no step that prints labels.',
            ],
            self::draft()
        );
        $this->assertCount( 1, $this->sent );
    }
}
