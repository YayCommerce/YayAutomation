<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeValues;
use YayMatik\Workflow\Core\Data\Filters;
use YayMatik\Workflow\Core\Data\Template;

/** Merge tags `{{ path | filter: arg }}`: paths, filters, escaping, malformed tags. */
final class TemplateTest extends TestCase {

    /** @var Template */
    private $template;

    protected function setUp(): void {
        $filters        = new Filters(
            fn( int $timestamp, string $format ) => gmdate( '' !== $format ? $format : 'Y-m-d', $timestamp ),
            fn( float $amount, string $currency ) => trim( ( '' !== $currency ? $currency : 'USD' ) . ' ' . number_format( $amount, 2 ) ),
            new \DateTimeZone( 'UTC' )
        );
        $this->template = new Template( $filters );
    }

    /** @return array[] Cases shared with the admin app's parser (tests/fixtures/template-cases.json). */
    public function shared_cases(): array {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
        $cases = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/template-cases.json' ), true )['cases'];
        $sets  = [];
        foreach ( $cases as $case ) {
            if ( isset( $sets[ $case['text'] ] ) ) {
                throw new \LogicException( 'Two template cases with the same text: ' . $case['text'] );
            }
            $sets[ $case['text'] ] = [ $case['text'], $case['errors'], $case['paths'] ];
        }
        return $sets;
    }

    /**
     * @dataProvider shared_cases
     * @param string   $text   Template text.
     * @param string[] $errors Expected `errors()`.
     * @param string[] $paths  Expected `paths()`.
     */
    public function test_shared_cases( string $text, array $errors, array $paths ): void {
        $this->assertSame( $errors, $this->template->errors( $text ) );
        $this->assertSame( $paths, $this->template->paths( $text ) );
    }

    public function test_a_value_made_of_one_tag_gives_that_tag(): void {
        $this->assertSame( 'order.total', Template::sole_tag( ' {{ order.total }} ' )['path'] );
        $this->assertSame( 'money', Template::sole_tag( '{{ order.total | money }}' )['filters'][0]['name'] );
        $this->assertNull( Template::sole_tag( 'Total {{ order.total }}' ) );
        $this->assertNull( Template::sole_tag( '{{ order.total }}{{ order.number }}' ) );
        $this->assertNull( Template::sole_tag( '{{ nope }}' ) );
        $this->assertNull( Template::sole_tag( '12' ) );
    }

    public function test_a_quoted_argument_keeps_its_no_break_space_and_html(): void {
        $values = new FakeValues( [], [] );

        $this->assertSame( 'Mr&nbsp;<b>X</b>', $this->template->render( '{{ customer.first_name | default: "Mr&nbsp;<b>X</b>" }}', $values ) );
    }

    public function test_tags_render_their_display_text(): void {
        $values = new FakeValues(
            [ 'order.number' => '12' ],
            [
                'order.total' => [
                    'text' => '$42.00',
                    'html' => '<span class="amount">$42.00</span>',
                ],
            ]
        );
        $this->assertSame( 'Order 12: $42.00', $this->template->render( 'Order {{ order.number }}: {{order.total}}', $values ) );
        // Display text is already safe HTML: not escaped again. The text around it is.
        $this->assertSame(
            'A &amp; B <span class="amount">$42.00</span>',
            $this->template->render( 'A & B {{ order.total }}', $values, true )
        );
    }

    public function test_literal_html_is_escaped_but_display_html_is_not(): void {
        $values = new FakeValues(
            [],
            [
                'order.items' => [
                    'text' => 'Mug x 1',
                    'html' => '<table><tr><td>Mug</td></tr></table>',
                ],
            ]
        );
        // `<b>` typed in the template is text: escaped. The field's own display HTML stays as it is.
        $this->assertSame(
            '&lt;b&gt;Items&lt;/b&gt; <table><tr><td>Mug</td></tr></table>',
            $this->template->render( '<b>Items</b> {{ order.items }}', $values, true )
        );
        $this->assertSame( '<b>Items</b> Mug x 1', $this->template->render( '<b>Items</b> {{ order.items }}', $values ) );
    }

    public function test_path_segments_after_the_first_take_any_step_id(): void {
        $values = new FakeValues(
            [
                'steps.Email1.code' => 'A',
                'steps.1abc.code'   => 'B',
            ]
        );
        $this->assertSame( 'A B', $this->template->render( '{{ steps.Email1.code }} {{ steps.1abc.code }}', $values ) );
        $this->assertSame( [ 'steps.Email1.code', 'steps.1abc.code' ], $this->template->paths( '{{ steps.Email1.code }} {{ steps.1abc.code }}' ) );
        // The first segment is a data item: lowercase only.
        $this->assertSame( [], $this->template->paths( '{{ Steps.Email1.code }} {{ 1steps.a }}' ) );
    }

    public function test_braces_around_tags_stay_as_text(): void {
        $values = new FakeValues( [ 'order.number' => '12' ] );
        $this->assertSame(
            '{12} {{12}} a {{ b } 12 d } 1212 {{ e',
            $this->template->render( "{{{ order.number }}} {{{{order.number}}}} a {{ b } {{   order.number\n}} d } {{order.number}}{{ order.number }} {{ e", $values )
        );
    }

    public function test_paths_of_tags_in_order_without_duplicates(): void {
        $text = 'Order {{ order.number }} for {{customer.email}} ({{ order.number }}), {{ order }} {{ Order.Total }}';
        $this->assertSame( [ 'order.number', 'customer.email' ], $this->template->paths( $text ) );
    }

    public function test_deep_paths_and_step_ids(): void {
        $values = new FakeValues(
            [
                'order.customer.first_name' => 'Ana',
                'steps.action-k2x9.code'    => 'YAY-7K2P',
            ]
        );
        $this->assertSame(
            'Hi Ana, use YAY-7K2P',
            $this->template->render( 'Hi {{ order.customer.first_name }}, use {{ steps.action-k2x9.code }}', $values )
        );
        $this->assertSame( [ 'order.customer.first_name', 'steps.action-k2x9.code' ], $this->template->paths( '{{ order.customer.first_name }} {{ steps.action-k2x9.code }}' ) );
    }

    public function test_missing_value_prints_empty(): void {
        $this->assertSame( 'Hi !', $this->template->render( 'Hi {{ customer.first_name }}!', new FakeValues( [] ) ) );
        $this->assertSame( 'Hi !', $this->template->render( 'Hi {{ customer.first_name | upper }}!', new FakeValues( [] ) ) );
    }

    public function test_default_filter(): void {
        $template = '{{ customer.first_name | default: "there" }}';
        $this->assertSame( 'there', $this->template->render( $template, new FakeValues( [] ) ) );
        $this->assertSame( 'there', $this->template->render( $template, new FakeValues( [ 'customer.first_name' => '  ' ] ) ) );
        $this->assertSame( 'Ana', $this->template->render( $template, new FakeValues( [ 'customer.first_name' => 'Ana' ] ) ) );
    }

    public function test_filters_chain_and_take_args(): void {
        $values = new FakeValues(
            [
                'customer.first_name' => 'ana',
                'order.created'       => '2026-10-09 15:30:00',
                'order.total'         => 42,
                'coupon.value'        => [
                    'amount'   => 10,
                    'currency' => 'EUR',
                ],
                'order.skus'          => [ 'A1', '', 'B2' ],
            ]
        );
        $this->assertSame( 'ANA', $this->template->render( '{{ customer.first_name | upper }}', $values ) );
        $this->assertSame( 'ana', $this->template->render( '{{ customer.first_name | upper | lower }}', $values ) );
        $this->assertSame( 'Oct 9', $this->template->render( '{{ order.created | date: "M j" }}', $values ) );
        $this->assertSame( '2026-10-09', $this->template->render( '{{ order.created | date }}', $values ) );
        $this->assertSame( 'USD 42.00', $this->template->render( '{{ order.total | money }}', $values ) );
        $this->assertSame( 'EUR 10.00', $this->template->render( '{{ coupon.value | money }}', $values ) );
        $this->assertSame( 'A1 / B2', $this->template->render( "{{ order.skus | join: ' / ' }}", $values ) );
        $display = new FakeValues(
            [],
            [
                'order.skus' => [
                    'text' => 'A1, B2',
                    'html' => 'A1, B2',
                ],
            ]
        );
        $this->assertSame( 'A1, B2', $this->template->render( '{{ order.skus }}', $display ) );
    }

    public function test_filter_output_is_escaped_in_html(): void {
        $values = new FakeValues( [ 'customer.first_name' => '<b>ana</b>' ] );
        $this->assertSame( '&lt;B&gt;ANA&lt;/B&gt;', $this->template->render( '{{ customer.first_name | upper }}', $values, true ) );
    }

    public function test_filters_never_fail_on_input_they_cannot_use(): void {
        $values = new FakeValues( [ 'order.total' => 42 ] );
        $this->assertSame( '42', $this->template->render( '{{ order.total | upper }}', $values ) );
        $this->assertSame( '42', $this->template->render( '{{ order.total | nope }}', $values ) );
        $this->assertSame( 'soon', $this->template->render( '{{ order.note | date }}', new FakeValues( [ 'order.note' => 'soon' ] ) ) );
    }

    public function test_malformed_tags_stay_as_written_and_are_reported(): void {
        $values = new FakeValues( [ 'order.number' => '12' ] );
        $this->assertSame( 'x {{ order. }} y', $this->template->render( 'x {{ order. }} y', $values ) );
        $this->assertSame( '{{ order.number | default: "open }}', $this->template->render( '{{ order.number | default: "open }}', $values ) );
        $this->assertSame( '{{ order.number | 2up }}', $this->template->render( '{{ order.number | 2up }}', $values ) );

        $errors = $this->template->errors( '{{ order. }} {{ order.number | shout }} {{ order.number | default: oops }} {{ order.number }}' );
        $this->assertCount( 3, $errors );
        $this->assertStringContainsString( '{{ order. }}', $errors[0] );
        $this->assertStringContainsString( 'shout', $errors[1] );
        $this->assertStringContainsString( 'oops', $errors[2] );
        $this->assertSame( [], $this->template->errors( 'Hi {{ customer.first_name | default: "there" }}' ) );
    }

    public function test_parse_keeps_text_and_tags_in_order(): void {
        $tokens = $this->template->parse( 'Hi {{ customer.first_name | default: "there", 2 }}!' );
        $this->assertSame( [ 'text', 'tag', 'text' ], array_column( $tokens, 'type' ) );
        $this->assertSame( 'customer.first_name', $tokens[1]['path'] );
        $this->assertSame(
            [
                [
                    'name' => 'default',
                    'args' => [ 'there', 2 ],
                ],
            ],
            $tokens[1]['filters']
        );
    }

    public function test_fill_reads_placeholders_by_name_and_never_parses_a_value_again(): void {
        $values = [
            'step'      => 'Note {{ step }}',
            'config.to' => 'a@x.com',
        ];
        $this->assertSame(
            'Note {{ step }} to a@x.com, {{ config.to | upper }} {{ x.y }}',
            $this->template->fill( '{{ step }} to {{config.to}}, {{ config.to | upper }} {{ x.y }}', $values )
        );
        $this->assertSame( [ 'step', 'config.to', 'config.to | upper' ], $this->template->placeholders( '{{ step }} {{config.to}} {{ config.to | upper }}' ) );
    }

    public function test_escaped_quotes_and_separators_inside_args(): void {
        $values = new FakeValues( [ 'order.skus' => [ 'A', 'B' ] ] );
        $this->assertSame( 'A | B', $this->template->render( '{{ order.skus | join: " | " }}', $values ) );
        $this->assertSame( 'A,"B', $this->template->render( '{{ order.skus | join: ",\"" }}', $values ) );
    }
}
