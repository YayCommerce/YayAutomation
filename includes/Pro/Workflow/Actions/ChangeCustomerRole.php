<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Core\StaffRule;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Adds, removes or replaces a role on the customer's account; never on store staff, never their last role. */
class ChangeCustomerRole extends Action {

    public const ID = 'change_customer_role';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Change customer role', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Add, remove or replace a role on the customer’s account.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'user';
    }

    public function category(): string {
        return self::CATEGORY_CUSTOMER;
    }

    public function requires(): array {
        return [ CustomerData::ID ];
    }

    public function needs_account(): bool {
        return true;
    }

    public function fields(): array {
        return [
            Field::select(
                'mode',
                __( 'Change', 'yaymatik-automation-for-woocommerce' ),
                [
                    'add'     => __( 'Add a role', 'yaymatik-automation-for-woocommerce' ),
                    'remove'  => __( 'Remove a role', 'yaymatik-automation-for-woocommerce' ),
                    'replace' => __( 'Replace roles', 'yaymatik-automation-for-woocommerce' ),
                ]
            )->default( 'add' ),
            Field::select( 'role', __( 'Role', 'yaymatik-automation-for-woocommerce' ), [ self::class, 'assignable_roles' ] )
                /* translators: {{ step }}: step name, e.g. "Change customer role"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a role.', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Only roles with customer rights are listed: no staff, editing or publishing roles.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.mode }}: e.g. "Add a role", {{ config.role }}: a role name; keep {{ … }} as it is. */
        return __( '{{ config.mode }}: {{ config.role }}', 'yaymatik-automation-for-woocommerce' );
    }

    public function outputs( array $config ): array {
        return [
            'from' => [
                'label' => __( 'Roles before', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::string(),
            ],
            'to'   => [
                'label' => __( 'Roles after', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::string(),
            ],
        ];
    }

    /** Role slug => name: every role but store staff and roles with a protected capability, unless the filter opens them all. */
    public static function assignable_roles(): array {
        $allow_all = self::allow_all();
        $names     = [];
        foreach ( wp_roles()->roles as $slug => $role ) {
            if ( $allow_all || ! self::role_protected( (string) $slug ) ) {
                $names[ (string) $slug ] = translate_user_role( $role['name'] );
            }
        }
        return $names;
    }

    /**
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult {
        $user = self::user( $scope );
        if ( ! $user ) {
            return StepResult::skipped( __( 'Guest: this customer has no account.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $allow_all = self::allow_all();
        // Write actions run as user 0, so these checks can't lean on the current user.
        if ( ! $allow_all && StaffRule::is_staff( $user ) ) {
            return StepResult::skipped( __( 'This customer has a protected role.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $role   = (string) $config['role'];
        $giving = 'remove' !== $config['mode'];
        // Removing a role that is gone or now protected is harmless: this user can't hold it unless the filter allows it.
        if ( $giving && ! isset( wp_roles()->roles[ $role ] ) ) {
            /* translators: %s: role slug */
            return StepResult::failed( sprintf( __( 'The role %s no longer exists.', 'yaymatik-automation-for-woocommerce' ), $role ) );
        }
        if ( $giving && ! $allow_all && self::role_protected( $role ) ) {
            /* translators: %s: role name */
            return StepResult::failed( sprintf( __( '%s can now manage the site, so it can’t be given.', 'yaymatik-automation-for-woocommerce' ), self::names( [ $role ] ) ) );
        }
        if ( ! $giving && array_values( $user->roles ) === [ $role ] ) {
            /* translators: %s: role name */
            return StepResult::skipped( sprintf( __( '%s is their only role.', 'yaymatik-automation-for-woocommerce' ), self::names( [ $role ] ) ) );
        }
        return null;
    }

    /**
     * The customer's account, or false.
     *
     * @param Scope $scope
     * @return \WP_User|false
     */
    private static function user( Scope $scope ) {
        $customer = $scope->entity( CustomerData::ID );
        return $customer ? get_userdata( CustomerData::user_id( $customer ) ) : false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $stop = $this->precheck( $scope, $config );
        if ( $stop ) {
            return $stop;
        }
        $user      = self::user( $scope );
        $allow_all = self::allow_all();
        $role      = (string) $config['role'];
        $before    = array_values( $user->roles );
        $giving    = 'remove' !== $config['mode'];
        // Added first, so the account is never left without a role.
        if ( $giving && ! in_array( $role, $before, true ) ) {
            $user->add_role( $role );
        }
        $drop = $giving ? [] : array_intersect( [ $role ], $before );
        if ( 'replace' === $config['mode'] ) {
            // With the filter on, a protected role they hold stays.
            $drop = array_filter( $before, fn( string $old ) => $old !== $role && ( ! $allow_all || ! self::role_protected( $old ) ) );
        }
        foreach ( $drop as $old ) {
            $user->remove_role( $old );
        }

        return StepResult::ok(
            [
                'from' => self::names( $before ),
                'to'   => self::names( array_values( $user->roles ) ),
            ]
        );
    }

    private static function allow_all(): bool {
        // Lifts the protected-role checks, never the last-role one.
        return (bool) apply_filters( 'yaymatik_change_role_allow_all', false );
    }

    /**
     * Store staff, a role that doesn't exist, or one with a protected capability.
     *
     * @param string $slug
     */
    private static function role_protected( string $slug ): bool {
        $role = wp_roles()->roles[ $slug ] ?? null;
        return in_array( $slug, StaffRule::STAFF_ROLES, true )
            || ! $role
            || (bool) array_intersect( array_keys( array_filter( (array) $role['capabilities'] ) ), StaffRule::PROTECTED_CAPS );
    }

    /**
     * Role names joined by ", ": fixed labels, never a customer's data.
     *
     * @param string[] $slugs
     */
    private static function names( array $slugs ): string {
        $roles = wp_roles()->roles;
        return implode( ', ', array_map( fn( string $slug ) => isset( $roles[ $slug ] ) ? translate_user_role( $roles[ $slug ]['name'] ) : $slug, $slugs ) );
    }
}
