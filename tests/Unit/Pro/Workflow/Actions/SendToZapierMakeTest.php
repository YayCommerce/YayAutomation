<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendToZapierMake;
use YayMatik\Tests\Support\FakeValues;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** A POST of all trigger data to one URL, kept sealed in the version row and hidden in run history. */
final class SendToZapierMakeTest extends TestCase {

    private const URL = 'https://hooks.zapier.com/hooks/catch/123/abcxyz9/';

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    public function test_it_posts_all_trigger_data_as_json(): void {
        $step    = new SendToZapierMake();
        $request = $step->request( new FakeValues( [] ), null, $step->sanitize( [ 'url' => self::URL ] ) );
        $this->assertSame( [ 'POST', self::URL, [ 'Content-Type' => 'application/json' ], '{}', [], true ], $request );
    }

    public function test_it_needs_a_whole_url(): void {
        $step = new SendToZapierMake();
        $this->assertTrue( $step->validate( $step->sanitize( [ 'url' => self::URL ] ) ) );
        $this->assertSame( 'url', $step->validate( $step->sanitize( [] ) )->get_error_data()['field'] );
        $this->assertSame( 'url', $step->validate( $step->sanitize( [ 'url' => 'hooks.zapier.com/x' ] ) )->get_error_data()['field'] );
        $this->assertSame( 'url', $step->validate( $step->sanitize( [ 'url' => 'https://{{ order.number }}.example/x' ] ) )->get_error_data()['field'] );
        $this->assertSame( 'url', $step->validate( $step->sanitize( [ 'url' => self::URL . '{{ order.number }}' ] ) )->get_error_data()['field'] );
    }

    public function test_the_url_is_sealed_in_storage_and_opened_by_sanitize(): void {
        $step = new SendToZapierMake();

        $graph  = [
            'nodes' => [
                [
                    'id'   => 'a',
                    'data' => [
                        'block'  => SendToZapierMake::ID,
                        'config' => [ 'url' => self::URL ],
                    ],
                ],
            ],
            'edges' => [],
        ];
        $sealed = GraphSchema::sealed( $graph );
        $stored = $sealed['nodes'][0]['data']['config']['url'];
        $this->assertStringNotContainsString( 'abcxyz9', (string) wp_json_encode( $sealed ) );
        $this->assertSame( $sealed, GraphSchema::sealed( $sealed ), 'a sealed value is not sealed again' );
        $this->assertSame( self::URL, $step->sanitize( [ 'url' => $stored ] )['url'] );
        $this->assertSame( '', $step->sanitize( [ 'url' => 'sealed:broken' ] )['url'] );
    }

    public function test_run_history_hides_the_url_after_its_host(): void {
        $GLOBALS['yaymatik_http'] = fn() => [
            'response' => [
                'code'    => 200,
                'message' => 'OK',
            ],
            'body'     => '{"status":"success"}',
        ];

        $step   = new SendToZapierMake();
        $result = $step->run( new Scope( [], null, [] ), $step->sanitize( [ 'url' => self::URL ] ) );
        $detail = (string) wp_json_encode( $result->detail() );
        $this->assertStringNotContainsString( 'abcxyz9', $detail );
        $this->assertStringContainsString( 'POST hooks.zapier.com/•••• xyz9', $result->detail()['line'] );

        $result = $step->run( new Scope( [], null, [] ), $step->sanitize( [ 'url' => 'https://key:s3cret@hook.eu1.make.com/abcdefgh' ] ) );
        $this->assertStringNotContainsString( 's3cret', (string) wp_json_encode( $result->detail() ) );
    }
}
