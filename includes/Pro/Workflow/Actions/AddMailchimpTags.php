<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;

defined( 'ABSPATH' ) || exit;

/** Tags a contact already in a Mailchimp audience; existing tags stay. */
class AddMailchimpTags extends MailchimpAction {

    public const ID = 'add_mailchimp_tags';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add Mailchimp tags', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Tag a contact in an audience.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'tag';
    }

    public function fields(): array {
        $fields   = parent::fields();
        $fields[] = self::tags_field( __( 'Existing tags stay.', 'yaymatik-automation-for-woocommerce' ) )
            /* translators: {{ step }}: step name; keep {{ … }} as it is. */
            ->required( __( '{{ step }} needs a tag.', 'yaymatik-automation-for-woocommerce' ) );
        return $fields;
    }

    public function summary(): string {
        /* translators: {{ config.email }}: the contact's email, {{ config.audience }}: a Mailchimp audience; keep {{ … }} as it is. */
        return __( 'Tag {{ config.email }} in {{ config.audience }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param array  $config
     * @param string $email
     * @param string $member
     * @param Scope  $scope
     */
    protected function requests( array $config, string $email, string $member, Scope $scope ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- adding a contact reads them.
        return [ [ 'POST', $member . '/tags', self::tag_body( $config['tags'] ) ] ];
    }

    /**
     * @param int    $status
     * @param string $title
     * @param string $detail
     */
    protected function refusal( int $status, string $title, string $detail ): string {
        if ( 404 === $status ) {
            return __( 'Mailchimp can’t find this email in the audience, or the audience is gone. Add the contact with Add or update Mailchimp contact first, or Refresh the list and pick the audience again.', 'yaymatik-automation-for-woocommerce' );
        }
        return parent::refusal( $status, $title, $detail );
    }
}
