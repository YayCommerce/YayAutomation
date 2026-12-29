<?php
namespace YayMatik\Workflow\Extension\Register;

use YayMatik\Extension\YayMatik;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepIcons;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\Guard;
use YayMatik\Workflow\Extension\Run\RefMap;

defined( 'ABSPATH' ) || exit;

/**
 * Checks what an extension declares: its module and steps. A bad declaration is refused with a
 * diagnostic; unknown keys are ignored.
 *
 * @internal
 */
final class Declaration {

    private const ID = '/^[a-z][a-z0-9_]{2,63}$/';

    private const KEY = '/^[a-z_][a-z0-9_]*$/';

    private const RESERVED = [ 'yaymatik', 'woocommerce', 'wordpress', 'core', 'steps', 'trigger', 'run', 'site' ];

    private const TRIGGER_CATEGORIES = [ 'order', 'cart', 'customer', 'review' ];

    private const ACTION_CATEGORIES = [ Action::CATEGORY_EMAIL, Action::CATEGORY_ORDER, Action::CATEGORY_COUPON, Action::CATEGORY_CUSTOMER, Action::CATEGORY_FLOW ];

    /** Data items a `yaymatik_fire` payload can give (`RefMap`). */
    private const FIRED_ITEMS = [ 'customer', 'order', 'cart', 'review' ];

    /** @var string[]|null Data item ids, read once. */
    private static $items = null;

    private const MODULE_KEYS = [ 'id', 'label', 'description', 'logo', 'requires_api', 'privacy_subjects' ];

    private const STEP_KEYS = [ 'label', 'description', 'icon', 'category', 'settings', 'summary', 'validate', 'setup_issue' ];

    private const TRIGGER_KEYS = [ 'provides', 'matches', 'once_per', 'facts', 'sample_facts', 'due' ];

    private const DUE_KEYS = [ 'label', 'type', 'list', 'find', 'when' ];

    private const DATA_ITEM_KEYS = [ 'label', 'description', 'icon', 'load', 'fields', 'sample' ];

    private const DATA_FIELD_KEYS = [ 'label', 'type', 'of', 'item', 'value', 'display', 'options', 'help', 'timestamp', 'merge_tag', 'conditional', 'block', 'sample', 'user_meta' ];

    private const MAX_FACTS = 10;

    private const ACTION_KEYS = [ 'needs', 'handle', 'outputs', 'sample_outputs', 'on_error', 'retry', 'result', 'emits', 'email', 'editor' ];

    private const EDITOR_KEYS = [ 'field', 'button', 'url', 'delete_note', 'open_on' ];

    private const EMAIL_KEYS = [ 'audience', 'recipient', 'build' ];

    private const FEATURE_KEYS = [ 'label', 'triggers', 'settings_url', 'draft', 'ideas', 'docs_url' ];

    private const SEGMENT_TEMPLATE_KEYS = [ 'label', 'description', 'match', 'rules' ];

    private const TEMPLATE_KEYS = [ 'label', 'description', 'library_category', 'workflow', 'created', 'before', 'steps' ];

    /** Browse templates' categories (TS `TemplateCategory`). */
    public const TEMPLATE_CATEGORIES = [ 'recover_carts', 'post_purchase', 'customer_lifecycle', 'alerts' ];

    /** Field type => whether its third argument (`options`, `units` or `text`) is required. */
    private const FIELD_TYPES = [
        Field::TEXT        => '',
        Field::TEXTAREA    => '',
        Field::HTML        => '',
        Field::NUMBER      => '',
        Field::SELECT      => 'options',
        Field::MULTISELECT => 'options',
        Field::TOGGLE      => '',
        Field::EMAILS      => '',
        Field::NOTICE      => 'text',
        Field::NUMBER_UNIT => 'units',
    ];

    /**
     * The module, or null when refused.
     *
     * @param array    $args
     * @param string[] $taken Module ids registered so far.
     * @param callable $open  fn(): bool — false once `yaymatik_register` has run.
     */
    public static function module( array $args, array $taken, callable $open ): ?ExtensionModule {
        $id    = is_string( $args['id'] ?? null ) ? $args['id'] : '';
        $error = self::module_error( $id, $args, $taken );
        if ( null !== $error ) {
            self::refuse( '' === $id ? '(unknown)' : $id, 'module', $error );
            return null;
        }
        self::unknown_keys( $id, 'module', $args, self::MODULE_KEYS );
        return new ExtensionModule(
            $id,
            $args['label'],
            is_string( $args['description'] ?? null ) ? $args['description'] : '',
            is_string( $args['logo'] ?? null ) ? $args['logo'] : '',
            $args['requires_api'] ?? null,
            $open,
            $args['privacy_subjects'] ?? null
        );
    }

    /**
     * Normalized trigger args, or null when refused.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function trigger( ExtensionModule $module, string $id, array $args ): ?array {
        $what  = "trigger {$id}";
        $error = self::step_error( $module, $id, $args, self::TRIGGER_CATEGORIES )
            ?? self::list_error( $args, 'provides', true )
            ?? self::callable_error( $args, [], [ 'matches' ] );
        $fired = array_merge( self::FIRED_ITEMS, array_keys( $module->data_items() ) );
        if ( null === $error && ( ! $args['provides'] || array_diff( $args['provides'], $fired ) ) ) {
            $error = '"provides" must list data items a payload gives: ' . implode( ', ', $fired ) . ' (declare a data item before the trigger that provides it).';
        }
        $facts = null === $error ? self::facts( $module, $args['facts'] ?? [] ) : null;
        if ( null === $error && is_string( $facts ) ) {
            $error = $facts;
        }
        if ( null === $error && isset( $args['sample_facts'] ) && ! is_array( $args['sample_facts'] ) ) {
            $error = '"sample_facts" must be fact => value.';
        }
        if ( null === $error && isset( $args['once_per'] ) && 'subject' !== $args['once_per'] ) {
            $error = '"once_per" must be "subject".';
        }
        if ( null === $error && isset( $args['due'] ) ) {
            $error = self::due_error( $args['due'] ) ?? ( isset( $facts[ DueList::FACT ] ) ? '"' . DueList::FACT . '" is the due date YayMatik adds to a due-date trigger; use another fact key.' : null );
        }
        if ( null === $error && DueList::YEARLY === ( $args['due']['type'] ?? null ) && isset( $facts[ DueList::YEARS ] ) ) {
            $error = '"' . DueList::YEARS . '" is the number of years YayMatik adds to a yearly trigger; use another fact key.';
        }
        $fields = null === $error ? self::settings( $module->id(), $args['settings'] ?? [] ) : null;
        if ( null !== $error || is_string( $fields ) ) {
            self::refuse( $module->id(), $what, $error ?? $fields );
            return null;
        }
        self::unknown_keys( $module->id(), $what, $args, array_merge( self::STEP_KEYS, self::TRIGGER_KEYS ) );
        self::check_placeholders( $module->id(), $what, $args );
        if ( isset( $args['due'] ) ) {
            self::unknown_keys( $module->id(), "{$what} due", $args['due'], self::DUE_KEYS );
            $args['due']            = [
                'label' => $args['due']['label'],
                'type'  => $args['due']['type'],
                'list'  => $args['due']['list'],
                'find'  => $args['due']['find'],
                'when'  => array_values( array_intersect( DueList::WHEN, $args['due']['when'] ?? DueList::WHEN ) ),
            ];
            $facts[ DueList::FACT ] = FieldAdapter::fact(
                $module->id(),
                DueList::FACT,
                [
                    'label' => $args['due']['label'],
                    'type'  => 'date',
                ]
            );
            if ( DueList::YEARLY === $args['due']['type'] ) {
                $facts[ DueList::YEARS ] = FieldAdapter::fact(
                    $module->id(),
                    DueList::YEARS,
                    [
                        'label' => __( 'Years', 'yaymatik-automation-for-woocommerce' ),
                        'type'  => 'number',
                    ]
                );
            }
        }
        return [
            'settings' => $fields,
            'facts'    => $facts,
            'items'    => fn() => array_keys( $module->data_items() ),
        ] + $args;
    }

    /**
     * A due-date trigger's `due` key (§5.3).
     *
     * @param mixed $due
     */
    private static function due_error( $due ): ?string {
        if ( ! is_array( $due ) ) {
            return '"due" must be [ label, type, list, find ].';
        }
        if ( ! is_string( $due['label'] ?? null ) || '' === trim( $due['label'] ) ) {
            return '"due" needs a "label".';
        }
        if ( ! in_array( $due['type'] ?? null, DueList::TYPES, true ) ) {
            return '"due" "type" must be "date", "datetime" or "yearly".';
        }
        foreach ( [ 'list', 'find' ] as $key ) {
            if ( ! is_callable( $due[ $key ] ?? null ) ) {
                return "\"due\" \"{$key}\" must be a callable.";
            }
        }
        $when = $due['when'] ?? DueList::WHEN;
        if ( ! is_array( $when ) || ! $when || array_values( $when ) !== $when || array_filter( $when, 'is_string' ) !== $when || array_diff( $when, DueList::WHEN ) || count( array_unique( $when ) ) !== count( $when ) ) {
            return '"due" "when" must be a list of "before", "on" and "after".';
        }
        return null;
    }

    /**
     * Normalized action args, or null when refused.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function action( ExtensionModule $module, string $id, array $args ): ?array {
        $what  = "action {$id}";
        $error = self::step_error( $module, $id, $args, self::ACTION_CATEGORIES )
            ?? self::list_error( $args, 'needs', false )
            ?? self::items_error( $args['needs'] ?? [] )
            ?? self::list_error( $args, 'emits', false )
            ?? ( isset( $args['email'] ) ? self::email_error( $args ) : self::callable_error( $args, [ 'handle' ], [ 'sample_outputs' ] ) );
        if ( null === $error && isset( $args['on_error'] ) && ! in_array( $args['on_error'], [ Step::ON_ERROR_STOP, Step::ON_ERROR_CONTINUE ], true ) ) {
            $error = '"on_error" must be "stop" or "continue".';
        }
        if ( null === $error && isset( $args['retry'] ) && ( ! is_bool( $args['retry'] ) || isset( $args['email'] ) ) ) {
            $error = isset( $args['email'] ) ? '"retry" is for an action with a "handle"; an email action\'s send is always retried when Retries is set.' : '"retry" must be true or false.';
        }
        if ( null === $error && isset( $args['result'] ) && ! is_string( $args['result'] ) ) {
            $error = '"result" must be a string.';
        }
        $fields  = null === $error ? self::settings( $module->id(), $args['settings'] ?? [] ) : null;
        $outputs = null === $error && ! is_string( $fields ) ? self::outputs( $module->id(), $args['outputs'] ?? [] ) : null;
        $error   = $error ?? ( is_string( $fields ) ? $fields : null ) ?? ( is_string( $outputs ) ? $outputs : null );
        if ( null === $error && isset( $args['email'] ) && 'customer' !== $args['email']['recipient'] && null === self::field( $fields, $args['email']['recipient'] ) ) {
            $error = '"email" "recipient" must be "customer" or a key of "settings".';
        }
        if ( null === $error && isset( $args['editor'] ) ) {
            $error = self::editor_error( $args['editor'], $fields );
        }
        if ( null !== $error ) {
            self::refuse( $module->id(), $what, $error );
            return null;
        }
        self::unknown_keys( $module->id(), $what, $args, array_merge( self::STEP_KEYS, self::ACTION_KEYS ) );
        self::check_placeholders( $module->id(), $what, $args );
        if ( isset( $args['editor'] ) ) {
            self::unknown_keys( $module->id(), "{$what} editor", $args['editor'], self::EDITOR_KEYS );
        }
        if ( isset( $args['email'] ) ) {
            self::unknown_keys( $module->id(), "{$what} email", $args['email'], self::EMAIL_KEYS );
            $args['email'] += [ 'audience' => 'customer' ];
        }
        return [
            'settings' => $fields,
            'outputs'  => $outputs,
        ] + $args;
    }

    /**
     * An email action: core runs it, so it has no `handle` or `outputs` of its own.
     *
     * @param array $args
     */
    private static function email_error( array $args ): ?string {
        $email = $args['email'];
        if ( ! is_array( $email ) ) {
            return '"email" must be [ audience, recipient, build ].';
        }
        foreach ( [ 'handle', 'outputs', 'sample_outputs' ] as $key ) {
            if ( isset( $args[ $key ] ) ) {
                return "An email action has no \"{$key}\": core sends it and outputs \"to\".";
            }
        }
        if ( isset( $email['audience'] ) && ! in_array( $email['audience'], [ 'customer', 'staff' ], true ) ) {
            return '"email" "audience" must be "customer" or "staff".';
        }
        if ( ! is_string( $email['recipient'] ?? null ) ) {
            return '"email" needs "recipient": "customer" or a key of "settings".';
        }
        return is_callable( $email['build'] ?? null ) ? null : '"email" "build" must be a callable.';
    }

    /**
     * A step's iframe editor: its URL is checked each time it's built, not here.
     *
     * @param mixed   $editor
     * @param Field[] $fields
     */
    private static function editor_error( $editor, array $fields ): ?string {
        if ( ! is_array( $editor ) ) {
            return '"editor" must be [ field, button, url ].';
        }
        $field = is_string( $editor['field'] ?? null ) ? self::field( $fields, $editor['field'] ) : null;
        if ( ! $field || ! in_array( $field->type(), [ Field::TEXT, Field::SELECT ], true ) ) {
            return '"editor" "field" must be a text or select setting of this action.';
        }
        if ( ! is_string( $editor['button'] ?? null ) || '' === trim( $editor['button'] ) ) {
            return '"editor" needs a "button" label.';
        }
        if ( isset( $editor['delete_note'] ) && ( ! is_string( $editor['delete_note'] ) || '' === trim( $editor['delete_note'] ) ) ) {
            return '"editor" "delete_note" must be a non-empty string.';
        }
        // A select only: on a text setting the editor would open on the first keystroke.
        $open_on = isset( $editor['open_on'] ) && is_string( $editor['open_on'] ) && $editor['open_on'] !== $editor['field'] ? self::field( $fields, $editor['open_on'] ) : null;
        if ( isset( $editor['open_on'] ) && ( ! $open_on || Field::SELECT !== $open_on->type() ) ) {
            return '"editor" "open_on" must be another select setting of this action.';
        }
        return is_callable( $editor['url'] ?? null ) ? null : '"editor" "url" must be a callable.';
    }

    /**
     * @param Field[] $fields
     * @param string  $key
     */
    private static function field( array $fields, string $key ): ?Field {
        foreach ( $fields as $field ) {
            if ( $field->key() === $key ) {
                return $field;
            }
        }
        return null;
    }

    /**
     * Normalized template args, or null when refused. The chain is checked when the registry is built (`TemplateCheck`).
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function template( ExtensionModule $module, string $id, array $args ): ?array {
        $what  = "template {$id}";
        $error = self::own_id_error( $module->id(), $id );
        foreach ( [ 'label', 'description' ] as $key ) {
            if ( null === $error && ( ! is_string( $args[ $key ] ?? null ) || '' === trim( $args[ $key ] ) ) ) {
                $error = "\"{$key}\" is required.";
            }
        }
        if ( null === $error && ! in_array( $args['library_category'] ?? null, self::TEMPLATE_CATEGORIES, true ) ) {
            $error = '"library_category" must be one of: ' . implode( ', ', self::TEMPLATE_CATEGORIES ) . '.';
        }
        if ( null === $error && isset( $args['workflow'] ) && ( ! is_string( $args['workflow'] ) || null !== self::own_id_error( $module->id(), $args['workflow'] ) ) ) {
            $error = "\"workflow\" must start with \"{$module->id()}_\" and be 3–64 lowercase letters, digits or underscores.";
        }
        if ( null === $error && isset( $args['created'] ) && ( ! is_string( $args['created'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args['created'] ) ) ) {
            $error = '"created" must be a date, YYYY-MM-DD.';
        }
        if ( null === $error && isset( $args['before'] ) && ( ! is_array( $args['before'] ) || count( array_filter( $args['before'], 'is_string' ) ) !== count( $args['before'] ) ) ) {
            $error = '"before" must be a list of strings.';
        }
        if ( null === $error && ( ! is_array( $args['steps'] ?? null ) || ! $args['steps'] ) ) {
            $error = '"steps" must be a list of steps, the trigger first.';
        }
        if ( null !== $error ) {
            self::refuse( $module->id(), $what, $error );
            return null;
        }
        self::unknown_keys( $module->id(), $what, $args, self::TEMPLATE_KEYS );
        return [
            'workflow' => $args['workflow'] ?? $id,
            'created'  => $args['created'] ?? '',
            'before'   => array_values( $args['before'] ?? [] ),
        ] + $args;
    }

    /**
     * Normalized feature args, or null when refused.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function feature( ExtensionModule $module, string $id, array $args ): ?array {
        $error    = self::own_id_error( $module->id(), $id );
        $triggers = $args['triggers'] ?? null;
        if ( null === $error && ( ! is_string( $args['label'] ?? null ) || '' === trim( $args['label'] ) ) ) {
            $error = '"label" is required.';
        }
        if ( null === $error && ( ! is_array( $triggers ) || ! $triggers || array_values( $triggers ) !== $triggers || count( array_filter( $triggers, fn( $id ) => is_string( $id ) && '' !== trim( $id ) ) ) !== count( $triggers ) ) ) {
            $error = '"triggers" must be a list of trigger ids.';
        }
        foreach ( [ 'settings_url', 'docs_url' ] as $key ) {
            if ( null === $error && isset( $args[ $key ] ) && ! is_string( $args[ $key ] ) ) {
                $error = "\"{$key}\" must be a URL.";
            }
        }
        $ideas = $args['ideas'] ?? [];
        if ( null === $error && ( ! is_array( $ideas ) || count( $ideas ) > 3 || count( array_filter( $ideas, fn( $idea ) => is_string( $idea ) && '' !== trim( $idea ) ) ) !== count( $ideas ) ) ) {
            $error = '"ideas" must be a list of at most 3 lines.';
        }
        $error = $error ?? self::callable_error( $args, [], [ 'draft' ] );
        if ( null !== $error ) {
            self::refuse( $module->id(), "feature {$id}", $error );
            return null;
        }
        self::unknown_keys( $module->id(), "feature {$id}", $args, self::FEATURE_KEYS );
        return [
            'label'        => $args['label'],
            'triggers'     => array_values( array_unique( $triggers ) ),
            'settings_url' => $args['settings_url'] ?? '',
            'draft'        => $args['draft'] ?? null,
            'ideas'        => array_values( $ideas ),
            'docs_url'     => $args['docs_url'] ?? '',
        ];
    }

    /**
     * Normalized segment template args, or null when refused. Its rules are checked when the templates are read.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function segment_template( ExtensionModule $module, string $id, array $args ): ?array {
        $error = self::own_id_error( $module->id(), $id );
        if ( null === $error && ( ! is_string( $args['label'] ?? null ) || '' === trim( $args['label'] ) ) ) {
            $error = '"label" is required.';
        }
        if ( null === $error && isset( $args['description'] ) && ! is_string( $args['description'] ) ) {
            $error = '"description" must be text.';
        }
        if ( null === $error && ! in_array( $args['match'] ?? 'all', [ 'all', 'any' ], true ) ) {
            $error = '"match" must be "all" or "any".';
        }
        $rules = $args['rules'] ?? null;
        if ( null === $error && ( ! is_array( $rules ) || ! $rules || array_values( $rules ) !== $rules || count( array_filter( $rules, 'is_array' ) ) !== count( $rules ) ) ) {
            $error = '"rules" must be a list of rules.';
        }
        if ( null !== $error ) {
            self::refuse( $module->id(), "segment template {$id}", $error );
            return null;
        }
        self::unknown_keys( $module->id(), "segment template {$id}", $args, self::SEGMENT_TEMPLATE_KEYS );
        return [
            'label'       => $args['label'],
            'description' => $args['description'] ?? '',
            'match'       => $args['match'] ?? 'all',
            'rules'       => $rules,
        ];
    }

    /**
     * Normalized data item args, or null when refused.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     */
    public static function data_item( ExtensionModule $module, string $id, array $args ): ?array {
        $what  = "data item {$id}";
        $error = self::own_id_error( $module->id(), $id );
        foreach ( [ 'label', 'description' ] as $key ) {
            if ( null === $error && ( ! is_string( $args[ $key ] ?? null ) || '' === trim( $args[ $key ] ) ) ) {
                $error = "\"{$key}\" is required.";
            }
        }
        if ( null === $error && isset( $args['icon'] ) && ! in_array( $args['icon'], StepIcons::NAMES, true ) ) {
            $error = '"icon" must be a name from YayMatik\'s step icon list.';
        }
        if ( null === $error && in_array( $id, self::item_ids(), true ) ) {
            $error = "Data item id \"{$id}\" is already taken.";
        }
        $error  = $error ?? self::callable_error( $args, [ 'load' ], [] );
        $fields = null === $error ? self::data_field_defs( $module, $id, $args['fields'] ?? [], false ) : null;
        if ( null === $error && isset( $args['sample'] ) && ! is_array( $args['sample'] ) ) {
            $error = '"sample" must be field => value.';
        }
        $error = $error ?? ( is_string( $fields ) ? $fields : null );
        if ( null !== $error ) {
            self::refuse( $module->id(), $what, $error );
            return null;
        }
        self::unknown_keys( $module->id(), $what, $args, self::DATA_ITEM_KEYS );
        return [ 'fields' => $fields ] + $args;
    }

    /**
     * Field definitions to add to a data item, or null when refused.
     *
     * @param ExtensionModule $module
     * @param string          $item
     * @param mixed           $fields
     */
    public static function data_fields( ExtensionModule $module, string $item, $fields ): ?array {
        $what  = "data fields {$item}";
        $error = in_array( $item, self::item_ids(), true ) || isset( $module->data_items()[ $item ] ) ? null : "Unknown data item \"{$item}\".";
        $defs  = null === $error ? self::data_field_defs( $module, $item, $fields, true ) : null;
        $error = $error ?? ( is_string( $defs ) ? $defs : null );
        if ( null !== $error ) {
            self::refuse( $module->id(), $what, $error );
            return null;
        }
        return $defs;
    }

    /**
     * Whether the module may declare this category; refused with a diagnostic otherwise.
     *
     * @param ExtensionModule $module
     * @param string          $id
     * @param string          $label
     */
    public static function category( ExtensionModule $module, string $id, string $label ): bool {
        $error = self::own_id_error( $module->id(), $id ) ?? ( '' === trim( $label ) ? 'A category needs a label.' : null );
        if ( null !== $error ) {
            self::refuse( $module->id(), "category {$id}", $error );
            return false;
        }
        return true;
    }

    /**
     * A call made after `yaymatik_register` has run.
     *
     * @param string $module
     * @param string $what
     */
    public static function too_late( string $module, string $what ): void {
        self::refuse( $module, $what, 'Called after yaymatik_register has run; register inside its callback.' );
    }

    /**
     * Records why a declaration was refused; also `_doing_it_wrong()` under WP_DEBUG.
     *
     * @param string $module
     * @param string $what
     * @param string $message
     */
    public static function refuse( string $module, string $what, string $message ): void {
        Diagnostics::record( $module, $what, $message );
        self::doing_it_wrong( "{$module}, {$what}: {$message}" );
    }

    /**
     * @param string   $id
     * @param array    $args
     * @param string[] $taken
     */
    private static function module_error( string $id, array $args, array $taken ): ?string {
        if ( ! preg_match( self::ID, $id ) ) {
            return 'A module id is 3–64 lowercase letters, digits or underscores, starting with a letter.';
        }
        if ( in_array( $id, self::RESERVED, true ) ) {
            return "\"{$id}\" is reserved for YayMatik.";
        }
        if ( in_array( $id, $taken, true ) ) {
            return "Module id \"{$id}\" is already taken by another module.";
        }
        if ( ! is_string( $args['label'] ?? null ) || '' === trim( $args['label'] ) ) {
            return 'A module needs a label.';
        }
        if ( isset( $args['privacy_subjects'] ) && ! is_callable( $args['privacy_subjects'] ) ) {
            return '"privacy_subjects" must be a callable.';
        }
        if ( isset( $args['requires_api'] ) && ! self::api_met( $args['requires_api'] ) ) {
            return 'Needs YayMatik with Extension API ' . ( is_scalar( $args['requires_api'] ) ? (string) $args['requires_api'] : '?' ) . '.';
        }
        return null;
    }

    /**
     * Same MAJOR, and a MINOR not newer than ours.
     *
     * @param mixed $required
     */
    private static function api_met( $required ): bool {
        if ( ! is_string( $required ) || ! preg_match( '/^(\d+)\.(\d+)(\.\d+)?$/', $required, $want ) ) {
            return false;
        }
        list( $major, $minor ) = array_map( 'intval', explode( '.', YayMatik::API_VERSION ) );
        return (int) $want[1] === $major && (int) $want[2] <= $minor;
    }

    /**
     * @param ExtensionModule $module
     * @param string          $id
     * @param array           $args
     * @param string[]        $categories Core categories of the kind.
     */
    private static function step_error( ExtensionModule $module, string $id, array $args, array $categories ): ?string {
        $error = self::own_id_error( $module->id(), $id );
        if ( null !== $error ) {
            return $error;
        }
        foreach ( [ 'label', 'description' ] as $key ) {
            if ( ! is_string( $args[ $key ] ?? null ) || '' === trim( $args[ $key ] ) ) {
                return "\"{$key}\" is required.";
            }
        }
        if ( isset( $args['icon'] ) && ! in_array( $args['icon'], StepIcons::NAMES, true ) ) {
            return '"icon" must be a name from YayMatik\'s step icon list.';
        }
        if ( isset( $args['category'] ) && ! in_array( $args['category'], $categories, true ) && ! isset( $module->categories()[ $args['category'] ] ) ) {
            return '"category" must be a core category or one this module declared first.';
        }
        if ( isset( $args['summary'] ) && ! is_string( $args['summary'] ) ) {
            return '"summary" must be a string.';
        }
        return self::callable_error( $args, [], [ 'validate', 'setup_issue' ] );
    }

    /**
     * Records each placeholder in `summary`, `result` or a `required` message other than the allowed ones; the text stays as written.
     *
     * @param string $module
     * @param string $what
     * @param array  $args
     */
    private static function check_placeholders( string $module, string $what, array $args ): void {
        $texts = [
            [ '"summary"', $args['summary'] ?? '', '/^config\.[a-z_][a-z0-9_]*$/', '{{ config.<field> }}' ],
            [ '"result"', $args['result'] ?? '', '/^(output|config)\.[a-z_][a-z0-9_]*$/', '{{ output.<key> }} or {{ config.<field> }}' ],
        ];
        foreach ( $args['settings'] ?? [] as $key => $field ) {
            $texts[] = [ "Setting \"{$key}\": \"required\"", is_string( $field['required'] ?? null ) ? $field['required'] : '', '/^step$/', '{{ step }}' ];
        }
        $template = new Template();
        foreach ( $texts as list( $label, $text, $pattern, $allowed ) ) {
            foreach ( $template->placeholders( $text ) as $name ) {
                if ( ! preg_match( $pattern, $name ) ) {
                    $message = $label . ': {{ ' . $name . ' }} isn\'t a placeholder; use ' . $allowed . '. Kept as written.';
                    Diagnostics::record( $module, $what, $message );
                    self::doing_it_wrong( "{$module}, {$what}: {$message}" );
                }
            }
        }
    }

    /**
     * @param string $module
     * @param string $id
     */
    private static function own_id_error( string $module, string $id ): ?string {
        if ( ! preg_match( self::ID, $id ) || 0 !== strpos( $id, $module . '_' ) ) {
            return "An id must start with \"{$module}_\" and be 3–64 lowercase letters, digits or underscores.";
        }
        return null;
    }

    /**
     * @param array  $args
     * @param string $key
     * @param bool   $required
     */
    private static function list_error( array $args, string $key, bool $required ): ?string {
        if ( ! isset( $args[ $key ] ) ) {
            return $required ? "\"{$key}\" is required." : null;
        }
        $list = $args[ $key ];
        return is_array( $list ) && array_values( $list ) === $list && count( array_filter( $list, 'is_string' ) ) === count( $list )
            ? null
            : "\"{$key}\" must be a list of ids.";
    }

    /**
     * @param string[] $needs
     */
    private static function items_error( array $needs ): ?string {
        $unknown = array_diff( $needs, self::item_ids() );
        return $unknown ? 'Unknown data item in "needs": ' . implode( ', ', $unknown ) . '.' : null;
    }

    /**
     * @param array    $args
     * @param string[] $required
     * @param string[] $optional
     */
    private static function callable_error( array $args, array $required, array $optional ): ?string {
        foreach ( $required as $key ) {
            if ( ! is_callable( $args[ $key ] ?? null ) ) {
                return "\"{$key}\" must be a callable.";
            }
        }
        foreach ( $optional as $key ) {
            if ( isset( $args[ $key ] ) && ! is_callable( $args[ $key ] ) ) {
                return "\"{$key}\" must be a callable.";
            }
        }
        return null;
    }

    /**
     * Core fields from `key => [ type, label, … ]` (§4.1), or why they were refused.
     *
     * @param string $module
     * @param mixed  $settings
     * @return Field[]|string
     */
    private static function settings( string $module, $settings ) {
        if ( ! is_array( $settings ) ) {
            return '"settings" must be key => field array.';
        }
        $built = [];
        foreach ( $settings as $key => $field ) {
            if ( ! is_string( $key ) || ! preg_match( self::KEY, $key ) ) {
                return "Setting key \"{$key}\" must be lowercase letters, digits or underscores.";
            }
            $core = is_array( $field ) ? self::core_field( $module, $key, $field ) : "Setting \"{$key}\" must be an array.";
            if ( is_string( $core ) ) {
                return $core;
            }
            $built[] = $core;
        }
        return $built;
    }

    /**
     * @param string $module
     * @param string $key
     * @param array  $field
     * @return Field|string
     */
    private static function core_field( string $module, string $key, array $field ) {
        $type  = $field['type'] ?? null;
        $label = $field['label'] ?? null;
        if ( ! is_string( $type ) || ! isset( self::FIELD_TYPES[ $type ] ) ) {
            return "Setting \"{$key}\" needs a \"type\" from: " . implode( ', ', array_keys( self::FIELD_TYPES ) ) . '.';
        }
        if ( ! is_string( $label ) || '' === trim( $label ) ) {
            return "Setting \"{$key}\" needs a \"label\".";
        }
        $args  = [ $key, $label ];
        $extra = self::FIELD_TYPES[ $type ];
        if ( '' !== $extra ) {
            $value = $field[ $extra ] ?? null;
            if ( 'text' === $extra ? ! is_string( $value ) : ! is_array( $value ) && ! is_callable( $value ) ) {
                return "Setting \"{$key}\" needs \"{$extra}\".";
            }
            $args[] = 'text' !== $extra && is_callable( $value ) ? self::guarded_options( $module, $value ) : $value;
        }
        $core = Field::$type( ...$args );
        if ( ! empty( $field['required'] ) ) {
            $core->required( is_string( $field['required'] ) ? $field['required'] : '' );
        }
        if ( true === ( $field['variables'] ?? false ) ) {
            $core->variables();
        }
        foreach ( [ 'help', 'placeholder' ] as $text ) {
            if ( isset( $field[ $text ] ) ) {
                $core->$text( (string) $field[ $text ] );
            }
        }
        foreach ( [ 'min', 'max' ] as $limit ) {
            if ( isset( $field[ $limit ] ) ) {
                if ( ! is_int( $field[ $limit ] ) && ! is_float( $field[ $limit ] ) ) {
                    return "Setting \"{$key}\": \"{$limit}\" must be a number.";
                }
                $core->$limit( $field[ $limit ] );
            }
        }
        if ( array_key_exists( 'default', $field ) ) {
            $core->default( $field['default'] );
        }
        if ( isset( $field['show_if'] ) ) {
            if ( ! is_array( $field['show_if'] ) || 1 !== count( $field['show_if'] ) || ! is_string( key( $field['show_if'] ) ) ) {
                return "Setting \"{$key}\": \"show_if\" must be [ setting => value ].";
            }
            $core->show_if( key( $field['show_if'] ), current( $field['show_if'] ) );
        }
        return $core;
    }

    /**
     * @param ExtensionModule $module
     * @param string          $item
     * @param mixed           $fields
     * @param bool            $prefixed Keys must start with the module id (fields on another item).
     * @return array|string
     */
    private static function data_field_defs( ExtensionModule $module, string $item, $fields, bool $prefixed ) {
        if ( ! is_array( $fields ) ) {
            return '"fields" must be key => field array.';
        }
        $defs = [];
        foreach ( $fields as $key => $field ) {
            $key = (string) $key;
            if ( $prefixed && 0 !== strpos( $key, $module->id() . '_' ) ) {
                return "Field key \"{$key}\" must start with \"{$module->id()}_\".";
            }
            $def = FieldAdapter::field( $module->id(), $item, $key, $field );
            if ( is_string( $def ) ) {
                return $def;
            }
            self::unknown_keys( $module->id(), "field {$item}.{$key}", $field, self::DATA_FIELD_KEYS );
            $defs[ $key ] = $def;
        }
        return $defs;
    }

    /**
     * Fact definitions, or why they were refused.
     *
     * @param ExtensionModule $module
     * @param mixed           $facts
     * @return array|string
     */
    private static function facts( ExtensionModule $module, $facts ) {
        if ( ! is_array( $facts ) || count( $facts ) > self::MAX_FACTS ) {
            return '"facts" must be key => [ label, type ], at most ' . self::MAX_FACTS . '.';
        }
        $defs = [];
        foreach ( $facts as $key => $fact ) {
            $key = (string) $key;
            if ( '_id' === substr( $key, -3 ) || RefMap::EMAIL === $key || in_array( $key, array_merge( self::FIRED_ITEMS, array_keys( $module->data_items() ) ), true ) ) {
                return "Fact key \"{$key}\" is a payload id key, \"email\" or a data item id.";
            }
            $def = FieldAdapter::fact( $module->id(), $key, $fact );
            if ( is_string( $def ) ) {
                return $def . ' Facts are one value: ' . implode( ', ', FieldAdapter::SCALAR_TYPES ) . '.';
            }
            $defs[ $key ] = $def;
        }
        return $defs;
    }

    /** @return string[] Ids of the data items of the class-based modules, read once. */
    private static function item_ids(): array {
        self::$items = self::$items ?? array_keys( DataRegistry::items() );
        return self::$items;
    }

    /**
     * Core outputs, or why they were refused.
     *
     * @param string $module
     * @param mixed  $outputs
     * @return array|string
     */
    private static function outputs( string $module, $outputs ) {
        if ( ! is_array( $outputs ) ) {
            return '"outputs" must be key => [ label, type ].';
        }
        $built = [];
        foreach ( $outputs as $key => $output ) {
            $type = is_array( $output ) ? FieldAdapter::type( $output ) : null;
            if ( ! is_string( $key ) || ! preg_match( self::KEY, $key ) || ! is_string( $output['label'] ?? null ) || ! $type ) {
                return "Output \"{$key}\" must be lowercase key => [ label, type ], with a known type name.";
            }
            // Core stores an email's delivery status under this key of the step's output.
            if ( 'delivery' === $key ) {
                return 'Output "delivery" is reserved for YayMatik.';
            }
            if ( isset( $output['display'] ) && ! is_callable( $output['display'] ) ) {
                return "Output \"{$key}\": \"display\" must be a callable.";
            }
            $built[ $key ] = [
                'label' => $output['label'],
                'type'  => $type,
            ];
            if ( isset( $output['display'] ) ) {
                $built[ $key ]['display'] = self::guarded_display( $module, $key, $output['display'] );
            }
            if ( true === ( $output['block'] ?? false ) ) {
                $built[ $key ]['block'] = true;
            }
            if ( isset( $output['options'] ) ) {
                $built[ $key ]['options'] = is_callable( $output['options'] ) ? self::guarded_options( $module, $output['options'] ) : (array) $output['options'];
            }
        }
        return $built;
    }

    /**
     * An output's display text, its HTML cleaned as a data field's; '' when it throws.
     *
     * @param string   $module
     * @param string   $key
     * @param callable $display
     */
    private static function guarded_display( string $module, string $key, callable $display ): callable {
        return fn( array $outputs, bool $html ) => Guard::call(
            $module,
            "output {$key}",
            function () use ( $display, $outputs, $html ) {
                $text = (string) $display( $outputs, $html );
                return $html ? wp_kses_post( $text ) : $text;
            },
            fn() => ''
        );
    }

    /**
     * @param string   $module
     * @param callable $options
     */
    private static function guarded_options( string $module, callable $options ): callable {
        return fn() => Guard::call( $module, 'options', fn() => (array) $options(), fn() => [] );
    }

    /**
     * @param string   $module
     * @param string   $what
     * @param array    $args
     * @param string[] $known
     */
    private static function unknown_keys( string $module, string $what, array $args, array $known ): void {
        $unknown = array_diff( array_keys( $args ), $known );
        if ( $unknown ) {
            $message = 'Unknown keys ignored: ' . implode( ', ', $unknown ) . '.';
            Diagnostics::note( $module, $what, $message );
            self::doing_it_wrong( "{$module}, {$what}: {$message}" );
        }
    }

    /**
     * @param string $message
     */
    private static function doing_it_wrong( string $message ): void {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( '_doing_it_wrong' ) ) {
            _doing_it_wrong( 'yaymatik_register', esc_html( $message ), esc_html( YayMatik::API_VERSION ) );
        }
    }
}
