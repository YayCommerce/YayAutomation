<?php
/**
 * YayMagic's YayMatik extension: declarations only; the adapter does the work.
 *
 * @package YayMagic
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- another plugin: its own text domain.

/** Registers YayMagic's module on `yaymatik_register`. */
final class YayMagic_YayMatik {

    /** @var YayMagic_YayMatik_Fake_Adapter */
    private $adapter;

    /**
     * @param YayMagic_YayMatik_Fake_Adapter $adapter
     */
    public function __construct( $adapter ) {
        $this->adapter = $adapter;
    }

    /**
     * @param \YayMatik\Extension\Registrar $registrar
     */
    public function register( $registrar ) {
        $module = $registrar->module(
            [
                'id'           => 'yaymagic',
                'label'        => 'YayMagic',
                'description'  => __( 'Emails designed in YayMagic, on any trigger with a customer.', 'yaymagic' ),
                'logo'         => plugins_url( 'logo.svg', __FILE__ ),
                'requires_api' => '1.1',
            ]
        );
        if ( ! $module->ok() ) {
            return;
        }

        $module->action(
            'yaymagic_send_email',
            [
                'label'       => __( 'Send email designed in YayMagic', 'yaymagic' ),
                'description' => __( 'Sends the customer an email designed in YayMagic.', 'yaymagic' ),
                'category'    => 'email',
                'settings'    => [
                    'subject'   => [
                        'type'      => 'text',
                        'label'     => __( 'Subject', 'yaymagic' ),
                        'variables' => true,
                        'required'  => true,
                    ],
                    'design_id' => [
                        'type'     => 'select',
                        'label'    => __( 'Design', 'yaymagic' ),
                        'options'  => [ $this->adapter, 'design_options' ],
                        'required' => true,
                    ],
                ],
                /* translators: {{ config.subject }}: the email's subject; keep {{ … }} as it is. */
                'summary'     => __( 'Email “{{ config.subject }}”', 'yaymagic' ),
                'validate'    => [ $this->adapter, 'validate' ],
                'email'       => [
                    'audience'  => 'customer',
                    'recipient' => 'customer',
                    'build'     => [ $this->adapter, 'build_email' ],
                ],
                'editor'      => [
                    'field'  => 'design_id',
                    'button' => __( 'Customize email', 'yaymagic' ),
                    'url'    => [ $this->adapter, 'editor_url' ],
                ],
            ]
        );

        $module->template(
            'yaymagic_welcome',
            [
                'label'            => __( 'Welcome email designed in YayMagic', 'yaymagic' ),
                'description'      => __( 'Welcome new customers when they create an account, with an email designed in YayMagic.', 'yaymagic' ),
                'library_category' => 'customer_lifecycle',
                'created'          => '2026-11-27',
                'before'           => [
                    __( 'Pick the design after you add the template: “WP - New User” fits a welcome.', 'yaymagic' ),
                    __( 'A design is one of YayMagic’s WordPress emails: editing it here changes that email too.', 'yaymagic' ),
                    __( 'Remove the design’s set-password link: a new link voids the one WooCommerce’s New account email already sent.', 'yaymagic' ),
                ],
                'steps'            => [
                    [
                        'id'   => 'trigger',
                        'step' => 'customer_account_created',
                    ],
                    [
                        'id'     => 'email',
                        'step'   => 'yaymagic_send_email',
                        'config' => [
                            'subject'   => __( 'Welcome to {{ site.name }}, {{ customer.first_name | default: "friend" }}', 'yaymagic' ),
                            'design_id' => '',
                        ],
                    ],
                ],
            ]
        );
    }
}
