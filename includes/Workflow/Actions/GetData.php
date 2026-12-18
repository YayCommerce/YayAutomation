<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Query\Runner;
use YayMatik\Workflow\Core\Query\WpdbRunner;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a list of one kind of record: how many match, and the list itself for For each.
 * The list is a stored query, not rows: For each reads it a page at a time.
 */
abstract class GetData extends Action {

    /** Rows the panel's preview lists, and where its count stops: past it the panel says "1,000+". */
    public const PREVIEW_ROWS = 5;

    public const PREVIEW_COUNT_CAP = 1000;

    /** The list output's key: `orders`, `customers`, `products` or `coupons`. */
    abstract protected function list_key(): string;

    /** The list output's label. */
    abstract protected function list_label(): string;

    /** Outputs that add up a column over the list, besides `count`. */
    protected function totals(): array {
        return [];
    }

    /**
     * What the totals add up to.
     *
     * @param Compiler $compiler
     * @param Runner   $runner
     * @param array    $query
     */
    protected function sums( Compiler $compiler, Runner $runner, array $query ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the base adds nothing.
        return [];
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::select(
                'match',
                __( 'Match', 'yaymatik-automation-for-woocommerce' ),
                [
                    'all' => __( 'All', 'yaymatik-automation-for-woocommerce' ),
                    'any' => __( 'Any', 'yaymatik-automation-for-woocommerce' ),
                ]
            )->default( 'all' ),
            Field::rules( 'rules', __( 'Filters', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select(
                'sort',
                __( 'Order', 'yaymatik-automation-for-woocommerce' ),
                [
                    'desc' => __( 'Newest first', 'yaymatik-automation-for-woocommerce' ),
                    'asc'  => __( 'Oldest first', 'yaymatik-automation-for-woocommerce' ),
                ]
            )->default( 'desc' ),
        ];
    }

    public function summary(): string {
        return '{{ config.rules }}';
    }

    /**
     * `count`, and the list under its own key: data for For each, hidden from every text.
     *
     * @param array $config
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the same outputs for any settings.
        return [
            'count' => [
                'label' => __( 'Count', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::from_condition_type( 'number' ),
            ],
        ] + $this->totals() + [
            $this->list_key() => [
                'label'   => $this->list_label(),
                'type'    => Type::list_of( Type::entity( (string) Lists::entity_type( $this->list_key() ) ) ),
                'list'    => true,
                'display' => fn() => '',
            ],
        ];
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config = is_array( $config ) ? $config : [];
        $clean  = self::criteria()->sanitize( $config );
        // A rule with no data yet is a form's blank row, not a filter.
        $clean['rules'] = self::filled( $clean['rules'] );
        return $clean + [ 'sort' => 'asc' === ( $config['sort'] ?? '' ) ? 'asc' : 'desc' ];
    }

    public function validate( array $config ) {
        $error = self::criteria()->rules_problem( $config, FieldSource::entity( (string) Lists::entity_type( $this->list_key() ) ) );
        if ( $error ) {
            return $error;
        }
        try {
            Lists::compiler( $this->list_key() )->validate( $this->query( $config ) );
        } catch ( InvalidQuery $e ) {
            return $this->invalid( $e->getMessage(), 'rules' );
        }
        return true;
    }

    public function has_effects(): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $compiler = Lists::compiler( $this->list_key() );
        $runner   = new WpdbRunner();
        try {
            // New rows after this moment are not in the list; rows already in it are read as they are page by page.
            list( $sql, $params ) = $compiler->max_id();
            $trigger              = $scope->trigger();
            $query                = $this->query( $config ) + [
                'max_id' => (int) $runner->value( $sql, $params ),
                // A scheduled trigger's windows follow its ticks, whenever the run gets to this step.
                'as_of'  => ( $trigger ? $trigger->as_of( $scope->trigger_data() ) : null ) ?? time(),
            ];
            list( $sql, $params ) = $compiler->count( $query );
            $count                = (int) $runner->value( $sql, $params );
            $sums                 = $this->sums( $compiler, $runner, $query );
        } catch ( InvalidQuery $e ) {
            return StepResult::failed( $e->getMessage() );
        }
        return StepResult::ok(
            [ 'count' => $count ] + $sums + [ $this->list_key() => $query ]
        );
    }

    /**
     * The settings that make the stored query.
     *
     * @param array $config
     */
    protected function query( array $config ): array {
        return [
            'match' => $config['match'],
            'rules' => $config['rules'],
            'sort'  => $config['sort'],
        ];
    }

    /**
     * The rules that name a field, and the groups that still hold one.
     *
     * @param array $items
     */
    private static function filled( array $items ): array {
        $kept = [];
        foreach ( $items as $item ) {
            if ( is_array( $item['rules'] ?? null ) ) {
                $item['rules'] = self::filled( $item['rules'] );
                if ( $item['rules'] ) {
                    $kept[] = $item;
                }
            } elseif ( '' !== (string) ( $item['field'] ?? '' ) ) {
                $kept[] = $item;
            }
        }
        return $kept;
    }

    /**
     * The first rows and a count that stops at 1,000 + 1: the panel's preview of what the step would find.
     *
     * @param array $config A sanitized, valid config.
     * @return array{rows: array, count: int}|\WP_Error
     */
    public function preview( array $config ) {
        $compiler = Lists::compiler( $this->list_key() );
        $runner   = new WpdbRunner();
        try {
            $query                = $this->query( $config );
            list( $sql, $params ) = $compiler->ids( $query, null, self::PREVIEW_ROWS );
            $ids                  = $runner->col( $sql, $params );
            list( $sql, $params ) = $compiler->capped_count( $query, self::PREVIEW_COUNT_CAP + 1 );
            $count                = (int) $runner->value( $sql, $params );
        } catch ( InvalidQuery $e ) {
            return new \WP_Error( 'yaymatik_invalid_query', $e->getMessage(), [ 'status' => 400 ] );
        }
        return [
            'rows'  => array_map(
                fn( string $id ) => [
                    'id'    => (int) $id,
                    'label' => Lists::label( $this->list_key(), (int) $id ),
                ],
                $ids
            ),
            'count' => $count,
        ];
    }

    /** The condition step whose rules the filters use: Criteria, or YayMatik Pro's. */
    private static function criteria(): Criteria {
        $step = StepRegistry::get( Criteria::ID );
        return $step instanceof Criteria ? $step : new Criteria();
    }
}
