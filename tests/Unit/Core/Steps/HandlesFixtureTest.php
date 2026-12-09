<?php
namespace YayMatik\Tests\Unit\Core\Steps;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Conditions\SwitchCases;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Paths out of a step for its settings, shared with the admin app (tests/fixtures/handles.json). */
final class HandlesFixtureTest extends TestCase {

    /** @return array[] */
    public function cases(): array {
        $cases = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/handles.json' ), true )['cases']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $sets  = [];
        foreach ( $cases as $case ) {
            $sets[ $case['name'] ] = [ $case['step'], $case['config'], $case['handles'] ];
        }
        return $sets;
    }

    /**
     * @dataProvider cases
     * @param string  $step_id
     * @param array   $config
     * @param array[] $handles
     */
    public function test_handles_for_settings( string $step_id, array $config, array $handles ): void {
        if ( 'ab_split' === $step_id && YAYMATIK_TEST_LITE ) {
            $this->markTestSkipped( 'A Pro step.' );
        }
        $steps    = [
            Criteria::ID    => fn() => new Criteria(),
            SwitchCases::ID => fn() => new SwitchCases(),
            'ab_split'      => fn() => new \YayMatik\Pro\Workflow\Conditions\AbSplit(),
        ];
        $step     = $steps[ $step_id ]();
        $expected = array_column( $handles, 'label', 'id' );
        $this->assertSame( $expected, $step->handles( $step->sanitize( $config ) ) );
    }
}
