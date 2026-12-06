<?php
/**
 * Customer email: the order is being prepared for delivery (plain text)
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/customer-norway-transfer.php.
 *
 * Mention neither where the goods travel from nor a delivery date.
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

/* translators: %s: Customer first name */
printf(esc_html__('Hi %s,', 'carramba-woo-order-tracking'), esc_html($order->get_billing_first_name()));
echo "\n\n";

echo esc_html__('Your order is now being prepared for delivery. We will email you again with the tracking information as soon as it is handed to the carrier.', 'carramba-woo-order-tracking') . "\n\n";

do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n----------------------------------------\n\n";

do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);

do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n----------------------------------------\n\n";

if ($additional_content) {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content)));
    echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
