<?php
namespace YayMatik\Workflow\Core\Apps;

use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\AccountStore;
use YayMatik\Workflow\Core\Storage\VersionStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Saved accounts of outside apps: input checks, what the admin app sees (never a secret), and which workflows use each. */
final class Accounts {

    /**
     * Accounts of one app, or every app, as the admin app gets them.
     *
     * @param string $app
     */
    public static function all( string $app = '' ): array {
        $rows  = AccountStore::all( $app );
        $usage = $rows ? self::usage() : [];
        return array_map( fn( array $row ) => self::present( $row, $usage[ $row['id'] ] ?? [] ), $rows );
    }

    /**
     * @param array $body
     * @return array|\WP_Error The saved account.
     */
    public static function create( array $body ) {
        $type = AppTypes::get( (string) ( $body['app'] ?? '' ) );
        if ( ! $type ) {
            return self::unknown_app();
        }
        $input = self::checked( $type, $body, null );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        $id = AccountStore::insert( $type->id(), $input['label'], SecretBox::seal( $input['secret'] ), $input['fields'] );
        if ( ! $id ) {
            return self::error( 'yaymatik_db_error', __( 'The connection couldn’t be saved. Try again.', 'yaymatik-automation-for-woocommerce' ), '', 500 );
        }
        return self::present( (array) AccountStore::find( $id ), [] );
    }

    /**
     * @param int   $id
     * @param array $body
     * @return array|\WP_Error The saved account.
     */
    public static function update( int $id, array $body ) {
        $row = AccountStore::find( $id );
        if ( ! $row ) {
            return self::not_found();
        }
        $type = AppTypes::get( $row['app'] );
        if ( ! $type ) {
            return self::unknown_app();
        }
        $input = self::checked(
            $type,
            $body + [
                'label'  => $row['label'],
                'fields' => $row['meta'],
            ],
            $row
        );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        $replaced = '' !== trim( (string) ( $body['secret'] ?? '' ) );
        if ( ! AccountStore::update( $id, $input['label'], $input['fields'], $replaced ? SecretBox::seal( $input['secret'] ) : null ) ) {
            return self::error( 'yaymatik_db_error', __( 'The connection couldn’t be saved. Try again.', 'yaymatik-automation-for-woocommerce' ), '', 500 );
        }
        return self::present( (array) AccountStore::find( $id ), self::usage()[ $id ] ?? [] );
    }

    /**
     * Refused while a workflow uses the account, naming them.
     *
     * @param int $id
     * @return true|\WP_Error
     */
    public static function delete( int $id ) {
        $row = AccountStore::find( $id );
        if ( ! $row ) {
            return self::not_found();
        }
        $used_by = self::usage()[ $id ] ?? [];
        if ( $used_by ) {
            return new \WP_Error(
                'yaymatik_account_in_use',
                sprintf(
                    /* translators: 1: connection name, 2: workflow names, e.g. "Order alert, Welcome" */
                    __( '%1$s is used by: %2$s. Switch those workflows to another connection first.', 'yaymatik-automation-for-woocommerce' ),
                    $row['label'],
                    implode( wp_get_list_item_separator(), array_column( $used_by, 'name' ) )
                ),
                [
                    'status'    => 409,
                    'workflows' => $used_by,
                ]
            );
        }
        return AccountStore::delete( $id )
            ? true
            : self::error( 'yaymatik_db_error', __( 'The connection couldn’t be deleted. Try again.', 'yaymatik-automation-for-woocommerce' ), '', 500 );
    }

    /**
     * Whether an account can sign in: a new one from the form, or a saved one (with the form's changes, if any).
     *
     * @param array    $body
     * @param int|null $id
     * @return array|\WP_Error `ok`, `message`.
     */
    public static function check( array $body, ?int $id = null ) {
        $row = null;
        if ( null !== $id ) {
            $row = AccountStore::find( $id );
            if ( ! $row ) {
                return self::not_found();
            }
            $body = $body + [ 'label' => $row['label'] ];
        }
        $type = AppTypes::get( $row ? $row['app'] : (string) ( $body['app'] ?? '' ) );
        if ( ! $type ) {
            return self::unknown_app();
        }
        $input = self::clean( $type, $body + [ 'fields' => $row['meta'] ?? [] ], $row );
        return is_wp_error( $input ) ? $input : $type->check( $input['secret'], $input['fields'] );
    }

    /** Accounts whose key a service refused, as account id => the sealed key it refused: a key saved since then isn't refused. */
    private const REFUSED = 'yaymatik_refused_accounts';

    /**
     * Marks an account's key "needs updating" after the service refused it. The key stays: the next run tries it again, as the
     * service may have been wrong for a moment.
     *
     * @param int    $id
     * @param string $sealed The sealed key the refused request used.
     */
    public static function refused( int $id, string $sealed ): void {
        $refused        = (array) get_option( self::REFUSED, [] );
        $refused[ $id ] = $sealed;
        update_option( self::REFUSED, $refused, false );
    }

    /**
     * The service took the account's key again.
     *
     * @param int $id
     */
    public static function accepted( int $id ): void {
        $refused = (array) get_option( self::REFUSED, [] );
        if ( isset( $refused[ $id ] ) ) {
            unset( $refused[ $id ] );
            update_option( self::REFUSED, $refused, false );
        }
    }

    /**
     * @param array $row
     */
    private static function is_refused( array $row ): bool {
        $refused = (array) get_option( self::REFUSED, [] );
        return isset( $refused[ $row['id'] ] ) && $refused[ $row['id'] ] === (string) $row['secret'];
    }

    /** @return array[] Per app id: `accounts` and `reenter` (how many can't be read or were refused). */
    public static function counts(): array {
        $counts = [];
        foreach ( AccountStore::all() as $row ) {
            $counts[ $row['app'] ]             = $counts[ $row['app'] ] ?? [
                'accounts' => 0,
                'reenter'  => 0,
            ];
            $counts[ $row['app'] ]['accounts'] += 1;
            $counts[ $row['app'] ]['reenter']  += null === SecretBox::open( $row['secret'] ) || self::is_refused( $row ) ? 1 : 0;
        }
        return $counts;
    }

    /** @return array[] Workflows (`id`, `name`) by account id: set in a live version, a draft, or a version a run not finished is on. */
    public static function usage(): array {
        $graphs = [];
        $names  = [];
        foreach ( WorkflowStore::all() as $workflow ) {
            $names[ (int) $workflow['id'] ] = (string) $workflow['name'];
            $graphs[]                       = [ (int) $workflow['id'], (array) $workflow['graph'] ];
            $graphs[]                       = [ (int) $workflow['id'], (array) $workflow['draft'] ];
        }
        foreach ( VersionStore::open_run_graphs() as $pinned ) {
            $graphs[] = [ $pinned['workflow_id'], $pinned['graph'] ];
        }
        $used = [];
        foreach ( $graphs as list( $workflow_id, $graph ) ) {
            foreach ( self::ids_in( $graph ) as $id ) {
                $used[ $id ][ $workflow_id ] = [
                    'id'   => (string) $workflow_id,
                    'name' => $names[ $workflow_id ] ?? '',
                ];
            }
        }
        return array_map( 'array_values', $used );
    }

    /**
     * Account ids the graph's steps are set to.
     *
     * @param array $graph
     * @return int[]
     */
    private static function ids_in( array $graph ): array {
        $ids = [];
        foreach ( (array) ( $graph['nodes'] ?? [] ) as $node ) {
            $config = (array) ( $node['data']['config'] ?? [] );
            $step   = StepRegistry::get( (string) ( $node['data']['block'] ?? '' ) );
            // A step that isn't registered now (its plugin is off) still holds its account, under the one key an account field has.
            $keys = [ Field::ACCOUNT ];
            if ( $step ) {
                $keys   = [];
                $hidden = [];
                foreach ( $step->fields() as $field ) {
                    // A hidden account field keeps its value (Slack's Post with a webhook URL), unused.
                    if ( ! $field->visible( $config, $hidden ) ) {
                        $hidden[] = $field->key();
                    } elseif ( Field::ACCOUNT === $field->type() ) {
                        $keys[] = $field->key();
                    }
                }
            }
            foreach ( $keys as $key ) {
                $id = is_numeric( $config[ $key ] ?? null ) ? (int) $config[ $key ] : 0;
                if ( $id > 0 ) {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    /**
     * `clean()`, then refused when the app's check fails or nothing names the account.
     *
     * @param AppType    $type
     * @param array      $body
     * @param array|null $row
     * @return array|\WP_Error
     */
    private static function checked( AppType $type, array $body, ?array $row ) {
        $input = self::clean( $type, $body, $row );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        $check = $type->check( $input['secret'], $input['fields'] );
        if ( ! $check['ok'] ) {
            return self::error( 'yaymatik_account_check_failed', (string) $check['message'] );
        }
        if ( '' === $input['label'] ) {
            $input['label'] = mb_substr( sanitize_text_field( (string) ( $check['label'] ?? '' ) ), 0, 190 );
        }
        return '' === $input['label'] ? self::error( 'yaymatik_invalid_account', __( 'Give this connection a name.', 'yaymatik-automation-for-woocommerce' ), 'label' ) : $input;
    }

    /**
     * The form's input, cleaned and checked; a blank secret keeps the saved one. The label may be blank until the app's check names it.
     *
     * @param AppType    $type
     * @param array      $body
     * @param array|null $row
     * @return array|\WP_Error `label`, `secret` (plain), `fields`.
     */
    private static function clean( AppType $type, array $body, ?array $row ) {
        $label = sanitize_text_field( is_scalar( $body['label'] ?? null ) ? (string) $body['label'] : '' );
        $secret = is_scalar( $body['secret'] ?? null ) ? trim( (string) $body['secret'] ) : '';
        if ( '' === $secret && $row ) {
            $secret = (string) SecretBox::open( $row['secret'] );
        }
        if ( '' === $secret ) {
            return self::error(
                'yaymatik_invalid_account',
                sprintf(
                    /* translators: %s: what the secret is called, e.g. "API key" */
                    __( 'Enter the %s.', 'yaymatik-automation-for-woocommerce' ),
                    $type->secret_label()
                ),
                'secret'
            );
        }
        if ( preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) {
            return self::error( 'yaymatik_invalid_account', __( 'Paste it again: it has a line break or another hidden character.', 'yaymatik-automation-for-woocommerce' ), 'secret' );
        }
        $given  = is_array( $body['fields'] ?? null ) ? $body['fields'] : [];
        $fields = [];
        foreach ( array_keys( $type->fields() ) as $key ) {
            $fields[ $key ] = sanitize_text_field( is_scalar( $given[ $key ] ?? null ) ? (string) $given[ $key ] : '' );
        }
        return [
            'label'  => mb_substr( $label, 0, 190 ),
            'secret' => $secret,
            'fields' => $fields,
        ];
    }

    /**
     * What the admin app sees of an account: never the secret, only its last 4 characters.
     *
     * @param array   $row
     * @param array[] $used_by
     */
    private static function present( array $row, array $used_by ): array {
        $secret = SecretBox::open( (string) ( $row['secret'] ?? '' ) );
        return [
            'id'        => (int) $row['id'],
            'app'       => (string) $row['app'],
            'label'     => (string) $row['label'],
            'fields'    => (object) $row['meta'],
            'last4'     => null === $secret ? '' : SecretBox::last4( $secret ),
            'status'    => null === $secret ? 'reenter' : ( self::is_refused( $row ) ? 'refused' : 'ok' ),
            'usedBy'    => $used_by,
            'createdAt' => VersionStore::to_iso( (string) $row['created_at'] ),
        ];
    }

    private static function unknown_app(): \WP_Error {
        return self::error( 'yaymatik_unknown_app', __( 'This app isn’t available.', 'yaymatik-automation-for-woocommerce' ), 'app' );
    }

    private static function not_found(): \WP_Error {
        return self::error( 'yaymatik_account_not_found', __( 'This connection was deleted.', 'yaymatik-automation-for-woocommerce' ), '', 404 );
    }

    /**
     * @param string $code
     * @param string $message
     * @param string $field
     * @param int    $status
     */
    private static function error( string $code, string $message, string $field = '', int $status = 400 ): \WP_Error {
        return new \WP_Error( $code, $message, array_filter( [ 'status' => $status, 'field' => $field ] ) );
    }
}
