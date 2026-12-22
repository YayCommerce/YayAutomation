<?php
namespace YayMatik\Pro\Workflow\Core\Hooks;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;
use YayMatik\Utils\Logger;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\LearnedFields;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Runtime\Workflows;
use YayMatik\Workflow\Core\Storage\HookStore;
use YayMatik\Workflow\Core\Storage\VersionStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Incoming webhooks: one URL and secret per workflow, the calls it takes, and the fields a test call teaches. */
final class IncomingHooks {

    public const MAX_BYTES     = 65536;
    public const PER_MINUTE    = 60;
    public const REPEAT_WINDOW = DAY_IN_SECONDS;
    public const LISTEN_FOR    = 15 * MINUTE_IN_SECONDS;

    /** @var Workflows */
    private $workflows;

    /** @var callable fn( array $workflow, WebhookReceived $trigger, array $args ): int, a run id or 0. */
    private $start;

    /**
     * @param Workflows $workflows
     * @param callable  $start
     */
    public function __construct( Workflows $workflows, callable $start ) {
        $this->workflows = $workflows;
        $this->start     = $start;
    }

    /**
     * One call: its run is queued, never run here. While its workflow listens, the call's fields are learned, even with the workflow off.
     *
     * @param string $token
     * @param string $secret
     * @param string $body
     * @param array  $form
     * @return array{0: int, 1: array} HTTP status and the JSON answer.
     */
    public function receive( string $token, string $secret, string $body, array $form ): array {
        try {
            $hook = HookStore::by_token( $token );
            if ( ! $hook ) {
                return self::refuse( 404, 'not_found', __( 'No workflow listens at this URL.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $listening = $hook['listen_until'] > time();
            $workflow  = $this->live_workflow( $hook['workflow_id'] );
            if ( ! $workflow && ! $listening ) {
                return self::refuse( 404, 'not_found', __( 'No workflow listens at this URL.', 'yaymatik-automation-for-woocommerce' ) );
            }
            if ( strlen( $body ) > self::MAX_BYTES ) {
                return self::refuse( 413, 'too_large', __( 'The body is over 64 KB.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $expected = SecretBox::open( $hook['secret'] );
            if ( null === $expected || '' === $secret || ! hash_equals( $expected, $secret ) ) {
                return self::refuse( 401, 'bad_secret', __( 'The secret is missing or wrong.', 'yaymatik-automation-for-woocommerce' ) );
            }
            if ( ! self::within_rate( $hook['id'] ) ) {
                HookStore::note_call( $hook['id'], HookStore::STATUS_LIMITED );
                return self::refuse( 429, 'rate_limited', __( 'Over 60 calls a minute. Try again in a minute.', 'yaymatik-automation-for-woocommerce' ) );
            }
            $fields = self::fields_of( $body, $form );
            if ( null === $fields ) {
                return self::refuse( 400, 'bad_body', __( 'Send a JSON object or form fields.', 'yaymatik-automation-for-woocommerce' ) );
            }
            HookStore::note_call( $hook['id'], HookStore::STATUS_OK );
            // Before the repeat check: senders often resend the same sample, id and all, on every test.
            if ( $listening ) {
                HookStore::save_sample( $hook['id'], LearnedFields::of( $fields ) );
            }
            if ( ! $workflow ) {
                return [ 202, [ 'received' => true ] ];
            }
            $id     = is_scalar( $fields['id'] ?? null ) ? trim( (string) $fields['id'] ) : '';
            $repeat = '' === $id ? '' : 'yaymatik_hook_' . $hook['id'] . '_' . md5( $id );
            if ( '' !== $repeat && get_transient( $repeat ) ) {
                return [
                    200,
                    [
                        'received' => true,
                        'repeat'   => true,
                    ],
                ];
            }
            $run_id = ( $this->start )(
                $workflow,
                new WebhookReceived(),
                [
                    'body' => $fields,
                    'call' => mb_substr( $id, 0, 80 ),
                ]
            );
            // Not marked as seen, so the sender's retry can start it later.
            if ( ! $run_id ) {
                return self::refuse( 503, 'not_started', __( 'The workflow didn’t start a run. It may be over its run limit.', 'yaymatik-automation-for-woocommerce' ) );
            }
            if ( '' !== $repeat ) {
                set_transient( $repeat, 1, self::REPEAT_WINDOW );
            }
            return [ 202, [ 'received' => true ] ];
        } catch ( \Throwable $e ) {
            Logger::error( 'An incoming webhook call failed: ' . $e->getMessage() );
            return self::refuse( 500, 'failed', __( 'The call could not be taken.', 'yaymatik-automation-for-woocommerce' ) );
        }
    }

    /**
     * The workflow when it is on and starts with Webhook received; null otherwise.
     *
     * @param int $id
     */
    private function live_workflow( int $id ): ?array {
        $workflow = $this->workflows->find( $id );
        if ( ! $workflow || ! $this->workflows->is_active( $id ) ) {
            return null;
        }
        return WebhookReceived::ID === ( GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['block'] ?? '' ) ? $workflow : null;
    }

    /**
     * Counts the call in the current minute; false once the minute has PER_MINUTE.
     *
     * @param int $hook_id
     */
    private static function within_rate( int $hook_id ): bool {
        $key    = 'yaymatik_hook_rate_' . $hook_id;
        $minute = (int) floor( time() / MINUTE_IN_SECONDS );
        $count  = get_transient( $key );
        $count  = is_array( $count ) && ( $count['minute'] ?? 0 ) === $minute ? (int) $count['count'] : 0;
        if ( $count >= self::PER_MINUTE ) {
            return false;
        }
        set_transient(
            $key,
            [
                'minute' => $minute,
                'count'  => $count + 1,
            ],
            MINUTE_IN_SECONDS
        );
        return true;
    }

    /**
     * A JSON object, else form fields; an empty body is no fields. Null for anything else.
     *
     * @param string $body
     * @param array  $form
     */
    private static function fields_of( string $body, array $form ): ?array {
        // A multipart body never reaches php://input; only `$form` has it.
        if ( '' === trim( $body ) ) {
            return LearnedFields::clean( $form );
        }
        $json = json_decode( $body, true );
        if ( is_array( $json ) && ( [] === $json || array_keys( $json ) !== range( 0, count( $json ) - 1 ) ) ) {
            return LearnedFields::clean( $json );
        }
        return $form ? LearnedFields::clean( $form ) : null;
    }

    /**
     * @param int    $status
     * @param string $code
     * @param string $message
     */
    private static function refuse( int $status, string $code, string $message ): array {
        return [
            $status,
            [
                'code'    => 'yaymatik_hook_' . $code,
                'message' => $message,
            ],
        ];
    }

    /**
     * The workflow's incoming webhook, made on first ask; null when there is no such workflow.
     *
     * @param int $workflow_id
     */
    public static function present( int $workflow_id ): ?array {
        $hook = self::ensure( $workflow_id );
        if ( ! $hook ) {
            return null;
        }
        $secret = SecretBox::open( $hook['secret'] );
        return [
            'url'       => self::url( $hook['token'] ),
            // '' after a site move: the secret can't be read, and only a new one helps.
            'secret'    => null === $secret ? '' : $secret,
            'listening' => $hook['listen_until'] > time(),
            'sample'    => $hook['sample'],
            'sampledAt' => null === $hook['sampled_at'] ? null : VersionStore::to_iso( $hook['sampled_at'] ),
        ];
    }

    /**
     * @param int $workflow_id
     */
    private static function ensure( int $workflow_id ): ?array {
        if ( ! WorkflowStore::find( $workflow_id ) ) {
            return null;
        }
        $hook = HookStore::for_workflow( $workflow_id );
        if ( ! $hook ) {
            // Two first asks at once: the unique key keeps one row, and both read it.
            HookStore::insert( $workflow_id, wp_generate_password( 24, false ), SecretBox::seal( self::new_secret() ) );
            $hook = HookStore::for_workflow( $workflow_id );
        }
        return $hook;
    }

    private static function new_secret(): string {
        return 'ym_whsec_' . wp_generate_password( 32, false );
    }

    /**
     * @param string $token
     */
    private static function url( string $token ): string {
        return rest_url( RestAPI::REST_NAMESPACE . '/hooks/' . $token );
    }

    /**
     * Listen for the next call (true), or stop (false).
     *
     * @param int  $workflow_id
     * @param bool $on
     */
    public static function listen( int $workflow_id, bool $on ): ?array {
        $hook = self::ensure( $workflow_id );
        if ( ! $hook ) {
            return null;
        }
        HookStore::listen( $hook['id'], $on ? time() + self::LISTEN_FOR : null );
        return self::present( $workflow_id );
    }

    /**
     * A new secret: callers with the old one are refused from now on.
     *
     * @param int $workflow_id
     */
    public static function rotate( int $workflow_id ): ?array {
        $hook = self::ensure( $workflow_id );
        if ( ! $hook ) {
            return null;
        }
        HookStore::save_secret( $hook['id'], SecretBox::seal( self::new_secret() ) );
        return self::present( $workflow_id );
    }

    /**
     * The Incoming webhooks tab: each workflow that starts with Webhook received, saved or in its draft.
     *
     * @return array[]
     */
    public static function all(): array {
        $rows = [];
        foreach ( HookStore::all() as $hook ) {
            $workflow = WorkflowStore::find( $hook['workflow_id'] );
            if ( ! $workflow || ! self::starts_with_hook( $workflow ) ) {
                continue;
            }
            $live   = 'active' === $workflow['status'] && WebhookReceived::ID === ( GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['block'] ?? '' );
            $rows[] = [
                'workflowId' => $workflow['id'],
                'workflow'   => $workflow['name'],
                'url'        => self::url( $hook['token'] ),
                'lastCallAt' => null === $hook['last_call_at'] ? null : VersionStore::to_iso( $hook['last_call_at'] ),
                'callsToday' => $hook['calls_today'],
                'status'     => ! $live ? 'off' : ( HookStore::STATUS_LIMITED === $hook['last_status'] ? 'limited' : 'receiving' ),
            ];
        }
        return $rows;
    }

    /**
     * @param array $workflow
     */
    private static function starts_with_hook( array $workflow ): bool {
        foreach ( [ $workflow['graph'], $workflow['draft'] ] as $graph ) {
            if ( is_array( $graph ) && WebhookReceived::ID === ( GraphSchema::trigger( $graph['nodes'] ?? [] )['data']['block'] ?? '' ) ) {
                return true;
            }
        }
        return false;
    }
}
