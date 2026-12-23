<?php
namespace YayMatik\Workflow\Core\Email;

use YayMatik\Workflow\Core\Data\Values;

defined( 'ABSPATH' ) || exit;

/**
 * A step that sends an email: Preview, Send test and run detail read this, not step ids.
 */
interface EmailStep {

    public const AUDIENCE_CUSTOMER = 'customer';

    public const AUDIENCE_STAFF = 'staff';

    public const MODE_PREVIEW = 'preview';

    public const MODE_TEST = 'test';

    /** A run's send, a test run's too. */
    public const MODE_SEND = 'send';

    /** `customer`: unsubscribe link and headers; `staff`: neither. */
    public function email_audience(): string;

    /**
     * The email as it goes out.
     *
     * @param array  $config
     * @param Values $values
     * @param string $mode        A MODE_ constant; List-Unsubscribe goes only on a send.
     * @param string $unsubscribe The link (`#` in Preview and Send test); '' = none: a staff email, or a transactional-only workflow.
     * @return array [ 'subject', 'heading', 'body' (HTML), 'headers', 'raw' (bool: sent as built, no WooCommerce styles inlined) ]
     */
    public function compose_email( array $config, Values $values, string $mode, string $unsubscribe ): array;

    /**
     * Who it goes to, as Preview shows it.
     *
     * @param array  $config
     * @param Values $values
     */
    public function email_recipient( array $config, Values $values ): string;

    /**
     * Whether the recipient is an address typed in the step, with no variable: only that one skips opt-in.
     *
     * @param array $config
     */
    public function email_recipient_typed( array $config ): bool;
}
