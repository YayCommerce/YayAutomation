<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Field;

defined( 'ABSPATH' ) || exit;

/** Adds a customer to a Mailchimp audience, or updates their name; tags are added, existing ones stay. */
class AddMailchimpContact extends MailchimpAction {

    public const ID = 'add_mailchimp_contact';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add or update Mailchimp contact', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Add the customer to an audience, or update them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'user-plus';
    }

    public function fields(): array {
        return array_merge(
            parent::fields(),
            [
                Field::text( 'first_name', __( 'First name (FNAME)', 'yaymatik-automation-for-woocommerce' ) )
                    ->variables()
                    ->default( '{{ customer.first_name }}' ),
                Field::text( 'last_name', __( 'Last name (LNAME)', 'yaymatik-automation-for-woocommerce' ) )
                    ->variables()
                    ->default( '{{ customer.last_name }}' ),
                self::tags_field( __( 'Added to the contact; existing tags stay.', 'yaymatik-automation-for-woocommerce' ) ),
                Field::toggle( 'double_opt_in', __( 'Ask new contacts to confirm', 'yaymatik-automation-for-woocommerce' ) )
                    ->help( __( 'Mailchimp sends its confirmation email (double opt-in).', 'yaymatik-automation-for-woocommerce' ) ),
            ]
        );
    }

    public function summary(): string {
        /* translators: {{ config.email }}: the contact's email, {{ config.audience }}: a Mailchimp audience; keep {{ … }} as it is. */
        return __( '{{ config.email }} to {{ config.audience }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * The contact, added or updated: a new one subscribed (or pending, to confirm), an existing one keeps their status. A blank name leaves Mailchimp's as it is.
     *
     * @param array  $config
     * @param string $email
     * @param string $member
     * @param Scope  $scope
     */
    protected function requests( array $config, string $email, string $member, Scope $scope ): array {
        $merge = [
            'FNAME' => self::render( $config['first_name'], $scope ),
            'LNAME' => self::render( $config['last_name'], $scope ),
        ];
        $merge = array_filter( $merge, 'strlen' );
        $body  = [
            'email_address' => $email,
            'status_if_new' => $config['double_opt_in'] ? 'pending' : 'subscribed',
        ];
        if ( $merge ) {
            $body['merge_fields'] = $merge;
        }
        $requests = [ [ 'PUT', $member, $body ] ];
        if ( $config['tags'] ) {
            $requests[] = [ 'POST', $member . '/tags', self::tag_body( $config['tags'] ) ];
        }
        return $requests;
    }
}
