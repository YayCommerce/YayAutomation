<?php
namespace YayMatik\Workflow\Core\Apps;

defined( 'ABSPATH' ) || exit;

/** An outside service steps sign in to, and what one of its accounts holds: one secret and some plain fields. */
abstract class AppType {

    public const KIND_API = 'api';

    abstract public function id(): string;

    abstract public function label(): string;

    /** One line on what YayMatik does with it. */
    abstract public function description(): string;

    /** A lucide icon name. */
    abstract public function icon(): string;

    /** `service` or KIND_API: the filter on the Integrations page. */
    abstract public function kind(): string;

    /** What the secret is called, e.g. "API key". */
    abstract public function secret_label(): string;

    /** @return array[] Plain fields by key: `label`, `placeholder`, `help`. */
    public function fields(): array {
        return [];
    }

    /**
     * Whether an account can sign in. Without a network call in YayMatik (the free plugin).
     *
     * @param string $secret
     * @param array  $meta
     * @return array `ok` (bool), `message`.
     */
    abstract public function check( string $secret, array $meta ): array;

    /**
     * One of the service's lists for a step's dropdown (`Field::remote()`), read with an account.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error Items: `value`, `label`, `hint`; an error says why the service refused.
     */
    public function remote_list( string $list, string $secret, array $meta ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- an app with lists reads them.
        return new \WP_Error( 'yaymatik_unknown_list', __( 'This list isn’t available.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }

    /** Shape of `AppTypeMeta` in apps/admin-page/src/routes/integrations/api/integrations.api.ts. */
    public function to_client(): array {
        $fields = [];
        foreach ( $this->fields() as $key => $field ) {
            $fields[] = [ 'key' => (string) $key ] + $field;
        }
        return [
            'id'          => $this->id(),
            'label'       => $this->label(),
            'description' => $this->description(),
            'icon'        => $this->icon(),
            'kind'        => $this->kind(),
            'secretLabel' => $this->secret_label(),
            'fields'      => $fields,
        ];
    }
}
