<?php
/**
 * The Norway transfer: the first leg of a two-leg delivery, recorded on the
 * order (never as an order status) by the shop manager, once per order.
 *
 * The rules live in CWOT_Norway_Transfer_Policy. This class stores the record
 * in order meta, sends the customer email and draws the admin and My account UI.
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

require_once CWOT_PLUGIN_PATH . 'includes/class-cwot-norway-transfer-policy.php';

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Utilities\OrderUtil;

class CWOT_Norway_Transfer {

    /** The transfer list (see CWOT_Norway_Transfer_Policy). */
    const META_ENTRIES = '_cwot_norway_transfers';

    /** recorded_at of the transfer whose customer email actually went out. */
    const META_EMAIL_SENT_AT = '_cwot_norway_transfer_email_sent_at';

    const ACTION_RECORD  = 'cwot_norway_transfer';
    const ACTION_MISTAKE = 'cwot_norway_transfer_mistake';
    const BULK_ACTION    = 'cwot_mark_sent_to_norway';
    const CAPABILITY     = 'edit_shop_orders';

    /** Option name prefix of the per-order lock, followed by the order id. */
    const LOCK_PREFIX = 'cwot_nt_lock_';

    /** Seconds after which a lock counts as left by a dead request. */
    const LOCK_STALE_AFTER = 30;

    /** Query args carrying the outcome back to the screen the click came from. */
    const ARG_RECORDED = 'cwot_nt_recorded';
    const ARG_SKIPPED  = 'cwot_nt_skipped';
    const ARG_MISTAKE  = 'cwot_nt_mistake';

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_post_' . self::ACTION_RECORD, array($this, 'handle_record'));
        add_action('admin_post_' . self::ACTION_MISTAKE, array($this, 'handle_mistake'));

        add_filter('woocommerce_admin_order_actions', array($this, 'add_list_action'), 20, 2);

        // Bulk action, HPOS and legacy order lists
        foreach (array('woocommerce_page_wc-orders', 'edit-shop_order') as $screen) {
            add_filter('bulk_actions-' . $screen, array($this, 'add_bulk_action'));
            add_filter('handle_bulk_actions-' . $screen, array($this, 'handle_bulk_action'), 10, 3);
        }

        add_action('admin_notices', array($this, 'render_notices'));
        add_action('add_meta_boxes', array($this, 'add_meta_box'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));

        // Before the tracking section (priority 10)
        add_action('woocommerce_order_details_after_order_table', array($this, 'render_customer_line'), 5);
    }

    // --- The record -----------------------------------------------------------

    /**
     * @return array The transfer list, oldest first.
     */
    public static function get_entries(WC_Order $order) {
        $entries = $order->get_meta(self::META_ENTRIES, true);
        return is_array($entries) ? array_values($entries) : array();
    }

    /**
     * @return int|null
     */
    public static function get_email_sent_at(WC_Order $order) {
        $sent_at = (int) $order->get_meta(self::META_EMAIL_SENT_AT, true);
        return $sent_at > 0 ? $sent_at : null;
    }

    /**
     * Records a transfer and, the first time it can, tells the customer.
     *
     * The record is saved before the email is tried, so it never depends on it.
     * Refused while another request holds the order's lock (see with_lock()).
     *
     * @return bool Whether a transfer was recorded.
     */
    public static function record(WC_Order $order, $user_id) {
        return self::with_lock($order->get_id(), function ($order) use ($user_id) {
            return self::record_locked($order, $user_id);
        });
    }

    private static function record_locked(WC_Order $order, $user_id) {
        $now     = time();
        $entries = CWOT_Norway_Transfer_Policy::record(self::get_entries($order), $order->get_status(), $user_id, $now);
        if (null === $entries) {
            return false;
        }

        $order->update_meta_data(self::META_ENTRIES, $entries);
        $order->save();

        if (!CWOT_Norway_Transfer_Policy::should_send_email(self::get_email_sent_at($order))) {
            $note = __('Sent to Norway. The customer was already told their order is being prepared for delivery, so no email was sent.', 'carramba-woo-order-tracking');
        } elseif (self::send_email($order)) {
            $order->update_meta_data(self::META_EMAIL_SENT_AT, $now);
            $order->save();
            $note = __('Sent to Norway. The customer was emailed that their order is being prepared for delivery.', 'carramba-woo-order-tracking');
        } else {
            $note = __('Sent to Norway. The customer email is turned off or could not be sent, so the customer was not told.', 'carramba-woo-order-tracking');
        }

        $order->add_order_note($note, 0, true);
        return true;
    }

    /**
     * Marks the valid transfer as a mistake. The customer is not told.
     * Refused while another request holds the order's lock (see with_lock()).
     *
     * @return bool Whether a transfer was marked.
     */
    public static function mark_mistake(WC_Order $order, $user_id) {
        return self::with_lock($order->get_id(), function ($order) use ($user_id) {
            return self::mark_mistake_locked($order, $user_id);
        });
    }

    private static function mark_mistake_locked(WC_Order $order, $user_id) {
        $entries = self::get_entries($order);
        $before  = CWOT_Norway_Transfer_Policy::valid_transfer($entries);
        $entries = CWOT_Norway_Transfer_Policy::mark_mistake($entries, $order->get_status(), $user_id, time());
        if (null === $entries) {
            return false;
        }

        $order->update_meta_data(self::META_ENTRIES, $entries);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: %s: date and time the transfer was recorded */
            __('The Norway transfer recorded %s was marked as a mistake. The customer was not told.', 'carramba-woo-order-tracking'),
            self::format_datetime($before['recorded_at'])
        ), 0, true);
        return true;
    }

    // --- The per-order lock ---------------------------------------------------

    /**
     * Runs $callback with a freshly read order while holding a short per-order
     * lock, so two requests arriving together (a double click, two tabs, a bulk
     * action next to a row click) cannot both pass the policy check: the second
     * one is refused, as if the transfer were already recorded.
     *
     * @param callable $callback Receives the re-read WC_Order, returns bool.
     * @return bool false when the lock is held elsewhere or the order is gone.
     */
    private static function with_lock($order_id, callable $callback) {
        $order_id = absint($order_id);
        if (!$order_id || !self::acquire_lock($order_id)) {
            return false;
        }

        try {
            // Read after taking the lock, so the policy sees what the other request saved
            $order = self::fresh_order($order_id);
            return $order ? (bool) $callback($order) : false;
        } finally {
            self::release_lock($order_id);
        }
    }

    /**
     * The lock is a row in the options table, whose option_name is unique.
     *
     * Not add_option(): it skips the database when its cache says the option is
     * missing and writes with ON DUPLICATE KEY UPDATE, so two requests can both
     * "add" it. INSERT IGNORE reports one affected row to exactly one of them.
     */
    private static function acquire_lock($order_id) {
        global $wpdb;
        $name = self::LOCK_PREFIX . $order_id;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $now      = time();
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $name,
                (string) $now
            ));
            if (1 === $inserted) {
                wp_cache_delete($name, 'options');
                return true;
            }
            if (0 !== $attempt) {
                break;
            }

            // A lock left by a request that died mid-way: clear it and try once more.
            // The age is in the WHERE, so a live lock taken meanwhile is never removed.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
                $name,
                $now - self::LOCK_STALE_AFTER
            ));
            wp_cache_delete($name, 'options');
        }

        return false;
    }

    /**
     * The order as it is in the database now. This request may have loaded it
     * before the lock was taken (the click handler, the bulk loop), and the
     * object caches would hand that copy back.
     */
    private static function fresh_order($order_id) {
        if (class_exists(OrderCache::class)) {
            wc_get_container()->get(OrderCache::class)->remove($order_id);
        }

        $store = WC_Data_Store::load('order');
        if ($store->has_callable('clear_cached_data')) {
            $store->clear_cached_data(array($order_id));
        }
        if (!OrderUtil::custom_orders_table_usage_is_enabled()) {
            clean_post_cache($order_id);
        }

        return wc_get_order($order_id);
    }

    private static function release_lock($order_id) {
        global $wpdb;
        $name = self::LOCK_PREFIX . $order_id;
        $wpdb->delete($wpdb->options, array('option_name' => $name));
        wp_cache_delete($name, 'options');
    }

    /**
     * @return bool Whether the email actually went out.
     */
    private static function send_email(WC_Order $order) {
        $emails = WC()->mailer()->get_emails();
        if (!isset($emails['CWOT_Email_Norway_Transfer'])) {
            return false;
        }
        return (bool) $emails['CWOT_Email_Norway_Transfer']->trigger($order->get_id());
    }

    // --- Admin actions --------------------------------------------------------

    private static function action_url($action, $order_id) {
        return wp_nonce_url(
            admin_url('admin-post.php?action=' . $action . '&order_id=' . absint($order_id)),
            $action . '_' . absint($order_id)
        );
    }

    /**
     * Checks the nonce and capability of a single-order click and loads the order.
     */
    private function order_from_request($action) {
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        check_admin_referer($action . '_' . $order_id);

        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'carramba-woo-order-tracking'), 403);
        }

        $order = $order_id ? wc_get_order($order_id) : false;
        if (!$order) {
            wp_die(esc_html__('Order not found.', 'carramba-woo-order-tracking'), 404);
        }
        return $order;
    }

    private function redirect_back(array $args) {
        $back = wp_get_referer();
        if (!$back) {
            $back = admin_url('admin.php?page=wc-orders');
        }
        $back = remove_query_arg(array(self::ARG_RECORDED, self::ARG_SKIPPED, self::ARG_MISTAKE), $back);
        wp_safe_redirect(add_query_arg($args, $back));
        exit;
    }

    public function handle_record() {
        $order    = $this->order_from_request(self::ACTION_RECORD);
        $recorded = self::record($order, get_current_user_id());
        $this->redirect_back(array(
            self::ARG_RECORDED => $recorded ? 1 : 0,
            self::ARG_SKIPPED  => $recorded ? 0 : 1,
        ));
    }

    public function handle_mistake() {
        $order = $this->order_from_request(self::ACTION_MISTAKE);
        $this->redirect_back(array(
            self::ARG_MISTAKE => self::mark_mistake($order, get_current_user_id()) ? 1 : 0,
        ));
    }

    /**
     * The airplane button on each order list row: active while a transfer can be
     * recorded, greyed out with who and when once one is.
     */
    public function add_list_action($actions, $order) {
        if (!$order instanceof WC_Order || !current_user_can(self::CAPABILITY)) {
            return $actions;
        }

        $entries = self::get_entries($order);
        $valid   = CWOT_Norway_Transfer_Policy::valid_transfer($entries);

        if ($valid) {
            $actions['cwot_norway_transfer'] = array(
                'url'    => '#',
                'name'   => __('Sent to Norway', 'carramba-woo-order-tracking'),
                'title'  => self::describe($valid),
                'action' => 'cwot-norway-transfer-done',
            );
        } elseif (CWOT_Norway_Transfer_Policy::can_record($entries, $order->get_status())) {
            $actions['cwot_norway_transfer'] = array(
                'url'    => self::action_url(self::ACTION_RECORD, $order->get_id()),
                'name'   => __('Sent to Norway', 'carramba-woo-order-tracking'),
                'title'  => __('Mark as sent to Norway', 'carramba-woo-order-tracking'),
                'action' => 'cwot-norway-transfer',
            );
        }

        return $actions;
    }

    public function add_bulk_action($actions) {
        $actions[self::BULK_ACTION] = __('Mark as sent to Norway', 'carramba-woo-order-tracking');
        return $actions;
    }

    /**
     * The nonce is checked by the list table before this filter runs.
     */
    public function handle_bulk_action($redirect_to, $action, $ids) {
        if ($action !== self::BULK_ACTION) {
            return $redirect_to;
        }
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'carramba-woo-order-tracking'), 403);
        }

        $recorded = 0;
        $skipped  = 0;
        foreach ((array) $ids as $id) {
            $order = wc_get_order(absint($id));
            if ($order && self::record($order, get_current_user_id())) {
                $recorded++;
            } else {
                $skipped++;
            }
        }

        $redirect_to = remove_query_arg(array(self::ARG_RECORDED, self::ARG_SKIPPED, self::ARG_MISTAKE), $redirect_to);
        return add_query_arg(array(
            self::ARG_RECORDED => $recorded,
            self::ARG_SKIPPED  => $skipped,
        ), $redirect_to);
    }

    public function render_notices() {
        if (!self::is_order_screen()) {
            return;
        }

        // Read-only display of counts we put in the URL ourselves.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $messages = array();
        if (isset($_GET[self::ARG_RECORDED]) && absint($_GET[self::ARG_RECORDED]) > 0) {
            $n = absint($_GET[self::ARG_RECORDED]);
            /* translators: %d: number of orders */
            $messages[] = array('success', sprintf(_n('%d order marked as sent to Norway.', '%d orders marked as sent to Norway.', $n, 'carramba-woo-order-tracking'), $n));
        }
        if (isset($_GET[self::ARG_SKIPPED]) && absint($_GET[self::ARG_SKIPPED]) > 0) {
            $n = absint($_GET[self::ARG_SKIPPED]);
            /* translators: %d: number of orders */
            $messages[] = array('warning', sprintf(_n('%d order skipped: it is not processing or was already sent to Norway.', '%d orders skipped: they are not processing or were already sent to Norway.', $n, 'carramba-woo-order-tracking'), $n));
        }
        if (isset($_GET[self::ARG_MISTAKE])) {
            $messages[] = absint($_GET[self::ARG_MISTAKE])
                ? array('success', __('The Norway transfer was marked as a mistake. The customer was not told.', 'carramba-woo-order-tracking'))
                : array('warning', __('Nothing was marked: the order is not processing or has no valid Norway transfer.', 'carramba-woo-order-tracking'));
        }
        // phpcs:enable

        foreach ($messages as $message) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($message[0]), esc_html($message[1]));
        }
    }

    // --- Order screen ---------------------------------------------------------

    public function add_meta_box() {
        add_meta_box(
            'cwot_norway_transfer',
            __('Norway transfer', 'carramba-woo-order-tracking'),
            array($this, 'render_meta_box'),
            self::is_hpos_enabled() ? wc_get_page_screen_id('shop-order') : 'shop_order',
            'side',
            'high'
        );
    }

    public function render_meta_box($post_or_order) {
        $order = $post_or_order instanceof WP_Post ? wc_get_order($post_or_order->ID) : $post_or_order;
        if (!$order instanceof WC_Order) {
            return;
        }

        $entries = self::get_entries($order);
        $status  = $order->get_status();
        $sent_at = self::get_email_sent_at($order);
        ?>
        <div class="cwot-norway-transfer-box">
            <?php if ($entries): ?>
                <ul class="cwot-norway-transfer-history">
                    <?php foreach ($entries as $entry): ?>
                        <li class="<?php echo esc_attr(empty($entry['mistake']) ? 'is-valid' : 'is-mistake'); ?>">
                            <span class="cwot-norway-transfer-recorded"><?php echo esc_html(self::describe($entry)); ?></span>
                            <?php if (!empty($entry['mistake'])): ?>
                                <br><span class="cwot-norway-transfer-mark"><?php
                                    echo esc_html(sprintf(
                                        /* translators: 1: date and time, 2: user name */
                                        __('Marked as a mistake %1$s · %2$s', 'carramba-woo-order-tracking'),
                                        self::format_datetime($entry['mistake']['marked_at']),
                                        self::user_name($entry['mistake']['user_id'])
                                    ));
                                ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Not sent to Norway yet.', 'carramba-woo-order-tracking'); ?></p>
            <?php endif; ?>

            <?php if ($sent_at): ?>
                <p class="cwot-norway-transfer-email">
                    <span class="dashicons dashicons-email-alt"></span>
                    <?php echo esc_html(sprintf(
                        /* translators: %s: date and time */
                        __('Customer emailed %s', 'carramba-woo-order-tracking'),
                        self::format_datetime($sent_at)
                    )); ?>
                </p>
            <?php endif; ?>

            <?php if (CWOT_Norway_Transfer_Policy::can_record($entries, $status)): ?>
                <p>
                    <a href="<?php echo esc_url(self::action_url(self::ACTION_RECORD, $order->get_id())); ?>" class="button button-primary cwot-norway-transfer-record">
                        <?php esc_html_e('Mark as sent to Norway', 'carramba-woo-order-tracking'); ?>
                    </a>
                </p>
            <?php elseif (CWOT_Norway_Transfer_Policy::can_mark_mistake($entries, $status)): ?>
                <p>
                    <a href="<?php echo esc_url(self::action_url(self::ACTION_MISTAKE, $order->get_id())); ?>"
                       class="cwot-norway-transfer-mistake"
                       data-confirm="<?php esc_attr_e('Mark this Norway transfer as a mistake? It stays in the history, the customer is not told, and the transfer can be recorded again.', 'carramba-woo-order-tracking'); ?>">
                        <?php esc_html_e('Mark as mistake', 'carramba-woo-order-tracking'); ?>
                    </a>
                </p>
            <?php elseif (!CWOT_Norway_Transfer_Policy::valid_transfer($entries)): ?>
                <p class="description"><?php esc_html_e('Only a processing order can be sent to Norway.', 'carramba-woo-order-tracking'); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    public function enqueue_admin_assets() {
        if (!self::is_order_screen()) {
            return;
        }
        wp_enqueue_style('cwot-norway-transfer', CWOT_PLUGIN_URL . 'assets/css/norway-transfer.css', array(), CWOT_VERSION);
        wp_enqueue_script('cwot-norway-transfer', CWOT_PLUGIN_URL . 'assets/js/norway-transfer.js', array(), CWOT_VERSION, true);
    }

    // --- My account -----------------------------------------------------------

    /**
     * «Klargjort for levering» with the date the customer was told. It stays the
     * same after any correction on the shop's side.
     */
    public function render_customer_line($order) {
        if (!$order instanceof WC_Order) {
            return;
        }
        $date = CWOT_Norway_Transfer_Policy::customer_date(self::get_entries($order), self::get_email_sent_at($order));
        if (null === $date) {
            return;
        }
        ?>
        <p class="woocommerce-order-prepared">
            <strong><?php esc_html_e('Prepared for delivery:', 'carramba-woo-order-tracking'); ?></strong>
            <time datetime="<?php echo esc_attr(gmdate('c', $date)); ?>"><?php echo esc_html(wp_date(wc_date_format(), $date)); ?></time>
        </p>
        <?php
    }

    // --- Helpers --------------------------------------------------------------

    /**
     * «Sent to Norway 29.11.2026 14:02 · Anna»
     */
    private static function describe(array $entry) {
        return sprintf(
            /* translators: 1: date and time, 2: user name */
            __('Sent to Norway %1$s · %2$s', 'carramba-woo-order-tracking'),
            self::format_datetime($entry['recorded_at']),
            self::user_name($entry['user_id'])
        );
    }

    private static function format_datetime($timestamp) {
        return wp_date(wc_date_format() . ' ' . wc_time_format(), (int) $timestamp);
    }

    private static function user_name($user_id) {
        $user = get_userdata((int) $user_id);
        /* translators: %d: user ID */
        return $user ? $user->display_name : sprintf(__('user #%d', 'carramba-woo-order-tracking'), (int) $user_id);
    }

    private static function is_hpos_enabled() {
        return class_exists('Automattic\WooCommerce\Utilities\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /**
     * The order list or an order's edit screen, HPOS or legacy.
     */
    private static function is_order_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return $screen && in_array($screen->id, array('woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order'), true);
    }
}
