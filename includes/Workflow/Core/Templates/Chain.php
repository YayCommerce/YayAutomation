<?php
namespace YayMatik\Workflow\Core\Templates;

use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepRegistry;

defined( 'ABSPATH' ) || exit;

/** Steps and emails the core templates share, as `TemplateBuilder` chain items. */
final class Chain {

    public const COUPON_LINE = '{{ steps.coupon.box }}';

    public const ITEM_LINES = [ '{{ cart.items }}', '{{ cart.restore_button }}' ];

    /**
     * A trigger with no settings, then the steps in one line.
     *
     * @param string $trigger
     * @param array  $steps
     */
    public static function line( string $trigger, array $steps ): array {
        return array_merge(
            [
                [
                    'id'   => 'trigger',
                    'step' => $trigger,
                ],
            ],
            $steps
        );
    }

    /**
     * @param string $id
     * @param int    $value
     * @param string $unit
     */
    public static function wait( string $id, int $value, string $unit ): array {
        return [
            'id'     => $id,
            'step'   => 'wait',
            'config' => [
                'delay' => [
                    'value' => $value,
                    'unit'  => $unit,
                ],
            ],
        ];
    }

    /**
     * A Send email step.
     *
     * @param string $id
     * @param array  $config
     */
    public static function email( string $id, array $config ): array {
        return [
            'id'     => $id,
            'step'   => 'send_email',
            'config' => $config,
        ];
    }

    /**
     * Generate coupon with its field defaults, then the overrides; read by the email below it as `steps.coupon`.
     *
     * @param array $overrides
     */
    public static function coupon( array $overrides ): array {
        $defaults = [];
        $step     = StepRegistry::get( 'generate_coupon' );
        foreach ( $step ? $step->fields() : [] as $field ) {
            if ( Field::NOTICE !== $field->type() ) {
                $defaults[ $field->key() ] = $field->to_array()['default'] ?? null;
            }
        }
        return [
            'id'     => 'coupon',
            'step'   => 'generate_coupon',
            'config' => array_merge( $defaults, $overrides ),
        ];
    }

    /**
     * A condition rule on a fixed value.
     *
     * @param string $field
     * @param string $operator
     * @param string $value
     */
    public static function rule( string $field, string $operator, string $value = '' ): array {
        return [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    /**
     * Send email to the customer: a guest or a new account may have no first name.
     *
     * @param string   $subject
     * @param string   $heading
     * @param string[] $lines
     */
    public static function customer_email( string $subject, string $heading, array $lines ): array {
        return [
            'to'      => '{{ customer.email }}',
            'subject' => $subject,
            'heading' => $heading,
            'message' => self::email_message(
                array_merge(
                    [ __( 'Hi {{ customer.first_name | default: "there" }},', 'yaymatik-automation-for-woocommerce' ) ],
                    $lines,
                    [ __( "See you soon,\n{{ site.name }}", 'yaymatik-automation-for-woocommerce' ) ]
                )
            ),
        ];
    }

    /**
     * A Send email message (HTML) from paragraphs of plain text: one `<p>` each, line breaks kept as `<br>`.
     *
     * @param string[] $paragraphs
     */
    public static function email_message( array $paragraphs ): string {
        // Not esc_html(): it escapes quotes too, which would break `default: "there"`. Merge tags stay as they are.
        return implode(
            "\n",
            array_map(
                fn( string $text ) => '<p>' . str_replace( "\n", "<br>\n", str_replace( [ '&', '<', '>' ], [ '&amp;', '&lt;', '&gt;' ], $text ) ) . '</p>',
                $paragraphs
            )
        );
    }
}
