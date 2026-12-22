<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;

defined( 'ABSPATH' ) || exit;

/** What erase blanks besides the email in a run it handles: Set variable text, free-text rule values, a called run's text inputs. */
final class RunScrub {

    private const DELETED = '[deleted]';

    /** Rule fields whose values stay: numbers and money, yes/no, dates, keys. */
    private const KEPT_TYPES = [ DataItem::TYPE_NUMBER, DataItem::TYPE_BOOLEAN, DataItem::TYPE_DATE, DataItem::TYPE_ENUM, DataItem::TYPE_LIST ];

    /**
     * Whether a step row is a Set variable that holds text. Read from the row's own settings, not the graph: a deleted
     * workflow's runs stay without their versions.
     *
     * @param mixed $input The row's decoded input.
     */
    public static function is_text_variable( $input ): bool {
        if ( ! is_array( $input ) ) {
            return false;
        }
        $config = array_diff_key( $input, [ RunStepStore::ITEM_KEY => true ] );
        $keys   = array_keys( $config );
        sort( $keys );
        return [ 'name', 'type', 'value' ] === $keys && 'text' === $config['type'];
    }

    /**
     * A step row's input and output: a text Set variable's value, and rule values.
     *
     * @param string $input  JSON.
     * @param string $output JSON.
     * @return string[] [ input, output ], unchanged strings when nothing was blanked.
     */
    public static function step( string $input, string $output ): array {
        $decoded = json_decode( $input, true );
        $text    = self::is_text_variable( $decoded );
        $input   = self::rewrite( $input, fn( $value, bool &$changed ) => self::walk( $value, $changed ) );
        $output  = self::rewrite(
            $output,
            function ( $value, bool &$changed ) use ( $text ) {
                if ( $text && is_array( $value ) && array_key_exists( 'value', $value ) ) {
                    $value['value'] = self::blank( $value['value'], $changed );
                }
                return self::walk( $value, $changed );
            }
        );
        return [ $input, $output ];
    }

    /**
     * A run's scope: the text Set variables' `steps.<id>.value`, and rule values (a Get data descriptor's filters).
     *
     * @param string        $scope      JSON.
     * @param string[]      $text_steps Step ids of the run's text Set variables.
     * @param string[]|null $only       Rule values only in these steps' values; null: anywhere in the scope.
     */
    public static function scope( string $scope, array $text_steps, ?array $only = null ): string {
        return self::rewrite(
            $scope,
            function ( $value, bool &$changed ) use ( $text_steps, $only ) {
                foreach ( $text_steps as $step_id ) {
                    if ( is_array( $value['steps'][ $step_id ] ?? null ) && array_key_exists( 'value', $value['steps'][ $step_id ] ) ) {
                        $value['steps'][ $step_id ]['value'] = self::blank( $value['steps'][ $step_id ]['value'], $changed );
                    }
                }
                if ( null === $only ) {
                    return self::walk( $value, $changed );
                }
                foreach ( $only as $step_id ) {
                    if ( isset( $value['steps'][ $step_id ] ) ) {
                        $value['steps'][ $step_id ] = self::walk( $value['steps'][ $step_id ], $changed );
                    }
                }
                return $value;
            }
        );
    }

    /**
     * A called run's text inputs (`trigger.<key>`); numbers, yes/no and email addresses stay, as an address is
     * erased only when it is the person's.
     *
     * @param string $scope JSON.
     */
    public static function inputs( string $scope ): string {
        return self::rewrite(
            $scope,
            function ( $value, bool &$changed ) {
                foreach ( is_array( $value['trigger'] ?? null ) ? $value['trigger'] : [] as $key => $input ) {
                    if ( is_string( $input ) && ! is_email( $input ) ) {
                        $value['trigger'][ $key ] = self::blank( $input, $changed );
                    }
                }
                return $value;
            }
        );
    }

    /**
     * The JSON again only when something was blanked, so an untouched row keeps its exact bytes.
     *
     * @param string   $json
     * @param callable $edit fn( mixed $value, bool &$changed ): mixed.
     */
    private static function rewrite( string $json, callable $edit ): string {
        $value = json_decode( $json, true );
        if ( ! is_array( $value ) ) {
            return $json;
        }
        $changed = false;
        $value   = $edit( $value, $changed );
        return $changed ? (string) wp_json_encode( $value ) : $json;
    }

    /**
     * Every `rules` list, at any depth: Condition, Switch cases, Get data and its descriptor; groups too.
     *
     * @param mixed $value
     * @param bool  $changed
     * @return mixed
     */
    private static function walk( $value, bool &$changed ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        foreach ( $value as $key => $item ) {
            if ( 'rules' !== $key || ! is_array( $item ) ) {
                $value[ $key ] = self::walk( $item, $changed );
                continue;
            }
            foreach ( $item as $index => $rule ) {
                $value[ $key ][ $index ] = self::rule( $rule, $changed );
            }
        }
        return $value;
    }

    /**
     * Blanks a rule's value unless its field holds no free text, or it names another field.
     *
     * @param mixed $rule
     * @param bool  $changed
     * @return mixed
     */
    private static function rule( $rule, bool &$changed ) {
        if ( ! is_array( $rule ) ) {
            return $rule;
        }
        if ( is_array( $rule['rules'] ?? null ) ) {
            return self::walk( $rule, $changed );
        }
        if ( ! array_key_exists( 'value', $rule ) || 'variable' === ( $rule['valueType'] ?? '' ) ) {
            return $rule;
        }
        // An unknown field (a trigger fact, a step output) is blanked: over-erasing is the safe side.
        $field = DataRegistry::field( (string) ( $rule['field'] ?? '' ) );
        if ( $field && in_array( $field['type'] ?? '', self::KEPT_TYPES, true ) ) {
            return $rule;
        }
        $rule['value'] = self::blank( $rule['value'], $changed );
        return $rule;
    }

    /**
     * Text, or each text of a list, as `[deleted]`; numbers and booleans stay.
     *
     * @param mixed $value
     * @param bool  $changed
     * @return mixed
     */
    private static function blank( $value, bool &$changed ) {
        if ( is_string( $value ) && '' !== $value && self::DELETED !== $value ) {
            $changed = true;
            return self::DELETED;
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[ $key ] = self::blank( $item, $changed );
            }
        }
        return $value;
    }
}
