<?php
namespace YayMatik\Workflow\Core\Definition;

defined( 'ABSPATH' ) || exit;

/** A workflow's settings: the JSON in `workflows.settings`, read as `{ runLimit: { perHour, perDay } }`. */
final class WorkflowSettings {

    public const LIMIT_MAX = 100000;

    /**
     * The stored JSON as the complete shape; anything unreadable or out of range is no limit.
     *
     * @param mixed $json The column.
     * @return array{runLimit: array{perHour: int|null, perDay: int|null}}
     */
    public static function read( $json ): array {
        $stored = json_decode( is_string( $json ) ? $json : '', true );
        $limit  = is_array( $stored ) && is_array( $stored['runLimit'] ?? null ) ? $stored['runLimit'] : [];
        return [
            'runLimit' => [
                'perHour' => self::limit( $limit['perHour'] ?? null ),
                'perDay'  => self::limit( $limit['perDay'] ?? null ),
            ],
        ];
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
