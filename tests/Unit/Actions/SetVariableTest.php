<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Actions\SetVariable;

/** Set variable's samples for previews of later steps. */
final class SetVariableTest extends TestCase {

    public function test_a_value_without_variables_is_its_own_sample(): void {
        $step   = new SetVariable();
        $sample = fn( string $type, string $value ) => $step->sample_outputs(
            $step->sanitize(
                [
                    'name'  => 'Fee',
                    'type'  => $type,
                    'value' => $value,
                ]
            )
        );

        $this->assertSame( [ 'value' => 12.5 ], $sample( 'money', '12.5' ) );
        $this->assertSame( [ 'value' => 'Gold' ], $sample( 'text', 'Gold' ) );
        $this->assertSame( [], $sample( 'text', 'Hi {{ order.number }}' ), 'read at run time' );
        $this->assertSame( [], $sample( 'number', 'ten' ) );
    }
}
