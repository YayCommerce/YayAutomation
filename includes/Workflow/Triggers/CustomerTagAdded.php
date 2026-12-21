<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Core\Tags\TagKey;
use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** A customer gets a tag they didn't have. Event args hold `user_id` or `email`, `tag` (the key) and `name`. */
class CustomerTagAdded extends Trigger {

    public const ID = 'customer_tag_added';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Customer tag added', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when a workflow gives a customer a tag they didn’t have.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'tag';
    }

    public function category(): string {
        return 'customer';
    }

    public function summary(): string {
        return '{{ config.name }}';
    }

    public function provides(): array {
        return [ CustomerData::ID ];
    }

    public function fields(): array {
        // Empty = any tag.
        return [
            Field::text( 'tag', __( 'Tag', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'name', __( 'Tag name', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        if ( '' !== $config['tag'] && ! preg_match( TagKey::PATTERN, $config['tag'] ) ) {
            return $this->invalid( __( 'Choose a tag.', 'yaymatik-automation-for-woocommerce' ), 'tag' );
        }
        return mb_strlen( $config['name'] ) > TagKey::MAX_NAME ? $this->invalid( __( 'A tag name can have up to 100 characters.', 'yaymatik-automation-for-woocommerce' ), 'name' ) : true;
    }

    public function facts(): array {
        return [
            'tag' => [
                'label'        => __( 'Tag', 'yaymatik-automation-for-woocommerce' ),
                'type'         => DataItem::TYPE_STRING,
                'value_type'   => Type::string(),
                'options'      => null,
                'conditional'  => true,
                'merge_tag'    => true,
                'block'        => false,
                'display'      => null,
                'timestamp'    => null,
                'help'         => null,
                'search'       => null,
                'meta'         => null,
                'meta_blocked' => null,
            ],
        ];
    }

    public function sample_facts(): array {
        return [ 'tag' => 'VIP' ];
    }

    public function test_pick(): ?string {
        return 'customer';
    }

    /**
     * A picked account with no tag: the tag is left out of the match, as `from` in Order status changed.
     *
     * @param int $id
     */
    public function test_args( int $id ): array {
        return [
            'user_id' => $id,
            'email'   => '',
            'tag'     => '',
            'name'    => '',
        ];
    }

    /**
     * Only `TagStore::add_customer()` fires it, once per link it inserted.
     *
     * @param callable $emit
     */
    public function listen( callable $emit ): void {
        add_action(
            TagStore::ADDED_HOOK,
            function ( $event, $insert = 0 ) use ( $emit ) {
                // `insert` keeps a remove and re-add in one request two events: the dispatcher folds equal args.
                $emit( ( is_array( $event ) ? $event : [] ) + [ 'insert' => (int) $insert ] );
            },
            10,
            2
        );
    }

    /**
     * No plain address in a subject: a guest is the hash claims use.
     *
     * @param array $args
     */
    public function subject( array $args ): string {
        $user_id = (int) ( $args['user_id'] ?? 0 );
        return $user_id > 0 ? 'user:' . $user_id : TriggerClaimStore::email_key( (string) ( $args['email'] ?? '' ) );
    }

    /**
     * Null when the account is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        $user_id  = (int) ( $args['user_id'] ?? 0 );
        $email    = (string) ( $args['email'] ?? '' );
        $customer = $user_id > 0 ? RefResolver::account( $user_id ) : ( is_email( $email ) ? new EmailCustomer( $email ) : null );
        return $customer ? [
            CustomerData::ID => $customer,
            'tag_key'        => (string) ( $args['tag'] ?? '' ),
        ] : null;
    }

    /**
     * The name at the time, so a rename never changes an old run.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $user_id = (int) ( $args['user_id'] ?? 0 );
        $email   = (string) ( $args['email'] ?? '' );
        if ( $user_id > 0 ? ! get_userdata( $user_id ) : ! is_email( $email ) ) {
            return null;
        }
        return [
            CustomerData::ID => new Ref( CustomerData::ID, $user_id > 0 ? 'user:' . $user_id : $email ),
            'tag'            => (string) ( $args['name'] ?? '' ),
        ];
    }

    /**
     * @param array $context
     * @param array $config
     */
    public function matches( array $context, array $config ): bool {
        return '' === $config['tag'] || '' === $context['tag_key'] || $context['tag_key'] === $config['tag'];
    }
}
