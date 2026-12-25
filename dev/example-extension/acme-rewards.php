<?php
/**
 * Plugin Name: Acme Rewards for YayMatik (example)
 * Description: Every piece of YayMatik's Extension API v1 in one imaginary loyalty plugin (docs/extension-api.md). Development only.
 * Version:     1.0.0
 * Requires Plugins: woocommerce
 * Text Domain: acme-rewards
 *
 * Acme Rewards gives customers points (user meta `acme_points`), lets them redeem rewards (post type `acme_reward`),
 * which expire (table `acme_reward_expiry`), keeps customers' birthdays and membership dates (table `acme_customer_dates`), and
 * designs emails in its own editor (post type `acme_design`). A completed order gives its customer
 * floor( total ) points. The YayMatik integration is `register()` and the methods it names: arrays, two
 * `do_action( 'yaymatik_fire', … )` lines and the `$step` object. No YayMatik class is extended and no JS is built.
 *
 * @package AcmeRewards
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch, Squiz.Classes.ClassFileName, Generic.Files.OneObjectStructurePerFile -- another plugin: its own text domain and file name, one file.

/** The plugin, with its YayMatik integration. */
final class Acme_Rewards {

    const DESIGN = 'acme_design';

    const REWARD = 'acme_reward';

    const DESIGNER = 'acme-rewards-designer';

    const EXPIRY_VERSION = '1';

    const DATES_VERSION = '1';

    /** While set, find_reward() throws, as a plugin whose database is down would. */
    const FIND_FAILS = 'acme_rewards_find_fails';

    /** @var Acme_Rewards|null */
    private static $instance = null;

    public static function instance(): self {
        self::$instance = self::$instance ?? new self();
        return self::$instance;
    }

    public static function init() {
        $plugin = self::instance();
        add_action( 'init', [ $plugin, 'register_types' ] );
        // Fires only when YayMatik is active: no class_exists() check needed.
        add_action( 'yaymatik_register', [ $plugin, 'register' ] );
        // A real event to try it with: complete an order in WooCommerce › Orders.
        add_action( 'woocommerce_order_status_completed', [ $plugin, 'on_order_completed' ] );
        add_action( 'admin_menu', [ $plugin, 'add_designer' ] );
        add_action( 'init', [ $plugin, 'install_expiry' ] );
        add_action( 'init', [ $plugin, 'install_dates' ] );
        add_action( 'deleted_user', [ $plugin, 'forget_dates' ] );
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            WP_CLI::add_command( 'acme-rewards', Acme_Rewards_Command::class );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // The YayMatik integration.
    // ---------------------------------------------------------------------------------------------

    /**
     * @param \YayMatik\Extension\Registrar $registrar
     */
    public function register( $registrar ) {
        // 1. Module = this plugin. Every id below starts with "acme_rewards_".
        $module = $registrar->module(
            [
                'id'               => 'acme_rewards',
                'label'            => 'Acme Rewards',
                'description'      => __( 'Reward points for your customers.', 'acme-rewards' ),
                'logo'             => plugins_url( 'logo.svg', __FILE__ ),
                'requires_api'     => '1.0',
                'privacy_subjects' => [ $this, 'privacy_subjects' ],
            ]
        );
        if ( ! $module->ok() ) {
            // The reason is in YayMatik › Settings › Health check › Extensions.
            return;
        }

        // 2. A data field on a core item: a condition ("Points balance is greater than 500") and a merge tag.
        // `user_meta` names where it is stored, so Get customers and segments can filter on it too.
        $module->data_fields(
            'customer',
            [
                'acme_rewards_points' => [
                    'label'     => __( 'Points balance', 'acme-rewards' ),
                    'type'      => 'number',
                    'value'     => [ $this, 'customer_points' ],
                    'sample'    => 340,
                    'user_meta' => 'acme_points',
                ],
            ]
        );

        // 2b. A ready-made group on YayMatik Pro's segments page.
        $module->segment_template(
            'acme_rewards_collectors',
            [
                'label'       => __( 'Points collectors', 'acme-rewards' ),
                'description' => __( 'Customers with more than 500 points to spend.', 'acme-rewards' ),
                'rules'       => [
                    [
                        'field'     => 'customer.acme_rewards_points',
                        'operator'  => 'greater_than',
                        'value'     => '500',
                        'valueType' => 'value',
                    ],
                ],
            ]
        );

        // 3. Our own data item: a redeemed reward. Declared before the trigger that provides it.
        $module->data_item(
            'acme_rewards_reward',
            [
                'label'       => __( 'Reward', 'acme-rewards' ),
                'description' => __( 'A reward a customer redeemed.', 'acme-rewards' ),
                'icon'        => 'gift',
                'load'        => [ $this, 'load_reward' ],
                'fields'      => [
                    'title' => [
                        'label' => __( 'Reward', 'acme-rewards' ),
                        'type'  => 'string',
                        'value' => [ $this, 'reward_title' ],
                    ],
                    'cost'  => [
                        'label' => __( 'Points spent', 'acme-rewards' ),
                        'type'  => 'number',
                        'value' => [ $this, 'reward_cost' ],
                    ],
                    'email' => [
                        'label' => __( 'Customer email', 'acme-rewards' ),
                        'type'  => 'string',
                        'value' => [ $this, 'reward_email' ],
                    ],
                ],
                'sample'      => [
                    'title' => 'Free shipping',
                    'cost'  => 200,
                    'email' => 'alex@example.com',
                ],
            ]
        );

        // 4. Triggers are descriptions: they start when earn() / redeem() call do_action( 'yaymatik_fire', … ).
        $module->trigger(
            'acme_rewards_points_earned',
            [
                'label'        => __( 'Customer earned points', 'acme-rewards' ),
                'description'  => __( 'Starts when a customer gets reward points.', 'acme-rewards' ),
                'category'     => 'customer',
                'provides'     => [ 'customer' ],
                'facts'        => [
                    'points' => [
                        'label' => __( 'Points earned', 'acme-rewards' ),
                        'type'  => 'number',
                    ],
                ],
                'settings'     => [
                    'min_points' => [
                        'type'    => 'number',
                        'label'   => __( 'Only when at least', 'acme-rewards' ),
                        'min'     => 1,
                        'default' => 1,
                    ],
                ],
                'matches'      => [ $this, 'matches_min_points' ],
                'sample_facts' => [ 'points' => 25 ],
            ]
        );
        $module->trigger(
            'acme_rewards_reward_redeemed',
            [
                'label'       => __( 'Reward redeemed', 'acme-rewards' ),
                'description' => __( 'Starts when a customer redeems a reward.', 'acme-rewards' ),
                'category'    => 'customer',
                'provides'    => [ 'acme_rewards_reward' ],
                // Once per reward per workflow.
                'once_per'    => 'subject',
            ]
        );

        // 4b. A due-date trigger: YayMatik reads our list every morning and starts a run a set number of days before (or on
        // the day) a reward expires. No yaymatik_fire: it starts from the list, and find() is asked again before each
        // action, so a reward used or extended in between gets no reminder.
        $module->trigger(
            'acme_rewards_reward_expires',
            [
                'label'       => __( 'Reward expires', 'acme-rewards' ),
                'description' => __( 'Starts a set number of days before a reward expires, or on the day.', 'acme-rewards' ),
                'category'    => 'customer',
                'provides'    => [ 'customer', 'acme_rewards_reward' ],
                'facts'       => [
                    'points' => [
                        'label' => __( 'Points', 'acme-rewards' ),
                        'type'  => 'number',
                    ],
                ],
                'due'         => [
                    'label' => __( 'Reward expiry', 'acme-rewards' ),
                    'type'  => 'date',
                    'list'  => [ $this, 'due_rewards' ],
                    'find'  => [ $this, 'find_reward' ],
                    'when'  => [ 'before', 'on' ],
                ],
            ]
        );

        // 4c. Two yearly triggers on one table: `due` is a month-day, MM-DD, and YayMatik starts a run once a year per customer.
        // The item id is the customer, so an edited date never starts a second run that year. A birthday gives no `year`:
        // erasing a person keeps dates and numbers, so a birth year would outlive them.
        $module->trigger(
            'acme_rewards_birthday',
            [
                'label'       => __( 'Customer birthday', 'acme-rewards' ),
                'description' => __( 'Starts a set number of days before, on or after a customer’s birthday, every year.', 'acme-rewards' ),
                'category'    => 'customer',
                'provides'    => [ 'customer' ],
                'due'         => [
                    'label' => __( 'Birthday', 'acme-rewards' ),
                    'type'  => 'yearly',
                    'list'  => fn( array $range ) => $this->due_dates( 'birthday', $range ),
                    'find'  => fn( string $id ) => $this->find_date( 'birthday', $id ),
                ],
            ]
        );
        // `year` is the year they joined: YayMatik gives the years since as {{ trigger.due_years }}.
        $module->trigger(
            'acme_rewards_member_anniversary',
            [
                'label'       => __( 'Membership anniversary', 'acme-rewards' ),
                'description' => __( 'Starts a set number of days before, on or after the day a customer joined, every year.', 'acme-rewards' ),
                'category'    => 'customer',
                'provides'    => [ 'customer' ],
                'due'         => [
                    'label' => __( 'Membership anniversary', 'acme-rewards' ),
                    'type'  => 'yearly',
                    'list'  => fn( array $range ) => $this->due_dates( 'member', $range ),
                    'find'  => fn( string $id ) => $this->find_date( 'member', $id ),
                ],
            ]
        );

        // 5. A plain action.
        $module->action(
            'acme_rewards_add_points',
            [
                'label'       => __( 'Add reward points', 'acme-rewards' ),
                'description' => __( 'Gives the customer reward points.', 'acme-rewards' ),
                'category'    => 'customer',
                'needs'       => [ 'customer' ],
                'settings'    => [
                    'points' => [
                        'type'     => 'number',
                        'label'    => __( 'Points', 'acme-rewards' ),
                        'min'      => 1,
                        'required' => true,
                    ],
                ],
                /* translators: {{ config.points }}: a number; keep {{ … }} as it is. */
                'summary'     => __( 'Add {{ config.points }} points', 'acme-rewards' ),
                'outputs'     => [
                    'balance' => [
                        'label' => __( 'New balance', 'acme-rewards' ),
                        'type'  => 'number',
                    ],
                ],
                /* translators: {{ output.balance }}: a number; keep {{ … }} as it is. */
                'result'      => __( 'New balance: {{ output.balance }}', 'acme-rewards' ),
                // Adding points fires our trigger: the editor warns when a workflow could start itself again.
                'emits'       => [ 'acme_rewards_points_earned' ],
                'handle'      => [ $this, 'handle_add_points' ],
            ]
        );

        // 6. An email action designed in our own editor. YayMatik draws Preview / Send test, sends, handles
        // unsubscribe + List-Unsubscribe, "Sent to …" and Skipped reasons.
        $module->action(
            'acme_rewards_send_email',
            [
                'label'       => __( 'Send rewards email', 'acme-rewards' ),
                'description' => __( 'Sends an email designed in Acme Rewards.', 'acme-rewards' ),
                'category'    => 'email',
                'settings'    => [
                    'subject'   => [
                        'type'      => 'text',
                        'label'     => __( 'Subject', 'acme-rewards' ),
                        'variables' => true,
                        'required'  => true,
                    ],
                    'design_id' => [
                        'type'     => 'select',
                        'label'    => __( 'Design', 'acme-rewards' ),
                        'options'  => [ $this, 'design_options' ],
                        'required' => true,
                    ],
                ],
                /* translators: {{ config.subject }}: the email's subject; keep {{ … }} as it is. */
                'summary'     => __( 'Email “{{ config.subject }}”', 'acme-rewards' ),
                'validate'    => [ $this, 'validate_design' ],
                'setup_issue' => [ $this, 'email_setup_issue' ],
                'email'       => [
                    'audience'  => 'customer',
                    'recipient' => 'customer',
                    'build'     => [ $this, 'build_email' ],
                ],
                'editor'      => [
                    'field'  => 'design_id',
                    'button' => __( 'Customize design', 'acme-rewards' ),
                    'url'    => [ $this, 'designer_url' ],
                ],
            ]
        );

        // 7. A ready-made workflow in Browse templates, in the "Acme Rewards" group.
        $module->template(
            'acme_rewards_welcome_bonus',
            [
                'label'            => __( 'Welcome bonus points', 'acme-rewards' ),
                'description'      => __( 'Give new customers 100 points and tell them by email.', 'acme-rewards' ),
                'library_category' => 'customer_lifecycle',
                'created'          => '2026-12-01',
                'before'           => [ __( 'Pick or design the email in Acme Rewards after you add the template.', 'acme-rewards' ) ],
                'steps'            => [
                    // A core trigger: public and semver'd, like every core step a template may use.
                    [
                        'id'   => 'trigger',
                        'step' => 'customer_account_created',
                    ],
                    [
                        'id'     => 'bonus',
                        'step'   => 'acme_rewards_add_points',
                        'config' => [ 'points' => 100 ],
                    ],
                    [
                        'id'     => 'wait',
                        'step'   => 'wait',
                        'config' => [
                            'delay' => [
                                'value' => 10,
                                'unit'  => 'minutes',
                            ],
                        ],
                    ],
                    [
                        'id'     => 'email',
                        'step'   => 'acme_rewards_send_email',
                        // The store owner picks the design with "Customize design".
                        'config' => [
                            'subject'   => __( 'You have {{ steps.bonus.balance }} points, {{ customer.first_name | default: "friend" }}!', 'acme-rewards' ),
                            'design_id' => '',
                        ],
                    ],
                ],
            ]
        );

        // 7b. A template on the due-date trigger: `due` sets when it starts.
        $module->template(
            'acme_rewards_expiry_reminder',
            [
                'label'            => __( 'Reward expires in 3 days', 'acme-rewards' ),
                'description'      => __( 'Remind customers 3 days before a reward expires.', 'acme-rewards' ),
                'library_category' => 'customer_lifecycle',
                'created'          => '2026-12-22',
                'steps'            => [
                    [
                        'id'   => 'trigger',
                        'step' => 'acme_rewards_reward_expires',
                        'due'  => [
                            'when' => 'before',
                            'days' => 3,
                        ],
                    ],
                    [
                        'id'     => 'email',
                        'step'   => 'send_email',
                        'config' => [
                            'to'      => '{{ customer.email }}',
                            'subject' => __( 'Your {{ acme_rewards_reward.title }} expires on {{ trigger.due_date | date }}', 'acme-rewards' ),
                            'heading' => __( 'Don’t miss your reward', 'acme-rewards' ),
                            'message' => '<p>' . __( 'Hi {{ customer.first_name | default: "there" }}, your reward is still waiting. Use it before {{ trigger.due_date | date }}.', 'acme-rewards' ) . '</p>',
                        ],
                    ],
                ],
            ]
        );

        // 7c. A template on a yearly trigger.
        $module->template(
            'acme_rewards_birthday_coupon',
            [
                'label'            => __( 'Birthday coupon', 'acme-rewards' ),
                'description'      => __( 'Send customers a coupon 3 days before their birthday.', 'acme-rewards' ),
                'library_category' => 'customer_lifecycle',
                'created'          => '2026-12-25',
                'steps'            => [
                    [
                        'id'   => 'trigger',
                        'step' => 'acme_rewards_birthday',
                        'due'  => [
                            'when' => 'before',
                            'days' => 3,
                        ],
                    ],
                    [
                        'id'     => 'coupon',
                        'step'   => 'generate_coupon',
                        'config' => [
                            'discount_type'     => 'percent',
                            'amount'            => 20,
                            'expiry_days'       => 14,
                            'limit_to_customer' => true,
                            'code_prefix'       => 'BDAY',
                        ],
                    ],
                    [
                        'id'     => 'email',
                        'step'   => 'send_email',
                        'config' => [
                            'to'      => '{{ customer.email }}',
                            'subject' => __( 'A birthday gift for you', 'acme-rewards' ),
                            'heading' => __( 'Happy birthday!', 'acme-rewards' ),
                            'message' => '<p>' . __( 'Hi {{ customer.first_name | default: "there" }}, your birthday is on {{ trigger.due_date | date }}. Here’s a coupon to celebrate:', 'acme-rewards' ) . '</p><p>{{ steps.coupon.box }}</p>',
                        ],
                    ],
                ],
            ]
        );

        // 8. Our own "points earned" email (send_points_email()) can move to a workflow. YayMatik finds a workflow that
        // sends it (this trigger + an email to the customer) and asks the owner on Activate whether it takes over.
        $module->feature(
            'acme_rewards_points_email',
            [
                'label'        => __( 'Points earned email', 'acme-rewards' ),
                'triggers'     => [ 'acme_rewards_points_earned' ],
                'settings_url' => admin_url( 'options.php?page=' . self::DESIGNER ),
                // "Use a YayMatik workflow" (upgrade_url()) makes a draft from our current settings.
                'draft'        => [ $this, 'points_email_draft' ],
                'ideas'        => [
                    __( 'Send VIP customers a bigger thank-you with a coupon', 'acme-rewards' ),
                    __( 'Remind them 7 days later if they haven’t spent their points', 'acme-rewards' ),
                    __( 'Skip customers who unsubscribed from marketing', 'acme-rewards' ),
                ],
                'docs_url'     => 'https://example.com/docs/acme-rewards/yaymatik',
            ]
        );
    }

    /**
     * Our own points email as a workflow, from the current settings: what Upgrade opens.
     *
     * @return array[]
     */
    public function points_email_draft(): array {
        return [
            [
                'id'   => 'trigger',
                'step' => 'acme_rewards_points_earned',
            ],
            [
                'id'     => 'email',
                'step'   => 'acme_rewards_send_email',
                'config' => [
                    'subject'   => (string) get_option( 'acme_points_email_subject', __( 'You earned {{ trigger.points }} points!', 'acme-rewards' ) ),
                    'design_id' => (string) get_option( 'acme_points_email_design', '' ),
                ],
            ],
        ];
    }

    /**
     * Rewards not used yet that expire in the range, after the cursor, in our own (expiry, id) order.
     *
     * @param array $range `from`, `to` (store days), `after` (null or the last item YayMatik got), `limit`.
     * @return array[]
     */
    public function due_rewards( array $range ): array {
        global $wpdb;
        $after = $range['after'] ?? null;
        $rows  = $after
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, read once per page.
            ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE expires_on BETWEEN %s AND %s AND ( expires_on > %s OR ( expires_on = %s AND reward_id > %d ) ) AND used = 0 ORDER BY expires_on, reward_id LIMIT %d', self::expiry_table(), $range['from'], $range['to'], $after['due'], $after['due'], (int) $after['id'], (int) $range['limit'] ), ARRAY_A )
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, read once per page.
            : $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE expires_on BETWEEN %s AND %s AND used = 0 ORDER BY expires_on, reward_id LIMIT %d', self::expiry_table(), $range['from'], $range['to'], (int) $range['limit'] ), ARRAY_A );
        return array_map(
            fn( array $row ) => [
                'id'      => (string) $row['reward_id'],
                'due'     => $row['expires_on'],
                'payload' => self::reward_payload( $row ),
            ],
            (array) $rows
        );
    }

    /**
     * A reward's expiry now; null once it's used or gone.
     *
     * @param string $id
     */
    public function find_reward( string $id ): ?array {
        global $wpdb;
        if ( get_option( self::FIND_FAILS ) ) {
            throw new RuntimeException( 'The rewards database is busy.' );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, one row.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE reward_id = %d AND used = 0', self::expiry_table(), (int) $id ), ARRAY_A );
        return $row ? [
            'due'     => $row['expires_on'],
            'payload' => self::reward_payload( $row ),
        ] : null;
    }

    /**
     * Customers whose `birthday` or `member` date falls in the month-day range, after the cursor, in (month-day, user) order.
     *
     * @param string $kind
     * @param array  $range
     * @return array[]
     */
    public function due_dates( string $kind, array $range ): array {
        global $wpdb;
        $after = $range['after'] ?? null;
        $rows  = $after
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, read once per page on KEY md.
            ? $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, md, since_year FROM %i WHERE kind = %s AND md BETWEEN %s AND %s AND ( md > %s OR ( md = %s AND user_id > %d ) ) ORDER BY md, user_id LIMIT %d', self::dates_table(), $kind, $range['from'], $range['to'], $after['due'], $after['due'], (int) $after['id'], (int) $range['limit'] ), ARRAY_A )
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, read once per page on KEY md.
            : $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, md, since_year FROM %i WHERE kind = %s AND md BETWEEN %s AND %s ORDER BY md, user_id LIMIT %d', self::dates_table(), $kind, $range['from'], $range['to'], (int) $range['limit'] ), ARRAY_A );
        return array_map(
            fn( array $row ) => [ 'id' => (string) $row['user_id'] ] + self::date_item( $row ),
            (array) $rows
        );
    }

    /**
     * A customer's date of this kind now; null when they have none.
     *
     * @param string $kind
     * @param string $id
     */
    public function find_date( string $kind, string $id ): ?array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, one row.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, md, since_year FROM %i WHERE kind = %s AND user_id = %d', self::dates_table(), $kind, (int) $id ), ARRAY_A );
        return $row ? self::date_item( $row ) : null;
    }

    /**
     * `$wpdb` gives strings: YayMatik takes `year` only as an int, or null for none.
     *
     * @param array $row
     */
    private static function date_item( array $row ): array {
        return [
            'due'     => $row['md'],
            'year'    => null === $row['since_year'] ? null : (int) $row['since_year'],
            'payload' => [ 'user_id' => (int) $row['user_id'] ],
        ];
    }

    /**
     * The payload: user_id → the run’s customer, acme_rewards_reward_id → its reward, points → {{ trigger.points }}.
     *
     * @param array $row
     */
    private static function reward_payload( array $row ): array {
        return [
            'user_id'                => (int) $row['user_id'],
            'acme_rewards_reward_id' => (int) $row['reward_id'],
            'points'                 => (int) $row['points'],
        ];
    }

    /**
     * "Customer earned points" settings: only when at least min_points were earned.
     *
     * @param array $payload
     * @param array $config
     */
    public function matches_min_points( array $payload, array $config ): bool {
        return (int) $payload['points'] >= (int) ( $config['min_points'] ?? 1 );
    }

    /**
     * The "Add reward points" action.
     *
     * @param array                    $config
     * @param \YayMatik\Extension\Step $step
     */
    public function handle_add_points( array $config, $step ) {
        $user = $step->user();
        if ( ! $user ) {
            return $step->skip( __( 'Guests can’t collect points.', 'acme-rewards' ) );
        }
        if ( $step->is_test() ) {
            return $step->skip( __( 'A test gives no points.', 'acme-rewards' ) );
        }
        return $step->done( [ 'balance' => $this->earn( $user->ID, (int) $config['points'] ) ] );
    }

    /**
     * "Points balance": the customer is the same object whatever the trigger (order, cart, account, review).
     *
     * @param \YayMatik\Extension\CustomerView $customer
     */
    public function customer_points( $customer ): int {
        return $customer->user_id() ? (int) get_user_meta( $customer->user_id(), 'acme_points', true ) : 0;
    }

    /**
     * A reward by id; null when it's gone (the step reads "… no longer exists.").
     *
     * @param string $id
     */
    public function load_reward( string $id ) {
        $post = get_post( (int) $id );
        return $post && self::REWARD === $post->post_type ? $post : null;
    }

    /**
     * @param \WP_Post $reward
     */
    public function reward_title( $reward ): string {
        return $reward->post_title;
    }

    /**
     * @param \WP_Post $reward
     */
    public function reward_cost( $reward ): int {
        return (int) get_post_meta( $reward->ID, '_acme_cost', true );
    }

    /**
     * @param \WP_Post $reward
     */
    public function reward_email( $reward ): string {
        return (string) get_post_meta( $reward->ID, '_acme_email', true );
    }

    /**
     * Our runs about a person, for WordPress's export and erase: their rewards.
     *
     * @param string $email
     * @return string[]
     */
    public function privacy_subjects( string $email ): array {
        $ids = get_posts(
            [
                'post_type'   => self::REWARD,
                'post_status' => 'any',
                'numberposts' => -1,
                'fields'      => 'ids',
                'meta_key'    => '_acme_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_value'  => strtolower( $email ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            ]
        );
        return array_map( fn( $id ) => 'acme_rewards_reward:' . $id, $ids );
    }

    /** Why the email action can't run on this site yet; '' when it can. */
    public function email_setup_issue(): string {
        return $this->design_options() ? '' : __( 'Create a design in Acme Rewards first.', 'acme-rewards' );
    }

    /**
     * A design with order blocks only makes sense when the trigger has an order; each of its tags must be a variable there.
     *
     * @param array    $config
     * @param array    $available
     * @param string[] $variables
     */
    public function validate_design( array $config, array $available, array $variables ): array {
        if ( get_post_meta( (int) $config['design_id'], '_acme_uses_order', true ) && ! in_array( 'order', $available, true ) ) {
            return [ 'design_id' => __( 'This design shows order details, but this workflow’s trigger has no order.', 'acme-rewards' ) ];
        }
        $content = (string) get_post_field( 'post_content', (int) $config['design_id'] );
        $unknown = preg_match_all( '/\{\{\s*([a-z_][\w.-]*)/', $content, $tags ) ? array_diff( $tags[1], $variables ) : [];
        if ( $unknown ) {
            /* translators: %s: a merge tag's variable, e.g. order.total */
            return [ 'design_id' => sprintf( __( 'This design uses {{ %s }}, which isn’t a variable at this step.', 'acme-rewards' ), reset( $unknown ) ) ];
        }
        return [];
    }

    /**
     * Subject + HTML; a real run builds it in a background job, so the customer and order come from $step, never globals.
     *
     * @param array                    $config
     * @param \YayMatik\Extension\Step $step
     */
    public function build_email( array $config, $step ): array {
        // YayMatik renders its {{ … }} tags in both afterwards. `wrap` false: a whole document of our own.
        return [
            'subject' => $config['subject'],
            'html'    => $this->render_design( (int) $config['design_id'], $step ),
            'wrap'    => false,
        ];
    }

    /**
     * Our designer, embedded: same site, so YayMatik opens it in its modal.
     *
     * @param array $context
     */
    public function designer_url( array $context ): string {
        return admin_url( 'admin.php?page=' . self::DESIGNER . '&design=' . rawurlencode( (string) $context['value'] ) );
    }

    // ---------------------------------------------------------------------------------------------
    // The plugin's own code (a real plugin has it already). Short, so the example runs.
    // ---------------------------------------------------------------------------------------------

    public static function expiry_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'acme_reward_expiry';
    }

    public function install_expiry() {
        if ( get_option( 'acme_rewards_expiry_version' ) === self::EXPIRY_VERSION ) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        // KEY expires_on serves the list: a range on the day, then the id after the cursor.
        dbDelta(
            'CREATE TABLE ' . self::expiry_table() . " (
reward_id bigint(20) unsigned NOT NULL,
user_id bigint(20) unsigned NOT NULL,
points int(11) NOT NULL DEFAULT 0,
expires_on date NOT NULL,
used tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (reward_id),
KEY expires_on (expires_on,reward_id)
) {$wpdb->get_charset_collate()};"
        );
        update_option( 'acme_rewards_expiry_version', self::EXPIRY_VERSION );
    }

    public static function dates_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'acme_customer_dates';
    }

    public function install_dates() {
        if ( get_option( 'acme_rewards_dates_version' ) === self::DATES_VERSION ) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        // KEY md serves the list: one kind, a month-day range, then the user after the cursor. A plugin that keeps a birthday
        // in user meta has no such index: every morning's list would read every user.
        dbDelta(
            'CREATE TABLE ' . self::dates_table() . " (
kind varchar(16) NOT NULL,
user_id bigint(20) unsigned NOT NULL,
md char(5) NOT NULL,
since_year smallint(5) unsigned DEFAULT NULL,
PRIMARY KEY  (kind,user_id),
KEY md (kind,md,user_id)
) {$wpdb->get_charset_collate()};"
        );
        update_option( 'acme_rewards_dates_version', self::DATES_VERSION );
    }

    /**
     * A deleted customer has no dates: YayMatik ends their waiting runs.
     *
     * @param int $user_id
     */
    public function forget_dates( int $user_id ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
        if ( $wpdb->delete( self::dates_table(), [ 'user_id' => $user_id ], [ '%d' ] ) ) {
            do_action( 'yaymatik_due_changed', 'acme_rewards_birthday', (string) $user_id );
            do_action( 'yaymatik_due_changed', 'acme_rewards_member_anniversary', (string) $user_id );
        }
    }

    /**
     * Saves a customer's date of this kind; false when it couldn't be saved.
     *
     * @param string   $kind
     * @param int      $user_id
     * @param string   $md
     * @param int|null $year
     */
    public function save_date( string $kind, int $user_id, string $md, ?int $year ): bool {
        global $wpdb;
        $this->install_dates();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
        return false !== $wpdb->replace(
            self::dates_table(),
            [
                'kind'       => $kind,
                'user_id'    => $user_id,
                'md'         => $md,
                'since_year' => $year,
            ],
            [ '%s', '%d', '%s', '%d' ]
        );
    }

    /**
     * A reward for the customer that expires on the day; its id, 0 when it couldn't be saved.
     *
     * @param int    $user_id
     * @param string $day
     * @param int    $points
     */
    public function give_expiring( int $user_id, string $day, int $points = 200 ): int {
        global $wpdb;
        $this->install_expiry();
        $user = get_userdata( $user_id );
        $id   = (int) wp_insert_post(
            [
                'post_type'   => self::REWARD,
                'post_status' => 'publish',
                'post_title'  => __( 'Free shipping', 'acme-rewards' ),
                'post_author' => $user_id,
            ]
        );
        if ( ! $id ) {
            return 0;
        }
        update_post_meta( $id, '_acme_cost', $points );
        update_post_meta( $id, '_acme_email', $user ? strtolower( $user->user_email ) : '' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table.
        $wpdb->insert(
            self::expiry_table(),
            [
                'reward_id'  => $id,
                'user_id'    => $user_id,
                'points'     => $points,
                'expires_on' => $day,
            ]
        );
        return $id;
    }

    public function register_types() {
        register_post_type( self::DESIGN, [ 'public' => false ] );
        register_post_type( self::REWARD, [ 'public' => false ] );
    }

    /**
     * A completed order gives its customer (accounts only) floor( total ) points.
     *
     * @param int $order_id
     */
    public function on_order_completed( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( $order && $order->get_customer_id() ) {
            $this->earn( (int) $order->get_customer_id(), (int) floor( (float) $order->get_total() ) );
        }
    }

    /**
     * Adds points and tells YayMatik; the new balance.
     *
     * @param int $user_id
     * @param int $points
     */
    public function earn( int $user_id, int $points ): int {
        $balance = (int) get_user_meta( $user_id, 'acme_points', true ) + $points;
        update_user_meta( $user_id, 'acme_points', $balance );
        $this->send_points_email( $user_id, $points );

        // Our own throttle: one YayMatik event per customer per hour (YayMatik has no dedupe of its own).
        $key = 'acme_ym_' . $user_id;
        if ( ! get_transient( $key ) ) {
            set_transient( $key, 1, HOUR_IN_SECONDS );
            // user_id → the run's customer and subject (user:ID); points → the fact {{ trigger.points }}.
            do_action(
                'yaymatik_fire',
                'acme_rewards_points_earned',
                [
                    'user_id' => $user_id,
                    'points'  => $points,
                ]
            );
        }
        return $balance;
    }

    /**
     * Our own email, unless a YayMatik workflow sends it in our place. Asked right before sending, not when
     * scheduling: a workflow turned off in between must not leave the customer with nothing.
     *
     * @param int $user_id
     * @param int $points
     */
    public function send_points_email( int $user_id, int $points ) {
        // Without YayMatik, or on any doubt (is_replaced() is false then), we send.
        if ( class_exists( '\YayMatik\Extension\YayMatik' ) && \YayMatik\Extension\YayMatik::is_replaced( 'acme_rewards_points_email' ) ) {
            return;
        }
        $user = get_userdata( $user_id );
        if ( $user ) {
            /* translators: %d: points */
            wp_mail( $user->user_email, sprintf( __( 'You earned %d points!', 'acme-rewards' ), $points ), __( 'Thanks for shopping with us.', 'acme-rewards' ) );
        }
    }

    /**
     * Spends points on a reward and tells YayMatik; the reward's id, 0 when it couldn't be saved.
     *
     * @param int    $user_id
     * @param string $title
     * @param int    $cost
     */
    public function redeem( int $user_id, string $title, int $cost ): int {
        $user = get_userdata( $user_id );
        $id   = (int) wp_insert_post(
            [
                'post_type'   => self::REWARD,
                'post_status' => 'publish',
                'post_title'  => $title,
                'post_author' => $user_id,
            ]
        );
        if ( ! $id ) {
            return 0;
        }
        update_post_meta( $id, '_acme_cost', $cost );
        update_post_meta( $id, '_acme_email', $user ? strtolower( $user->user_email ) : '' );
        update_user_meta( $user_id, 'acme_points', (int) get_user_meta( $user_id, 'acme_points', true ) - $cost );
        // <item>_id → the run's acme_rewards_reward and its subject (acme_rewards_reward:ID).
        do_action( 'yaymatik_fire', 'acme_rewards_reward_redeemed', [ 'acme_rewards_reward_id' => $id ] );
        return $id;
    }

    /** Design id => title. */
    public function design_options(): array {
        $options = [];
        foreach ( get_posts(
            [
                'post_type'   => self::DESIGN,
                'numberposts' => 100,
            ]
        ) as $post ) {
            $options[ (string) $post->ID ] = $post->post_title;
        }
        return $options;
    }

    /**
     * Our renderer: a design and the run's customer / order (our own sample in Preview with made-up data).
     *
     * @param int                      $design_id
     * @param \YayMatik\Extension\Step $step
     */
    private function render_design( int $design_id, $step ): string {
        $user  = $step->user();
        $order = $step->order();
        $name  = $user ? $user->first_name : 'Alex';
        $body  = wpautop( wp_kses_post( (string) get_post_field( 'post_content', $design_id ) ) );
        $extra = $order ? '<p>' . esc_html( sprintf( 'Order #%s', $order->get_order_number() ) ) . '</p>' : '';
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{font-family:sans-serif;color:#222}</style></head><body>'
            . '<h1>' . esc_html( 'Hi ' . $name ) . '</h1>' . $body . $extra
            . '<p><a href="' . esc_url( $step->unsubscribe_url() ) . '">Unsubscribe</a></p></body></html>';
    }

    public function add_designer() {
        // No menu entry: YayMatik opens it in its modal (and a real plugin would link it from its own menu).
        $hook = add_submenu_page( 'options.php', 'Acme designer', 'Acme designer', 'manage_woocommerce', self::DESIGNER, [ $this, 'render_designer' ] );
        add_action( "load-{$hook}", [ $this, 'save_design' ] );
        add_action( "admin_print_scripts-{$hook}", [ $this, 'designer_assets' ] );
    }

    public function render_designer() {
        require __DIR__ . '/designer.php';
    }

    public function designer_assets() {
        require __DIR__ . '/designer-assets.php';
    }

    /** The designer's form post: saves, then reloads the page with `saved`. */
    public function save_design() {
        if ( empty( $_POST ) ) {
            return;
        }
        check_admin_referer( 'acme_design' );
        // Only one of our designs is updated; anything else makes a new one.
        $design = absint( $_POST['design'] ?? 0 );
        $id     = (int) wp_insert_post(
            [
                'ID'           => self::DESIGN === get_post_type( $design ) ? $design : 0,
                'post_type'    => self::DESIGN,
                'post_status'  => 'publish',
                'post_title'   => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
                'post_content' => wp_kses_post( wp_unslash( $_POST['content'] ?? '' ) ),
            ]
        );
        update_post_meta( $id, '_acme_uses_order', empty( $_POST['uses_order'] ) ? '' : '1' );
        $back = remove_query_arg( [ 'design', 'saved' ], esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );
        wp_safe_redirect(
            add_query_arg(
                [
                    'design' => $id,
                    'saved'  => $id,
                ],
                $back
            )
        );
        exit;
    }
}

/** Reward expiry and customer dates from the command line: `wp acme-rewards expire|use|extend|birthday|member`. */
final class Acme_Rewards_Command {

    /**
     * Gives a customer a reward that expires on the day.
     *
     * ## OPTIONS
     *
     * <login>
     * : The customer's login.
     *
     * <day>
     * : Y-m-d.
     *
     * @param array $args
     */
    public function expire( array $args ) {
        list( $login, $day ) = $args;
        $user                = get_user_by( 'login', $login );
        if ( ! $user || ! self::is_day( $day ) ) {
            WP_CLI::error( 'Give a customer login and a day as Y-m-d.' );
        }
        $id = Acme_Rewards::instance()->give_expiring( $user->ID, $day );
        $id ? WP_CLI::line( "Reward {$id} expires {$day}." ) : WP_CLI::error( 'Could not save the reward.' );
    }

    /**
     * Marks a reward used: it no longer expires.
     *
     * ## OPTIONS
     *
     * <id>
     * : The reward's id.
     *
     * @param array $args
     */
    public function use( array $args ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
        $done = $wpdb->update( Acme_Rewards::expiry_table(), [ 'used' => 1 ], [ 'reward_id' => (int) $args[0] ] );
        if ( ! $done ) {
            WP_CLI::error( "No unused reward {$args[0]}." );
        }
        // A used reward no longer expires: YayMatik ends the runs waiting on it now, not at their next step.
        do_action( 'yaymatik_due_changed', 'acme_rewards_reward_expires', (string) $args[0] );
        WP_CLI::line( "Reward {$args[0]} used." );
    }

    /**
     * Moves a reward's expiry.
     *
     * ## OPTIONS
     *
     * <id>
     * : The reward's id.
     *
     * <day>
     * : Y-m-d.
     *
     * [--[no-]report]
     * : Tell YayMatik (the default). --no-report stands for a plugin that can't: its runs follow at their next check or sweep.
     *
     * @param array $args
     * @param array $assoc
     */
    public function extend( array $args, array $assoc = [] ) {
        global $wpdb;
        list( $id, $day ) = $args;
        if ( ! self::is_day( $day ) ) {
            WP_CLI::error( 'Give the day as Y-m-d.' );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
        $done = $wpdb->update( Acme_Rewards::expiry_table(), [ 'expires_on' => $day ], [ 'reward_id' => (int) $id ] );
        if ( ! $done ) {
            WP_CLI::error( "No reward {$id}, or it already expires {$day}." );
        }
        $report = WP_CLI\Utils\get_flag_value( $assoc, 'report', true );
        if ( $report ) {
            // Only the trigger and the item: YayMatik reads the new date through `find`.
            do_action( 'yaymatik_due_changed', 'acme_rewards_reward_expires', (string) $id );
        }
        WP_CLI::line( "Reward {$id} now expires {$day}" . ( $report ? '' : ' (not reported)' ) . '.' );
    }

    /**
     * Sets a customer's birthday.
     *
     * ## OPTIONS
     *
     * <login>
     * : The customer's login.
     *
     * <month-day>
     * : MM-DD.
     *
     * [--[no-]report]
     * : Tell YayMatik (the default). --no-report stands for a plugin that can't: its runs follow at their next check or sweep.
     *
     * @param array $args
     * @param array $assoc
     */
    public function birthday( array $args, array $assoc = [] ) {
        list( $login, $md ) = $args;
        $user               = get_user_by( 'login', $login );
        $date               = DateTime::createFromFormat( '!Y-m-d', "2000-{$md}" );
        if ( ! $user || ! preg_match( '/^\d{2}-\d{2}$/', $md ) || ! $date || $date->format( 'm-d' ) !== $md ) {
            WP_CLI::error( 'Give a customer login and a day as MM-DD.' );
        }
        if ( ! Acme_Rewards::instance()->save_date( 'birthday', $user->ID, $md, null ) ) {
            WP_CLI::error( 'Could not save the birthday.' );
        }
        $report = WP_CLI\Utils\get_flag_value( $assoc, 'report', true );
        if ( $report ) {
            do_action( 'yaymatik_due_changed', 'acme_rewards_birthday', (string) $user->ID );
        }
        WP_CLI::line( "Customer {$user->ID} has a birthday on {$md}" . ( $report ? '' : ' (not reported)' ) . '.' );
    }

    /**
     * Sets the day a customer became a member.
     *
     * ## OPTIONS
     *
     * <login>
     * : The customer's login.
     *
     * <day>
     * : Y-m-d.
     *
     * @param array $args
     */
    public function member( array $args ) {
        list( $login, $day ) = $args;
        $user                = get_user_by( 'login', $login );
        if ( ! $user || ! self::is_day( $day ) ) {
            WP_CLI::error( 'Give a customer login and a day as Y-m-d.' );
        }
        if ( ! Acme_Rewards::instance()->save_date( 'member', $user->ID, substr( $day, 5 ), (int) substr( $day, 0, 4 ) ) ) {
            WP_CLI::error( 'Could not save the membership date.' );
        }
        do_action( 'yaymatik_due_changed', 'acme_rewards_member_anniversary', (string) $user->ID );
        WP_CLI::line( "Customer {$user->ID} is a member since {$day}." );
    }

    /**
     * @param string $day
     */
    private static function is_day( string $day ): bool {
        $date = DateTime::createFromFormat( '!Y-m-d', $day );
        return $date && $date->format( 'Y-m-d' ) === $day;
    }
}

Acme_Rewards::init();
