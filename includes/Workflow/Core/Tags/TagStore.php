<?php
namespace YayMatik\Workflow\Core\Tags;

use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\Transaction;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Tags and their links to customers and orders; the only writer of customer links. */
final class TagStore {

    public const CUSTOMER = 'customer';
    public const ORDER    = 'order';

    /** Longer addresses aren't stored, never cut: as `unsubscribes`. */
    public const MAX_EMAIL = 190;

    /** Fired once per customer link actually inserted; `customer_tag_added` listens. */
    public const ADDED_HOOK = 'yaymatik_customer_tag_added';

    /** @var int Links this request made, so two adds of one tag to one customer stay two events. */
    private static $added = 0;

    /** Inserts that lose to another request's name or key before giving up. */
    private const MAX_TRIES = 10;

    /**
     * Whose customer tags: an account with its account email, or a guest with its billing email; null with neither.
     *
     * @param \WC_Order|\WC_Customer|\YayMatik\Workflow\Core\Cart\CartCustomer|\YayMatik\Workflow\Core\Data\EmailCustomer $customer
     * @return array{user_id: int, email: string}|null
     */
    public static function owner( $customer ): ?array {
        $user_id = CustomerData::user_id( $customer );
        // An account never reads the billing email of the order or cart in hand: anyone can type a tagged guest's address.
        if ( $user_id > 0 ) {
            $user  = get_userdata( $user_id );
            $email = $user ? UnsubscribeLink::normalize( (string) $user->user_email ) : '';
            return [
                'user_id' => $user_id,
                'email'   => strlen( $email ) > self::MAX_EMAIL ? '' : $email,
            ];
        }
        $email = UnsubscribeLink::normalize( (string) $customer->get_billing_email() );
        return '' === $email || strlen( $email ) > self::MAX_EMAIL ? null : [
            'user_id' => 0,
            'email'   => $email,
        ];
    }

    /**
     * @param string $key
     * @return array|null `id`, `tag_key`, `name`.
     */
    public static function find( string $key ): ?array {
        return self::row( 'tag_key', $key );
    }

    /**
     * Tags whose name holds `$term`, by name; `$limit` rows from `$offset`.
     *
     * @param string $term
     * @param int    $limit
     * @param int    $offset
     * @return array[] `id`, `tag_key`, `name`.
     */
    public static function search( string $term, int $limit, int $offset ): array {
        self::ready();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one page.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, tag_key, name FROM %i WHERE name LIKE %s ORDER BY name, id LIMIT %d OFFSET %d', self::tags(), '%' . $wpdb->esc_like( $term ) . '%', $limit, $offset ), ARRAY_A );
        self::failed();
        return (array) $rows;
    }

    /**
     * Links per tag: tag id => [ `customer` => n, `order` => n ]. An account and an email link of one person count as two.
     *
     * @param int[] $ids
     */
    public static function counts( array $ids ): array {
        self::ready();
        if ( ! $ids ) {
            return [];
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, one grouped query for a page; the IN list is placeholders.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tag_id, object_type, COUNT(*) AS links FROM %i WHERE tag_id IN (' . Schema::in( count( $ids ) ) . ') GROUP BY tag_id, object_type', array_merge( [ self::links() ], array_map( 'intval', $ids ) ) ), ARRAY_A );
        self::failed();
        $counts = [];
        foreach ( (array) $rows as $row ) {
            $counts[ (int) $row['tag_id'] ][ $row['object_type'] ] = (int) $row['links'];
        }
        return $counts;
    }

    /**
     * The tags of these keys that exist, in no set order.
     *
     * @param string[] $keys
     * @return array[] `id`, `tag_key`, `name`.
     */
    public static function by_keys( array $keys ): array {
        self::ready();
        if ( ! $keys ) {
            return [];
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; the IN list is placeholders, one per key.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, tag_key, name FROM %i WHERE tag_key IN (' . Schema::in( count( $keys ), '%s' ) . ')', array_merge( [ self::tags() ], array_values( $keys ) ) ), ARRAY_A );
        self::failed();
        return (array) $rows;
    }

    /**
     * The tag a typed name means ("VIP", " vip ", "Vip" are one), made when there is none.
     *
     * @param string $raw
     * @return array|\WP_Error `id`, `tag_key`, `name`.
     */
    public static function find_or_create( string $raw ) {
        self::ready();
        $name = TagKey::name( $raw );
        if ( is_wp_error( $name ) ) {
            return $name;
        }
        $name_key = TagKey::from( $name );
        for ( $try = 0; $try < self::MAX_TRIES; $try++ ) {
            $found = self::row( 'name_key', $name_key );
            if ( $found ) {
                return $found;
            }
            // A key a renamed tag still holds gives `<key>-2`, `-3`, …. A lost insert is a name another request just made (found
            // above next time) or a key taken meanwhile (next suffix).
            if ( self::insert( self::free( 'tag_key', $name_key ), $name_key, $name ) ) {
                return self::row( 'name_key', $name_key ) ?? self::lost();
            }
        }
        return self::lost();
    }

    /**
     * The tag of a key a workflow stored, made again with the stored name when it was deleted.
     *
     * @param string $key
     * @param string $name
     * @return array|\WP_Error `id`, `tag_key`, `name`.
     */
    public static function ensure( string $key, string $name ) {
        self::ready();
        // A key longer than its column would be cut by INSERT IGNORE and never found again.
        if ( ! preg_match( TagKey::PATTERN, $key ) ) {
            return new \WP_Error( 'yaymatik_tag_key', __( 'This tag can’t be saved. Pick the tag again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        // The key never changes; a name another tag holds gets the first free " (N)".
        $name = TagKey::name( $name );
        $name = is_wp_error( $name ) ? $key : $name;
        for ( $try = 0; $try < self::MAX_TRIES; $try++ ) {
            $found = self::find( $key );
            if ( $found ) {
                return $found;
            }
            $named = self::free_name( $name );
            if ( self::insert( $key, TagKey::from( $named ), $named ) ) {
                return self::find( $key ) ?? self::lost();
            }
        }
        return self::lost();
    }

    /**
     * @param string $key
     * @param string $raw
     * @return array|\WP_Error The renamed tag; 404 when gone, 409 when another tag has the name.
     */
    public static function rename( string $key, string $raw ) {
        self::ready();
        $tag  = self::find( $key );
        $name = TagKey::name( $raw );
        if ( ! $tag ) {
            return self::missing();
        }
        if ( is_wp_error( $name ) ) {
            return $name;
        }
        $name_key = TagKey::from( $name );
        $holder   = self::row( 'name_key', $name_key );
        $taken    = new \WP_Error( 'yaymatik_tag_exists', __( 'A tag with this name exists.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
        if ( $holder && (int) $holder['id'] !== (int) $tag['id'] ) {
            return $taken;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
        $done = $wpdb->update(
            self::tags(),
            [
                'name'     => $name,
                'name_key' => $name_key,
            ],
            [ 'id' => (int) $tag['id'] ]
        );
        if ( false === $done ) {
            // Another request took the name since the read above; anything else is a database error.
            $holder = self::row( 'name_key', $name_key );
            if ( $holder && (int) $holder['id'] !== (int) $tag['id'] ) {
                return $taken;
            }
            self::failed( true );
        }
        return self::find( $key ) ?? self::missing();
    }

    /**
     * The tag and its links, together or neither.
     *
     * @param string $key
     */
    public static function delete( string $key ): bool {
        // A link left behind could attach to a new tag that reuses the id (older MySQL resets AUTO_INCREMENT on restart).
        self::ready();
        $tag = self::find( $key );
        if ( ! $tag ) {
            return true;
        }
        global $wpdb;
        return Transaction::run(
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, writes.
            fn() => false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tag_id = %d', self::links(), (int) $tag['id'] ) )
                && false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', self::tags(), (int) $tag['id'] ) ),
            // phpcs:enable
            'delete a tag'
        );
    }

    /**
     * Links the tag to the customer; true only when a link was made.
     *
     * @param array $owner
     * @param array $tag
     */
    public static function add_customer( array $owner, array $tag ): bool {
        self::ready();
        // An account that already reads the tag through its account email gets no second link, so no second trigger.
        if ( $owner['user_id'] > 0 && '' !== $owner['email'] && isset( self::customer_tags( [ 'user_id' => 0 ] + $owner )[ $tag['tag_key'] ] ) ) {
            return false;
        }
        $email = $owner['user_id'] > 0 ? '' : $owner['email'];
        if ( ! self::link( (int) $tag['id'], self::CUSTOMER, $owner['user_id'], $email ) ) {
            return false;
        }
        do_action(
            self::ADDED_HOOK,
            [
                'user_id' => $owner['user_id'],
                'email'   => $email,
                'tag'     => $tag['tag_key'],
                'name'    => $tag['name'],
            ],
            ++self::$added
        );
        return true;
    }

    /**
     * Unlinks exactly what `customer_tags()` reads for the key; true when a link went.
     *
     * @param array  $owner
     * @param string $key
     */
    public static function remove_customer( array $owner, string $key ): bool {
        self::ready();
        $tag = self::find( $key );
        if ( ! $tag ) {
            return false;
        }
        $whose = [];
        $args  = [ self::links(), (int) $tag['id'], self::CUSTOMER ];
        if ( $owner['user_id'] > 0 ) {
            $whose[] = '( object_id = %d AND email = %s )';
            array_push( $args, $owner['user_id'], '' );
        }
        if ( '' !== $owner['email'] ) {
            $whose[] = '( object_id = 0 AND email = %s )';
            $args[]  = $owner['email'];
        }
        if ( ! $whose ) {
            return false;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, a write; the parts are fixed SQL, one value per placeholder in $args.
        $done = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tag_id = %d AND object_type = %s AND ( ' . implode( ' OR ', $whose ) . ' )', $args ) );
        return self::written( $done ) > 0;
    }

    /**
     * Key => name, by name.
     *
     * @param array $owner
     */
    public static function customer_tags( array $owner ): array {
        self::ready();
        global $wpdb;
        $select = 'SELECT t.tag_key, t.name FROM %i l JOIN %i t ON t.id = l.tag_id WHERE l.object_type = %s';
        $parts  = [];
        $args   = [];
        if ( $owner['user_id'] > 0 ) {
            $parts[] = $select . ' AND l.object_id = %d AND l.email = %s';
            array_push( $args, self::links(), self::tags(), self::CUSTOMER, $owner['user_id'], '' );
        }
        if ( '' !== $owner['email'] ) {
            $parts[] = $select . ' AND l.email = %s AND l.object_id = 0';
            array_push( $args, self::links(), self::tags(), self::CUSTOMER, $owner['email'] );
        }
        if ( ! $parts ) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own tables; the parts are fixed SQL with placeholders for $args.
        return self::pairs( $wpdb->get_results( $wpdb->prepare( implode( ' UNION ', $parts ) . ' ORDER BY name', $args ), ARRAY_A ) );
    }

    /**
     * True only when a link was made.
     *
     * @param int   $order_id
     * @param array $tag
     */
    public static function add_order( int $order_id, array $tag ): bool {
        self::ready();
        return self::link( (int) $tag['id'], self::ORDER, $order_id, '' );
    }

    /**
     * True when a link went.
     *
     * @param int    $order_id
     * @param string $key
     */
    public static function remove_order( int $order_id, string $key ): bool {
        self::ready();
        $tag = self::find( $key );
        if ( ! $tag ) {
            return false;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
        return self::written( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tag_id = %d AND object_type = %s AND object_id = %d', self::links(), (int) $tag['id'], self::ORDER, $order_id ) ) ) > 0;
    }

    /**
     * Key => name, by name.
     *
     * @param int $order_id
     */
    public static function order_tags( int $order_id ): array {
        self::ready();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables.
        return self::pairs( $wpdb->get_results( $wpdb->prepare( 'SELECT t.tag_key, t.name FROM %i l JOIN %i t ON t.id = l.tag_id WHERE l.object_type = %s AND l.object_id = %d ORDER BY t.name', self::links(), self::tags(), self::ORDER, $order_id ), ARRAY_A ) );
    }

    /**
     * The names of these orders' tags, order id => names, newest order first.
     *
     * @param int[] $order_ids
     */
    public static function orders_tags( array $order_ids ): array {
        self::ready();
        global $wpdb;
        $tags = [];
        foreach ( array_chunk( array_map( 'intval', $order_ids ), 1000 ) as $chunk ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own tables; the IN list is placeholders.
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT l.object_id, t.name FROM %i l JOIN %i t ON t.id = l.tag_id WHERE l.object_type = %s AND l.object_id IN (' . Schema::in( count( $chunk ) ) . ') ORDER BY l.object_id DESC, t.name', array_merge( [ self::links(), self::tags(), self::ORDER ], $chunk ) ), ARRAY_A );
            self::failed();
            foreach ( (array) $rows as $row ) {
                $tags[ (int) $row['object_id'] ][] = (string) $row['name'];
            }
        }
        krsort( $tags );
        return $tags;
    }

    /**
     * Deletes what `customer_tags()` reads for this owner, every tag: a privacy erase. How many links went.
     *
     * @param array $owner
     */
    public static function erase_customer( array $owner ): int {
        self::ready();
        $whose = [];
        $args  = [ self::links(), self::CUSTOMER ];
        if ( $owner['user_id'] > 0 ) {
            $whose[] = '( object_id = %d AND email = %s )';
            array_push( $args, $owner['user_id'], '' );
        }
        if ( '' !== $owner['email'] ) {
            $whose[] = '( object_id = 0 AND email = %s )';
            $args[]  = $owner['email'];
        }
        if ( ! $whose ) {
            return 0;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, a write; the parts are fixed SQL, one value per placeholder in $args.
        return self::written( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %s AND ( ' . implode( ' OR ', $whose ) . ' )', $args ) ) );
    }

    /** Hooks that drop the links of deleted users and orders. */
    public static function register(): void {
        add_action( 'delete_user', [ self::class, 'forget_user' ] );
        // A network delete removes the user from each site through this, on that site, and never fires `delete_user`.
        add_action( 'remove_user_from_blog', [ self::class, 'forget_user' ] );
        add_action( 'woocommerce_delete_order', [ self::class, 'forget_order' ] );
        add_action( 'deleted_post', [ self::class, 'deleted_post' ], 10, 2 );
    }

    /**
     * The account's own links; its email links stay with the address.
     *
     * @param int $user_id
     */
    public static function forget_user( $user_id ): void {
        self::forget( self::CUSTOMER, (int) $user_id );
    }

    /**
     * @param int $order_id
     */
    public static function forget_order( $order_id ): void {
        self::forget( self::ORDER, (int) $order_id );
    }

    /**
     * An order deleted as a post on the posts store.
     *
     * @param int           $post_id
     * @param \WP_Post|null $post
     */
    public static function deleted_post( $post_id, $post = null ): void {
        // wp-admin's "Delete permanently" and wp_delete_post() don't fire `woocommerce_delete_order`. With HPOS on, a post is a
        // placeholder or a sync copy: its delete says nothing about the order, which may still exist.
        if ( ! $post || ! function_exists( 'wc_get_order_types' ) || ! in_array( $post->post_type, wc_get_order_types(), true ) ) {
            return;
        }
        if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
            return;
        }
        self::forget_order( $post_id );
    }

    /**
     * @param string $type
     * @param int    $id
     */
    private static function forget( string $type, int $id ): void {
        if ( $id <= 0 || ! Schema::tags_ready() ) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %s AND object_id = %d AND email = %s', self::links(), $type, $id, '' ) );
    }

    /**
     * True when the link is new.
     *
     * @param int    $tag_id
     * @param string $type
     * @param int    $object_id
     * @param string $email
     */
    private static function link( int $tag_id, string $type, int $object_id, string $email ): bool {
        global $wpdb;
        // From the tag row, so a tag deleted since it was read gets no link. IGNORE: an existing link is no change.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, a write.
        $done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tag_id, object_type, object_id, email, created_at) SELECT id, %s, %d, %s, %s FROM %i WHERE id = %d', self::links(), $type, $object_id, $email, current_time( 'mysql', true ), self::tags(), $tag_id ) );
        return 1 === self::written( $done );
    }

    /**
     * True when the row went in; false when a unique key was taken.
     *
     * @param string $key
     * @param string $name_key
     * @param string $name
     */
    private static function insert( string $key, string $name_key, string $name ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write; IGNORE: a taken key is read back by the caller.
        $done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tag_key, name_key, name, created_at) VALUES (%s, %s, %s, %s)', self::tags(), $key, $name_key, $name, current_time( 'mysql', true ) ) );
        return 1 === self::written( $done );
    }

    /**
     * `$base`, or the first `$base-N` (N ≥ 2) no tag holds in `$column`.
     *
     * @param string $column
     * @param string $base
     */
    private static function free( string $column, string $base ): string {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, the taken keys of one base.
        $taken = array_flip( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s OR %i LIKE %s', $column, self::tags(), $column, $base, $column, $wpdb->esc_like( $base . '-' ) . '%' ) ) );
        for ( $n = 1; ; $n++ ) {
            $candidate = 1 === $n ? $base : "{$base}-{$n}";
            if ( ! isset( $taken[ $candidate ] ) ) {
                return $candidate;
            }
        }
    }

    /**
     * `$name`, or the first "`$name` (N)" (N ≥ 2) whose key no tag holds as its name; cut so it stays within MAX_NAME.
     *
     * @param string $name
     */
    private static function free_name( string $name ): string {
        for ( $n = 1; ; $n++ ) {
            $suffix    = 1 === $n ? '' : " ({$n})";
            $candidate = 1 === $n ? $name : rtrim( mb_substr( $name, 0, TagKey::MAX_NAME - mb_strlen( $suffix ) ) ) . $suffix;
            if ( ! self::row( 'name_key', TagKey::from( $candidate ) ) ) {
                return $candidate;
            }
        }
    }

    /**
     * @param string $column
     * @param string $value
     */
    private static function row( string $column, string $value ): ?array {
        self::ready();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one row by a unique key.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, tag_key, name FROM %i WHERE %i = %s', self::tags(), $column, $value ), ARRAY_A );
        self::failed();
        return $row ? $row : null;
    }

    /**
     * @param array|null $rows
     */
    private static function pairs( $rows ): array {
        self::failed();
        return array_column( (array) $rows, 'name', 'tag_key' );
    }

    /**
     * Rows a write changed; throws on a database error, so a step fails rather than reading it as no change.
     *
     * @param int|bool $done
     */
    private static function written( $done ): int {
        if ( false === $done ) {
            self::failed( true );
        }
        return (int) $done;
    }

    /**
     * Throws when the last query failed.
     *
     * @param bool $always
     */
    private static function failed( bool $always = false ): void {
        global $wpdb;
        if ( $always || '' !== (string) $wpdb->last_error ) {
            throw new \RuntimeException( 'Tag storage failed: ' . (string) $wpdb->last_error );
        }
    }

    /** Reading no tags while the tables are missing would make "has none of" true for a tagged customer. */
    private static function ready(): void {
        if ( ! Schema::tags_ready() ) {
            throw new TagsNotReady();
        }
    }

    private static function lost(): \WP_Error {
        return new \WP_Error( 'yaymatik_tag_busy', __( 'Couldn’t save the tag. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
    }

    private static function missing(): \WP_Error {
        return new \WP_Error( 'yaymatik_tag_missing', __( 'This tag no longer exists.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }

    private static function tags(): string {
        return Schema::table( Schema::TAGS );
    }

    private static function links(): string {
        return Schema::table( Schema::TAG_LINKS );
    }
}
