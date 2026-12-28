<?php
namespace YayMatik\Workflow\Core\Definition;

defined( 'ABSPATH' ) || exit;

/** A workflow's settings: the JSON in `workflows.settings`, read as `{ runLimit: { perHour, perDay }, replaces: string[], transactional: bool, template: string|null }`. */
final class WorkflowSettings {

    public const LIMIT_MAX = 100000;

    /**
     * The stored JSON as the complete shape; anything unreadable or out of range is no limit.
     *
     * @param mixed $json The column.
     * @return array{runLimit: array{perHour: int|null, perDay: int|null}, replaces: string[], transactional: bool, template: string|null}
     */
    public static function read( $json ): array {
        $stored   = json_decode( is_string( $json ) ? $json : '', true );
        $limit    = is_array( $stored ) && is_array( $stored['runLimit'] ?? null ) ? $stored['runLimit'] : [];
        $replaces = is_array( $stored ) && is_array( $stored['replaces'] ?? null ) ? $stored['replaces'] : [];
        return [
            'runLimit'      => [
                'perHour' => self::limit( $limit['perHour'] ?? null ),
                'perDay'  => self::limit( $limit['perDay'] ?? null ),
            ],
            'replaces'      => array_values( array_unique( array_filter( $replaces, fn( $key ) => is_string( $key ) && '' !== $key ) ) ),
            'transactional' => is_array( $stored ) && true === ( $stored['transactional'] ?? null ),
            // Set once, at create: the library template it was made from.
            'template'      => is_array( $stored ) && is_string( $stored['template'] ?? null ) && '' !== $stored['template'] ? $stored['template'] : null,
        ];
    }

    /**
     * The column with `transactional` set; every other key stays as it is.
     *
     * @param mixed $json
     * @param bool  $transactional
     */
    public static function with_transactional( $json, bool $transactional ): string {
        $stored                = json_decode( is_string( $json ) ? $json : '' );
        $stored                = $stored instanceof \stdClass ? $stored : new \stdClass();
        $stored->transactional = $transactional;
        return (string) wp_json_encode( $stored );
    }

    /**
     * The column with `replaces` set to these feature keys; every other key stays as it is.
     *
     * @param mixed    $json
     * @param string[] $replaces
     */
    public static function with_replaces( $json, array $replaces ): string {
        $stored           = json_decode( is_string( $json ) ? $json : '' );
        $stored           = $stored instanceof \stdClass ? $stored : new \stdClass();
        $stored->replaces = array_values( array_unique( $replaces ) );
        return (string) wp_json_encode( $stored );
    }

    /**
     * The column with `runLimit` replaced; every other key stays as it is.
     *
     * @param mixed $json      The column.
     * @param array $run_limit `perHour`, `perDay`.
     */
    public static function with_run_limit( $json, array $run_limit ): string {
        $stored = json_decode( is_string( $json ) ? $json : '' );
        // Objects, not arrays: an empty object of another key must not turn into `[]`.
        $stored           = $stored instanceof \stdClass ? $stored : new \stdClass();
        $stored->runLimit = (object) [
            'perHour' => $run_limit['perHour'],
            'perDay'  => $run_limit['perDay'],
        ];
        return (string) wp_json_encode( $stored );
    }

    /**
     * Whole number 1–LIMIT_MAX or null.
     *
     * @param mixed $value
     */
    public static function limit( $value ): ?int {
        return is_int( $value ) && $value >= 1 && $value <= self::LIMIT_MAX ? $value : null;
    }
}
