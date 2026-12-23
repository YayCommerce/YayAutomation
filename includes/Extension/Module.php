<?php
namespace YayMatik\Extension;

use YayMatik\Workflow\Extension\Register\ExtensionModule;

defined( 'ABSPATH' ) || exit;

/** A plugin's module, which adds its steps, data and templates. A refused module accepts every call and does nothing. */
final class Module {

    /** @var ExtensionModule|null Null when refused. */
    private $module;

    /**
     * @param ExtensionModule|null $module
     */
    private function __construct( ?ExtensionModule $module ) {
        $this->module = $module;
    }

    /** Whether core accepted the module. */
    public function ok(): bool {
        return null !== $this->module;
    }

    /**
     * Adds a trigger. It returns false when the trigger is refused.
     *
     * @param string $id
     * @param array  $args
     */
    public function trigger( string $id, array $args ): bool {
        return $this->module ? $this->module->add_trigger( $id, $args ) : false;
    }

    /**
     * Adds an action. It returns false when the action is refused.
     *
     * @param string $id
     * @param array  $args
     */
    public function action( string $id, array $args ): bool {
        return $this->module ? $this->module->add_action( $id, $args ) : false;
    }

    /**
     * Adds a new data item: an object that triggers provide and fields read.
     *
     * @param string $id
     * @param array  $args
     */
    public function data_item( string $id, array $args ): bool {
        return $this->module ? $this->module->add_data_item( $id, $args ) : false;
    }

    /**
     * Adds fields to a data item, for use in conditions and merge tags.
     *
     * @param string $item_id
     * @param array  $fields
     */
    public function data_fields( string $item_id, array $fields ): bool {
        return $this->module ? $this->module->add_data_fields( $item_id, $fields ) : false;
    }

    /**
     * Adds a ready-made workflow to Browse templates.
     *
     * @param string $id
     * @param array  $args
     */
    public function template( string $id, array $args ): bool {
        return $this->module ? $this->module->add_template( $id, $args ) : false;
    }

    /**
     * Adds a ready-made group of customers to YayMatik Pro's segment templates.
     *
     * @param string $id
     * @param array  $args
     */
    public function segment_template( string $id, array $args ): bool {
        return $this->module ? $this->module->add_segment_template( $id, $args ) : false;
    }

    /**
     * Declares one of the plugin's own automations that a workflow can take over (`YayMatik::is_replaced()`).
     *
     * @param string $id
     * @param array  $args
     */
    public function feature( string $id, array $args ): bool {
        return $this->module ? $this->module->add_feature( $id, $args ) : false;
    }

    /**
     * Adds a section to the step picker for this module's steps.
     *
     * @param string $id
     * @param string $label
     */
    public function category( string $id, string $label ): bool {
        return $this->module ? $this->module->add_category( $id, $label ) : false;
    }
}
