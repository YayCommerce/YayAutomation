<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Data\ListSources;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/** Runs its body once per item of a list, a page at a time; `foreach` is a reserved word, hence the class name. */
class ForEachItem extends Action implements Container {

    public const ID = 'for_each';

    public const DONE = 'done';

    /** Items read at a time; the state keeps one page. */
    public const PAGE_SIZE = 50;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'For each', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Run the steps inside once for each item of a list.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'repeat';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::select( 'source', __( 'List', 'yaymatik-automation-for-woocommerce' ), fn() => array_map( fn( array $path ) => $path['label'], ListSources::paths() ) )
                /* translators: {{ step }}: step name, e.g. "For each"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a list.', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'For a list of orders or customers, Order and Customer inside the loop mean each item’s. To use the trigger’s order, put the step after the loop.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    /**
     * A Get data step's list isn't one of the select's fixed options.
     *
     * @param array $config
     */
    public function validate( array $config ) {
        return null !== Lists::parse( $config['source'] ) ? true : parent::validate( $config );
    }

    public function summary(): string {
        return '{{ config.source }}';
    }

    public function handles( array $config ): array {
        return [
            Container::BODY => __( 'Each item', 'yaymatik-automation-for-woocommerce' ),
            self::DONE      => __( 'After the last item', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    public function outputs( array $config ): array {
        return [
            'count' => [
                'label' => __( 'Items done', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::from_condition_type( DataItem::TYPE_NUMBER ),
            ],
        ];
    }

    /**
     * The list's data item must be one the trigger gives; a Get data list must come from a step above.
     *
     * @param array       $config
     * @param array       $available
     * @param FieldSource $fields
     * @param callable    $variables
     */
    public function context_error( array $config, array $available, FieldSource $fields, callable $variables ): ?\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the parent's signature.
        if ( null !== Lists::parse( $config['source'] ) ) {
            return in_array( $config['source'], $fields->lists(), true ) ? null : $this->invalid( Messages::get( 'forEachList' ), 'source' );
        }
        $item = DataRegistry::item_of( $config['source'] );
        if ( '' === $config['source'] || in_array( $item, $available, true ) ) {
            return null;
        }
        $data = DataRegistry::items()[ $item ] ?? null;
        return $this->invalid( Messages::missing_data( $item, $data ? $data->label() : $item ), 'source' );
    }

    public function has_effects(): bool {
        return false;
    }

    /**
     * The Executor runs a container through `next()`; this is its result when the list is empty.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        return StepResult::ok( [ 'count' => 0 ], self::DONE );
    }

    public function next( Scope $scope, array $config, ?array $state ): ?array {
        if ( null !== $state && $state['at'] + 1 < count( $state['items'] ) ) {
            return array_merge(
                $state,
                [
                    'at'   => $state['at'] + 1,
                    'read' => false,
                ]
            );
        }
        if ( null !== $state && null === $state['cursor'] ) {
            return null;
        }
        $source = ListSources::from( $scope, $config['source'] );
        if ( ! $source ) {
            /* translators: %s: the list's path, e.g. order.items */
            throw new \RuntimeException( esc_html( sprintf( __( 'The list “%s” can’t be read here.', 'yaymatik-automation-for-woocommerce' ), $config['source'] ) ) );
        }
        $page = $source->page( null === $state ? null : (string) $state['cursor'], self::PAGE_SIZE );
        if ( ! $page['items'] ) {
            return null;
        }
        return [
            'items'  => array_map( fn( Ref $ref ) => $ref->to_json(), $page['items'] ),
            'at'     => 0,
            'cursor' => $page['cursor'],
            'read'   => null !== $state,
        ];
    }

    public function item_type( array $config ): ?string {
        return ListSources::item_of( (string) ( $config['source'] ?? '' ) );
    }

    public function item( array $state ): ?Ref {
        return Ref::from_json( $state['items'][ $state['at'] ] ?? null );
    }

    public function batch_read( array $state ): bool {
        return ! empty( $state['read'] ) && 0 === $state['at'];
    }
}
