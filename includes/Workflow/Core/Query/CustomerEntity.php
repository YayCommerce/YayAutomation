<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\MetaKeys;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Accounts with the customer role: guests have no row to read. */
final class CustomerEntity implements Entity {

    /** @var string */
    private $users;

    /** @var string */
    private $usermeta;

    /** @var string The role meta key of this site: a blog on a multisite has its own. */
    private $capabilities;

    /**
     * @param string $users
     * @param string $usermeta
     * @param string $capabilities
     */
    public function __construct( string $users, string $usermeta, string $capabilities ) {
        $this->users        = $users;
        $this->usermeta     = $usermeta;
        $this->capabilities = $capabilities;
    }

    /** The accounts of this site. */
    public static function current(): self {
        global $wpdb;
        return new self( $wpdb->users, $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities' );
    }

    public function type(): string {
        return CustomerData::ID;
    }

    public function ref( int $id ): Ref {
        return new Ref( CustomerData::ID, 'user:' . $id );
    }

    public function table(): string {
        return $this->users;
    }

    public function id_column(): string {
        return 'ID';
    }

    public function base( Sql $q ): void {
        $q->join( 'cap', 'INNER JOIN %i cap ON cap.user_id = b.ID AND cap.meta_key = %s', [ $this->usermeta, $this->capabilities ] );
        // A role is stored as `a:1:{s:8:"customer";b:1;}`.
        $q->where( 'cap.meta_value LIKE %s', [ '%"customer";b:1;%' ] );
    }

    public function column( string $name, Sql $q ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the interface's signature.
        switch ( $name ) {
            case 'user_email':
                return [
                    'expr' => 'b.user_email',
                    'kind' => 'string',
                    'map'  => null,
                ];
            case 'registered':
                return [
                    'expr' => 'b.user_registered',
                    'kind' => 'datetime',
                    'map'  => null,
                ];
        }
        return null;
    }

    public function meta_table(): array {
        return [
            'table' => $this->usermeta,
            'owner' => 'user_id',
            'key'   => 'meta_key',
            'value' => 'meta_value',
        ];
    }

    public function meta_blocked( string $key ): bool {
        return MetaKeys::user_blocked( $key );
    }
}
