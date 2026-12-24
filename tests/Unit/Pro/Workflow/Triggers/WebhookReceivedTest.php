<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;

/** The learned fields are the trigger's facts, and a test run sends their samples. */
final class WebhookReceivedTest extends TestCase {

    public function test_learned_fields_are_facts_and_the_test_body(): void {
        $trigger = ( new WebhookReceived() )->configured(
            [
                'fields' => [
                    [
                        'key'    => 'customer.email',
                        'type'   => 'email',
                        'sample' => 'mia@example.com',
                    ],
                    [
                        'key'    => 'points',
                        'type'   => 'number',
                        'sample' => '250',
                    ],
                ],
            ]
        );
        $this->assertSame( [ 'customer.email', 'points' ], array_keys( $trigger->facts() ) );
        $this->assertSame( [], ( new WebhookReceived() )->facts() );
        $args = $trigger->test_args( 0 );
        $this->assertSame(
            [
                'customer' => [ 'email' => 'mia@example.com' ],
                'points'   => 250,
            ],
            $trigger->refs( $args )
        );
        $this->assertSame( 'hook:test', $trigger->subject( $args ) );
    }
}
