<?php
/**
 * Customer email: the order is being prepared for delivery
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/customer-norway-transfer.php.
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

do_action('woocommerce_email_header', $email_heading, $email);
?>

<?php /* translators: %s: Customer first name */ ?>
<p><?php printf(esc_html__('Hi %s,', 'carramba-woo-order-tracking'), esc_html($order->get_billing_first_name())); ?></p>

<p><?php esc_html_e('Your order is now being prepared for delivery. We will email you again with the tracking information as soon as it is handed to the carrier.', 'carramba-woo-order-tracking'); ?></p>

<?php
do_action('woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email);

do_action('woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email);

do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

if ($additional_content) {
    echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
