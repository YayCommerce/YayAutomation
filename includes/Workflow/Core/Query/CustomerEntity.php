<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\MetaKeys;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Customers: accounts with the customer role, and guests by lowercased billing email; a guest with an account's email is that account. */
final class CustomerEntity implements Entity {

    /** A guest's id is its first order's id minus this: below every account's, newer guests higher. */
    public const GUEST_OFFSET = 1000000000000000;

    /** @var bool */
    private $hpos;

    /** @var array From `OrderTables::names()`, plus `users` and `usermeta`. */
    private $tables;

    /** @var string The role meta key of this site: a blog on a multisite has its own. */
    private $capabilities;

    /** @var string[] Statuses of placed orders, with their `wc-` prefix. */
    private $placed;

    /** @var string[] Paid statuses, with their `wc-` prefix. */
    private $paid;

    /** @var callable fn( string $table, string $column ): string A column's collation, read only when a query needs it. */
    private $collation;

    /** @var string[] `table.column` => collation. */
    private static $collations = [];

    /** @var array{0: int, 1: string}|null One person only: a user id (0 for a guest) and an email. */
    private $person;

    /**
     * @param bool       $hpos
     * @param array      $tables
     * @param string     $capabilities
     * @param string[]   $placed
     * @param string[]   $paid
     * @param callable   $collation fn( string $table, string $column ): string.
     * @param array|null $person [ int $user_id, string $email ] or null for everyone.
     */
    public function __construct( bool $hpos, array $tables, string $capabilities, array $placed, array $paid, callable $collation, ?array $person = null ) {
        $this->hpos         = $hpos;
        $this->tables       = $tables;
        $this->capabilities = $capabilities;
        $this->placed       = $placed;
        $this->paid         = $paid;
        $this->collation    = $collation;
        $this->person       = $person;
    }

    /** The customers of this site. */
    public static function current(): self {
        global $wpdb;
        return new self(
            OrderTables::hpos(),
            OrderTables::names() + [
                'users'    => $wpdb->users,
                'usermeta' => $wpdb->usermeta,
            ],
            $wpdb->get_blog_prefix() . 'capabilities',
            array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) ),
            array_map( fn( string $status ) => 'wc-' . $status, wc_get_is_paid_statuses() ),
            [ self::class, 'collation' ]
        );
    }

    /**
     * A column's collation, once per request.
     *
     * @param string $table
     * @param string $column
     * @throws \RuntimeException When it can't be read.
     */
    public static function collation( string $table, string $column ): string {
        $key = $table . '.' . $column;
        if ( ! isset( self::$collations[ $key ] ) ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the column's collation, once per request.
            $row = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A );
            if ( empty( $row['Collation'] ) ) {
                throw new \RuntimeException( "Could not read the collation of {$key}: " . $wpdb->last_error );
            }
            self::$collations[ $key ] = (string) $row['Collation'];
        }
        return self::$collations[ $key ];
    }

    /**
     * The same customers narrowed to one person: whether they match a query is one cheap read.
     *
     * @param int    $user_id 0 for a guest.
     * @param string $email
     */
    public function only( int $user_id, string $email ): self {
        return new self( $this->hpos, $this->tables, $this->capabilities, $this->placed, $this->paid, $this->collation, [ $user_id, strtolower( trim( $email ) ) ] );
    }

    /**
     * A guest's first order, from its id; 0 for an account's.
     *
     * @param int $id
     */
    public static function first_order( int $id ): int {
        return $id < 0 ? $id + self::GUEST_OFFSET : 0;
    }

    public function type(): string {
        return CustomerData::ID;
    }

    public function ref( int $id ): Ref {
        return new Ref( CustomerData::ID, $id < 0 ? 'order:' . self::first_order( $id ) : 'user:' . $id );
    }

    public function source(): array {
        list( $sql, $params ) = $this->people();
        return [ "({$sql})", $params ];
    }

    public function id_column(): string {
        return 'id';
    }

    public function base( Sql $q ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the source holds customers only.
    }

    public function column( string $name, Sql $q ): ?array {
        switch ( $name ) {
            case 'email':
                return self::col( 'b.email', 'string' );
            case 'has_account':
                return self::col( '(b.user_id > 0)', 'bool' );
            case 'first_name':
                return self::col( "CASE WHEN b.user_id > 0 THEN COALESCE(NULLIF({$this->user_meta( $q, 'billing_first_name' )}, ''), {$this->user_meta( $q, 'first_name' )}) ELSE {$this->billing( $q, 'first_name' )} END", 'string' );
            case 'last_name':
            case 'phone':
            case 'country':
                return self::col( "CASE WHEN b.user_id > 0 THEN {$this->user_meta( $q, 'billing_' . $name )} ELSE {$this->billing( $q, $name )} END", 'string' );
            case 'registered':
                $q->join( 'ru', 'LEFT JOIN %i ru ON ru.ID = b.user_id', [ $this->tables['users'] ] );
                return self::col( 'ru.user_registered', 'datetime' );
            case 'paid_order_count':
            case 'total_spent':
            case 'last_order_date':
                list( $sql, $params ) = $this->stats();
                $q->join( 'st', "LEFT JOIN ({$sql}) st ON st.id = b.id", $params );
                if ( 'last_order_date' === $name ) {
                    return self::col( 'st.last_paid', 'datetime' );
                }
                return self::col( 'paid_order_count' === $name ? 'COALESCE(st.orders, 0)' : 'COALESCE(st.spent, 0)', 'number' );
        }
        return null;
    }

    public function meta_table(): array {
        return [
            'table' => $this->tables['usermeta'],
            'owner' => 'user_id',
            'key'   => 'meta_key',
            'value' => 'meta_value',
        ];
    }

    public function meta_blocked( string $key ): bool {
        return MetaKeys::user_blocked( $key );
    }

    /**
     * Whether the customer's account holds a role.
     *
     * @param string $role
     * @return array [ string $sql, array $params ]
     */
    public function has_role( string $role ): array {
        return [
            'EXISTS (SELECT 1 FROM %i rc WHERE rc.user_id = b.user_id AND rc.meta_key = %s AND rc.meta_value LIKE %s)',
            [ $this->tables['usermeta'], $this->capabilities, '%' . addcslashes( serialize( $role ), '\\%_' ) . 'b:1;%' ], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- how WordPress stores roles.
        ];
    }

    /**
     * Whether the customer paid for a product; a variation counts as its parent.
     *
     * @param string $product_id
     * @return array [ string $sql, array $params ]
     */
    public function bought( string $product_id ): array {
        global $wpdb;
        list( $sql, $params ) = $this->paid_orders();
        return [
            "b.id IN (SELECT po.id FROM ({$sql}) po JOIN %i bi ON bi.order_id = po.order_id AND bi.order_item_type = 'line_item' JOIN %i bm ON bm.order_item_id = bi.order_item_id AND bm.meta_key = '_product_id' WHERE bm.meta_value = %s)",
            array_merge( $params, [ $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta', $product_id ] ),
        ];
    }

    /**
     * Accounts, then guests.
     *
     * @return array [ string $sql, array $params ]
     */
    private function people(): array {
        list( $emails, $email_params ) = $this->account_emails();
        $user_email                    = $this->as_guest_email( 'a.user_email' );
        // Rows: `id` (a guest's is negative, from its first order), `user_id` (0 for a guest), `email`, `order_id`, `tag_email` (the account email; a guest's `email`). A subquery, as an account may hold two billing_email rows.
        $accounts = 'SELECT CAST(a.ID AS SIGNED) AS id, a.ID AS user_id, LOWER(COALESCE(NULLIF(' . $this->as_guest_email( "(SELECT MAX(ae.meta_value) FROM %i ae WHERE ae.user_id = a.ID AND ae.meta_key = 'billing_email')" ) . ", ''), {$user_email})) AS email, 0 AS order_id, LOWER({$user_email}) AS tag_email FROM %i a"
            . ' INNER JOIN %i ac ON ac.user_id = a.ID AND ac.meta_key = %s AND ac.meta_value LIKE %s';
        $params   = [ $this->tables['usermeta'], $this->tables['users'], $this->tables['usermeta'], $this->capabilities, '%"customer";b:1;%' ];
        if ( $this->person ) {
            $accounts .= ' WHERE a.ID = %d';
            $params[]  = $this->person[0];
        }
        $in = implode( ',', array_fill( 0, count( $this->placed ), '%s' ) );
        if ( $this->hpos ) {
            $guests = 'SELECT CAST(MIN(g.id) AS SIGNED) - %d AS id, 0 AS user_id, LOWER(g.billing_email) AS email, MIN(g.id) AS order_id, LOWER(g.billing_email) AS tag_email FROM %i g'
                . " LEFT JOIN ({$emails}) ke ON ke.email = g.billing_email"
                . " WHERE g.type = 'shop_order' AND g.status IN ({$in}) AND g.customer_id = 0 AND g.billing_email <> '' AND ke.email IS NULL";
            $email  = 'g.billing_email';
            $more   = array_merge( [ self::GUEST_OFFSET, $this->tables['orders'] ], $email_params, $this->placed );
        } else {
            $guests = 'SELECT CAST(MIN(g.ID) AS SIGNED) - %d AS id, 0 AS user_id, LOWER(ge.meta_value) AS email, MIN(g.ID) AS order_id, LOWER(ge.meta_value) AS tag_email FROM %i g'
                . " INNER JOIN %i ge ON ge.post_id = g.ID AND ge.meta_key = '_billing_email'"
                . " LEFT JOIN %i gu ON gu.post_id = g.ID AND gu.meta_key = '_customer_user'"
                . " LEFT JOIN ({$emails}) ke ON ke.email = ge.meta_value"
                . " WHERE g.post_type = 'shop_order' AND g.post_status IN ({$in}) AND COALESCE(NULLIF(gu.meta_value, ''), '0') = '0' AND ge.meta_value <> '' AND ke.email IS NULL";
            $email  = 'ge.meta_value';
            $more   = array_merge( [ self::GUEST_OFFSET, $this->tables['posts'], $this->tables['postmeta'], $this->tables['postmeta'] ], $email_params, $this->placed );
        }
        if ( $this->person ) {
            // An account's guest orders are its own.
            $guests .= $this->person[0] > 0 ? ' AND 1 = 0' : " AND {$email} = %s";
            $more    = $this->person[0] > 0 ? $more : array_merge( $more, [ $this->person[1] ] );
        }
        return [ "{$accounts} UNION ALL {$guests} GROUP BY LOWER({$email})", array_merge( $params, $more ) ];
    }

    /**
     * The emails of accounts with the customer role, from the account and from its billing address.
     *
     * @return array [ string $sql, array $params ]
     */
    private function account_emails(): array {
        $role = '%"customer";b:1;%';
        return [
            'SELECT ' . $this->as_guest_email( 'x.user_email' ) . ' AS email FROM %i x INNER JOIN %i xc ON xc.user_id = x.ID AND xc.meta_key = %s AND xc.meta_value LIKE %s'
            . ' UNION SELECT ' . $this->as_guest_email( 'xe.meta_value' ) . " FROM %i xe INNER JOIN %i xb ON xb.user_id = xe.user_id AND xb.meta_key = %s AND xb.meta_value LIKE %s WHERE xe.meta_key = 'billing_email' AND xe.meta_value <> ''",
            [ $this->tables['users'], $this->tables['usermeta'], $this->capabilities, $role, $this->tables['usermeta'], $this->tables['usermeta'], $this->capabilities, $role ],
        ];
    }

    /**
     * An account-side text in the collation of the guests' email column: `wp_users` may be older than the order tables (another
     * collation or charset), and a UNION or a join of the two as they are fails with "Illegal mix of collations".
     *
     * @param string $expr
     * @throws \RuntimeException When the collation isn't a plain name.
     */
    private function as_guest_email( string $expr ): string {
        $collation = $this->hpos ? ( $this->collation )( $this->tables['orders'], 'billing_email' ) : ( $this->collation )( $this->tables['postmeta'], 'meta_value' );
        return self::convert( $expr, (string) $collation );
    }

    /**
     * @param string $expr
     * @param string $collation
     * @throws \RuntimeException When the collation isn't a plain name.
     */
    private static function convert( string $expr, string $collation ): string {
        if ( ! preg_match( '/^[a-z0-9]+_[a-z0-9_]+$/', $collation ) ) {
            throw new \RuntimeException( 'Unexpected collation: ' . $collation );
        }
        // The charset is the name's first part; SHOW COLLATION gives none for some MariaDB collations (uca1400).
        return "CONVERT( {$expr} USING " . strstr( $collation, '_', true ) . " ) COLLATE {$collation}";
    }

    /**
     * Each customer's paid orders (`id`, `order_id`, `total` less refunds, `created`), read as `CustomerStats` reads them.
     *
     * @return array [ string $sql, array $params ]
     */
    private function paid_orders(): array {
        list( $people, $people_params ) = $this->people();
        $in                             = implode( ',', array_fill( 0, count( $this->paid ), '%s' ) );
        if ( $this->hpos ) {
            $orders  = $this->tables['orders'];
            $refunds = "LEFT JOIN (SELECT r.parent_order_id AS parent, SUM(r.total_amount) AS amount FROM %i r WHERE r.type = 'shop_order_refund' GROUP BY r.parent_order_id) rf ON rf.parent = po.id";
            $select  = "SELECT p.id, po.id AS order_id, po.total_amount + COALESCE(rf.amount, 0) AS total, po.date_created_gmt AS created FROM ({$people}) p";
            $paid    = "po.type = 'shop_order' AND po.status IN ({$in})";
            $own     = "{$select} JOIN %i po ON po.customer_id = p.user_id {$refunds} WHERE p.user_id > 0 AND {$paid}";
            $by_mail = "{$select} JOIN %i po ON po.billing_email = p.email {$refunds} WHERE (p.user_id = 0 OR po.customer_id <> p.user_id) AND {$paid}";
            $one     = array_merge( $people_params, [ $orders, $orders ], $this->paid );
            return [ "{$own} UNION ALL {$by_mail}", array_merge( $one, $one ) ];
        }
        $posts    = $this->tables['posts'];
        $postmeta = $this->tables['postmeta'];
        $refunds  = "LEFT JOIN (SELECT r.post_parent AS parent, SUM(CAST(rt.meta_value AS DECIMAL(26,8))) AS amount FROM %i r JOIN %i rt ON rt.post_id = r.ID AND rt.meta_key = '_order_total' WHERE r.post_type = 'shop_order_refund' GROUP BY r.post_parent) rf ON rf.parent = po.ID";
        $select   = "SELECT p.id, po.ID AS order_id, CAST(pt.meta_value AS DECIMAL(26,8)) + COALESCE(rf.amount, 0) AS total, po.post_date_gmt AS created FROM ({$people}) p";
        $paid     = "po.post_type = 'shop_order' AND po.post_status IN ({$in})";
        $total    = "LEFT JOIN %i pt ON pt.post_id = po.ID AND pt.meta_key = '_order_total'";
        $own      = "{$select} JOIN %i pu ON pu.meta_key = '_customer_user' AND pu.meta_value = p.user_id JOIN %i po ON po.ID = pu.post_id {$total} {$refunds} WHERE p.user_id > 0 AND {$paid}";
        $by_mail  = "{$select} JOIN %i pe ON pe.meta_key = '_billing_email' AND pe.meta_value = p.email JOIN %i po ON po.ID = pe.post_id"
            . " LEFT JOIN %i pu ON pu.post_id = po.ID AND pu.meta_key = '_customer_user' {$total} {$refunds}"
            . " WHERE (p.user_id = 0 OR COALESCE(NULLIF(pu.meta_value, ''), '0') <> p.user_id) AND {$paid}";
        return [
            "{$own} UNION ALL {$by_mail}",
            array_merge(
                $people_params,
                [ $postmeta, $posts, $postmeta, $posts, $postmeta ],
                $this->paid,
                $people_params,
                [ $postmeta, $posts, $postmeta, $postmeta, $posts, $postmeta ],
                $this->paid
            ),
        ];
    }

    /**
     * Paid order count, total spent and newest paid order per customer.
     *
     * @return array [ string $sql, array $params ]
     */
    private function stats(): array {
        list( $sql, $params ) = $this->paid_orders();
        return [ "SELECT s.id, COUNT(*) AS orders, SUM(s.total) AS spent, MAX(s.created) AS last_paid FROM ({$sql}) s GROUP BY s.id", $params ];
    }

    /**
     * An account's user meta value; a guest's id has none.
     *
     * @param Sql    $q
     * @param string $key
     */
    private function user_meta( Sql $q, string $key ): string {
        return $q->meta( $this, $key ) . '.meta_value';
    }

    /**
     * A guest's billing detail, from its first order.
     *
     * @param Sql    $q
     * @param string $name `first_name`, `last_name`, `phone` or `country`.
     */
    private function billing( Sql $q, string $name ): string {
        if ( $this->hpos ) {
            $q->join( 'ga', "LEFT JOIN %i ga ON ga.order_id = b.order_id AND ga.address_type = 'billing'", [ $this->tables['addresses'] ] );
            return "ga.{$name}";
        }
        $alias = 'g_' . $name;
        $q->join( $alias, "LEFT JOIN %i {$alias} ON {$alias}.post_id = b.order_id AND {$alias}.meta_key = %s", [ $this->tables['postmeta'], '_billing_' . $name ] );
        return "{$alias}.meta_value";
    }

    /**
     * @param string $expr
     * @param string $kind
     */
    private static function col( string $expr, string $kind ): array {
        return [
            'expr' => $expr,
            'kind' => $kind,
            'map'  => null,
        ];
    }

    /**
     * An account's links are its user id's and its account email's (`tag_email`), a guest's its billing email's, as the run reads them.
     *
     * @throws \RuntimeException When the collation isn't a plain name.
     */
    public function tags(): ?array {
        // The plugin's tables may be newer than the store's (another collation or charset): the customer side is converted, so the
        // links' `email` index is still used.
        return [
            'type'  => TagStore::CUSTOMER,
            'id'    => 'b.user_id',
            'email' => self::convert( 'b.tag_email', (string) ( $this->collation )( Schema::table( Schema::TAG_LINKS ), 'email' ) ),
        ];
    }
}
