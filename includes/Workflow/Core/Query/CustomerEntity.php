<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\MetaKeys;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagStore;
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

    /** @var callable fn(): string The collation of the tag links' `email`, read only when a tag rule needs it. */
    private $collation;

    /** @var string|null */
    private static $links_collation = null;

    /**
     * @param string   $users
     * @param string   $usermeta
     * @param string   $capabilities
     * @param callable $collation
     */
    public function __construct( string $users, string $usermeta, string $capabilities, callable $collation ) {
        $this->users        = $users;
        $this->usermeta     = $usermeta;
        $this->capabilities = $capabilities;
        $this->collation    = $collation;
    }

    /** The accounts of this site. */
    public static function current(): self {
        global $wpdb;
        return new self( $wpdb->users, $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities', [ self::class, 'links_collation' ] );
    }

    /**
     * The collation of `tag_links.email`, once per request.
     *
     * @throws \RuntimeException When it can't be read.
     */
    public static function links_collation(): string {
        if ( null === self::$links_collation ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the column's collation, once per request.
            $column = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', Schema::table( Schema::TAG_LINKS ), 'email' ), ARRAY_A );
            if ( empty( $column['Collation'] ) ) {
                throw new \RuntimeException( 'Could not read the collation of the tag links: ' . $wpdb->last_error );
            }
            self::$links_collation = (string) $column['Collation'];
        }
        return self::$links_collation;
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

    /**
     * `wp_users` may be older than the plugin's tables (another collation or charset): comparing the two columns as they are
     * fails with "Illegal mix of collations". The account side is converted, so the links' `email` index is still used.
     *
     * @throws \RuntimeException When the collation isn't a plain name.
     */
    public function tags(): ?array {
        $collation = (string) ( $this->collation )();
        if ( ! preg_match( '/^[a-z0-9]+_[a-z0-9_]+$/', $collation ) ) {
            throw new \RuntimeException( 'Unexpected collation of the tag links: ' . $collation );
        }
        // The charset is the name's first part; SHOW COLLATION gives none for some MariaDB collations (uca1400).
        $charset = strstr( $collation, '_', true );
        return [
            'type'  => TagStore::CUSTOMER,
            'id'    => 'b.ID',
            'email' => "CONVERT( LOWER( b.user_email ) USING {$charset} ) COLLATE {$collation}",
        ];
    }
}
