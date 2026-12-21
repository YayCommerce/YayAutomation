<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Started by a person with Run now. A run has no order or customer. Event args hold `user_id` and `at` (Unix time). */
class Manual extends Trigger {

    public const ID = 'manual';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Manual', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Run when you click Run now', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'zap';
    }

    public function category(): string {
        return 'flow';
    }

    public function provides(): array {
        return [];
    }

    public function fields(): array {
        return [];
    }

    public function summary(): string {
        return __( 'When you click Run now', 'yaymatik-automation-for-woocommerce' );
    }

    public function facts(): array {
        $fact = [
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
        ];
        return [
            'started_by' => [ 'label' => __( 'Started by', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
            'started_at' => [ 'label' => __( 'Started at', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
        ];
    }

    public function sample_facts(): array {
        return [
            'started_by' => __( 'Store manager', 'yaymatik-automation-for-woocommerce' ),
            'started_at' => self::text( time() ),
        ];
    }

    /** The event of a click by the current user, now. */
    public static function event(): array {
        return [
            'user_id' => get_current_user_id(),
            'at'      => time(),
        ];
    }

    public function test_pick(): ?string {
        return '';
    }

    /**
     * @param int $id
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- nothing is picked.
        return self::event();
    }

    public function listen( callable $emit ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Run now starts the runs, nothing hooks this trigger.

    /**
     * Never empty: the Dispatcher takes an empty context for a subject that is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        return [ 'user_id' => (int) ( $args['user_id'] ?? 0 ) ];
    }

    /**
     * Who clicked, as their name then, and when, as store-time text: plain facts, so the run keeps no `user:` ref.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $user = get_userdata( (int) ( $args['user_id'] ?? 0 ) );
        return [
            'started_by' => $user ? (string) $user->display_name : '',
            'started_at' => self::text( (int) ( $args['at'] ?? time() ) ),
        ];
    }

    /**
     * @param array $args
     */
    public function subject( array $args ): string {
        return 'manual:' . (int) ( $args['user_id'] ?? 0 );
    }

    /**
     * Nothing it does can start it again.
     *
     * @param array $config
     */
    public function fires_for_own_runs( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every trigger shares.
        return false;
    }

    /**
     * @param int $time
     */
    private static function text( int $time ): string {
        return wp_date( 'Y-m-d H:i', $time );
    }
}
