<?php
/**
 * Norway transfer email: tells the customer their order is being prepared for
 * delivery («under klargjøring»). Sent at most once per order, by
 * CWOT_Norway_Transfer::record(). It never mentions Poland or a delivery date.
 *
 * @extends WC_Email
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class CWOT_Email_Norway_Transfer extends WC_Email {

    public function __construct() {
        $this->id             = 'cwot_norway_transfer';
        $this->customer_email = true;
        $this->title          = __('Order being prepared for delivery', 'carramba-woo-order-tracking');
        $this->description    = __('Sent to the customer the first time their order is marked as sent to Norway. It says the order is being prepared for delivery.', 'carramba-woo-order-tracking');

        $this->template_base  = CWOT_PLUGIN_PATH . 'templates/';
        $this->template_html  = 'emails/customer-norway-transfer.php';
        $this->template_plain = 'emails/plain/customer-norway-transfer.php';

        $this->placeholders = array(
            '{order_date}'   => '',
            '{order_number}' => '',
        );

        parent::__construct();
    }

    public function get_default_subject() {
        return __('Your order #{order_number} is being prepared for delivery', 'carramba-woo-order-tracking');
    }

    public function get_default_heading() {
        return __('Your order is being prepared for delivery', 'carramba-woo-order-tracking');
    }

    public function get_default_additional_content() {
        return __('Thanks for shopping with us.', 'carramba-woo-order-tracking');
    }

    /**
     * @param int $order_id
     * @return bool Whether the email was sent.
     */
    public function trigger($order_id) {
        $this->setup_locale();

        $sent = false;
        $this->object = $order_id ? wc_get_order($order_id) : false;

        if ($this->object) {
            $this->recipient = $this->object->get_billing_email();
            $this->placeholders['{order_date}']   = wc_format_datetime($this->object->get_date_created());
            $this->placeholders['{order_number}'] = $this->object->get_order_number();

            if ($this->is_enabled() && $this->get_recipient()) {
                $sent = (bool) $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
            }
        }

        $this->restore_locale();
        return $sent;
    }

    private function template_args($plain_text) {
        return array(
            'order'              => $this->object,
            'email_heading'      => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin'      => false,
            'plain_text'         => $plain_text,
            'email'              => $this,
        );
    }

    public function get_content_html() {
        return wc_get_template_html($this->template_html, $this->template_args(false), '', $this->template_base);
    }

    public function get_content_plain() {
        return wc_get_template_html($this->template_plain, $this->template_args(true), '', $this->template_base);
    }

    public function init_form_fields() {
        $placeholder_text = sprintf(
            /* translators: %s: list of placeholders */
            __('Available placeholders: %s', 'carramba-woo-order-tracking'),
            '<code>' . implode('</code>, <code>', array_keys($this->placeholders)) . '</code>'
        );

        $this->form_fields = array(
            'enabled'            => array(
                'title'   => __('Enable/Disable', 'carramba-woo-order-tracking'),
                'type'    => 'checkbox',
                'label'   => __('Enable this email notification', 'carramba-woo-order-tracking'),
                'default' => 'yes',
            ),
            'subject'            => array(
                'title'       => __('Subject', 'carramba-woo-order-tracking'),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => $placeholder_text,
                'placeholder' => $this->get_default_subject(),
                'default'     => '',
            ),
            'heading'            => array(
                'title'       => __('Email heading', 'carramba-woo-order-tracking'),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => $placeholder_text,
                'placeholder' => $this->get_default_heading(),
                'default'     => '',
            ),
            'additional_content' => array(
                'title'       => __('Additional content', 'carramba-woo-order-tracking'),
                'description' => __('Text to appear below the main email content.', 'carramba-woo-order-tracking') . ' ' . $placeholder_text,
                'css'         => 'width:400px; height: 75px;',
                'placeholder' => __('N/A', 'carramba-woo-order-tracking'),
                'type'        => 'textarea',
                'default'     => $this->get_default_additional_content(),
                'desc_tip'    => true,
            ),
            'email_type'         => array(
                'title'       => __('Email type', 'carramba-woo-order-tracking'),
                'type'        => 'select',
                'description' => __('Choose which format of email to send.', 'carramba-woo-order-tracking'),
                'default'     => 'html',
                'class'       => 'email_type wc-enhanced-select',
                'options'     => $this->get_email_type_options(),
                'desc_tip'    => true,
            ),
        );
    }
}
