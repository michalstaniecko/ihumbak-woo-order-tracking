<?php
/**
 * Checks the Norway transfer (#137) end to end against a real WooCommerce:
 * order meta, order notes, the customer email, the bulk action, the list action
 * and the My account line. Creates fixture orders and deletes them again.
 *
 * Every wp_mail() is captured by `pre_wp_mail` and never leaves the machine.
 * A mail plugin that replaces wp_mail() (transmail) skips that filter, so the
 * script refuses to run while one is active; skip it for the run:
 *
 *     wp --skip-plugins=transmail eval-file wp-content/plugins/carramba-woo-order-tracking/tests/check-norway-transfer-wp.php
 *
 * Exits 0 when every case passes, 1 on any failure.
 */

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    exit;
}

if (!class_exists('CWOT_Norway_Transfer')) {
    fwrite(STDERR, "Needs WooCommerce and carramba-woo-order-tracking active.\n");
    exit(1);
}

$cwot_wp_mail = new ReflectionFunction('wp_mail');
if (substr($cwot_wp_mail->getFileName(), -strlen('wp-includes/pluggable.php')) !== 'wp-includes/pluggable.php') {
    fwrite(STDERR, 'wp_mail() is replaced by ' . $cwot_wp_mail->getFileName() . ", which would really send. Run with --skip-plugins.\n");
    exit(1);
}

global $cwot_failures, $cwot_mail, $cwot_orders;
$cwot_failures = 0;
$cwot_mail     = array();
$cwot_orders   = array();

add_filter('pre_wp_mail', function ($short, $atts) {
    global $cwot_mail;
    $cwot_mail[] = $atts;
    return true;
}, 10, 2);

function cwot_check($label, $expected, $actual) {
    global $cwot_failures;
    if ($expected === $actual) {
        echo "PASS  {$label}\n";
        return;
    }
    ++$cwot_failures;
    echo "FAIL  {$label}\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
}

function cwot_fixture_order($status) {
    global $cwot_orders;
    $order = wc_create_order();
    $order->set_billing_first_name('Kari');
    $order->set_billing_email('norway-transfer-fixture@example.invalid');
    $order->save();
    $order->update_status($status);
    $cwot_orders[] = $order->get_id();
    return wc_get_order($order->get_id());
}

/** Mails of the transfer email only, ignoring WooCommerce's own. */
function cwot_transfer_mails() {
    global $cwot_mail;
    $email = WC()->mailer()->get_emails()['CWOT_Email_Norway_Transfer'];
    return array_values(array_filter($cwot_mail, function ($mail) use ($email) {
        return strpos($mail['subject'], 'klargjøring') !== false || strpos($mail['subject'], 'prepared for delivery') !== false;
    }));
}

function cwot_notes($order) {
    return array_map(function ($note) {
        return $note->content;
    }, wc_get_order_notes(array('order_id' => $order->get_id(), 'type' => 'internal')));
}

/** The lock row straight from the database, past the options cache. */
function cwot_lock_row($name) {
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
}

$admin = get_users(array('role' => 'administrator', 'number' => 1))[0];
wp_set_current_user($admin->ID);

$email = WC()->mailer()->get_emails()['CWOT_Email_Norway_Transfer'] ?? null;
cwot_check('the email is listed among WooCommerce emails', true, $email instanceof WC_Email);

try {
    // --- First transfer, then a double click ------------------------------
    $order = cwot_fixture_order('processing');
    $cwot_mail = array();

    cwot_check('first: recorded', true, CWOT_Norway_Transfer::record($order, $admin->ID));
    $order = wc_get_order($order->get_id());
    $entries = CWOT_Norway_Transfer::get_entries($order);
    cwot_check('first: one entry by the clicking user', array(1, $admin->ID), array(count($entries), $entries[0]['user_id']));
    cwot_check('first: status stays processing', 'processing', $order->get_status());
    $mails = cwot_transfer_mails();
    cwot_check('first: one email to the customer', 1, count($mails));
    cwot_check('first: email goes to the billing address', 'norway-transfer-fixture@example.invalid', $mails[0]['to'] ?? null);
    echo "      subject: " . ($mails[0]['subject'] ?? '') . "\n";
    $body = wp_strip_all_tags($mails[0]['message'] ?? '');
    cwot_check('first: the email mentions neither Poland nor Polen', 0, preg_match('/pol(and|en|ska)/i', $body));
    cwot_check('first: email-sent flag equals the transfer time', $entries[0]['recorded_at'], CWOT_Norway_Transfer::get_email_sent_at($order));
    cwot_check('first: an order note was added', 1, count(array_filter(cwot_notes($order), function ($n) {
        return strpos($n, 'Sent to Norway') !== false || strpos($n, 'Norwegii') !== false;
    })));

    $cwot_mail = array();
    cwot_check('double click: refused', false, CWOT_Norway_Transfer::record($order, $admin->ID));
    cwot_check('double click: no email', 0, count(cwot_transfer_mails()));

    // --- List action states -----------------------------------------------
    $actions = CWOT_Norway_Transfer::get_instance()->add_list_action(array(), $order);
    cwot_check('list: greyed out after the transfer', 'cwot-norway-transfer-done', $actions['cwot_norway_transfer']['action'] ?? null);
    echo "      tooltip: " . ($actions['cwot_norway_transfer']['title'] ?? '') . "\n";

    // --- Mistake, then the real transfer ----------------------------------
    cwot_check('mistake: marked', true, CWOT_Norway_Transfer::mark_mistake($order, $admin->ID));
    $order = wc_get_order($order->get_id());
    $actions = CWOT_Norway_Transfer::get_instance()->add_list_action(array(), $order);
    cwot_check('mistake: list button active again', 'cwot-norway-transfer', $actions['cwot_norway_transfer']['action'] ?? null);
    $sent_at = CWOT_Norway_Transfer::get_email_sent_at($order);

    $cwot_mail = array();
    cwot_check('re-record: recorded', true, CWOT_Norway_Transfer::record($order, $admin->ID));
    $order = wc_get_order($order->get_id());
    cwot_check('re-record: two entries, the first marked', array(2, true), array(count(CWOT_Norway_Transfer::get_entries($order)), !empty(CWOT_Norway_Transfer::get_entries($order)[0]['mistake'])));
    cwot_check('re-record: no second email', 0, count(cwot_transfer_mails()));
    cwot_check('re-record: email flag unchanged', $sent_at, CWOT_Norway_Transfer::get_email_sent_at($order));

    ob_start();
    CWOT_Norway_Transfer::get_instance()->render_customer_line($order);
    $line = ob_get_clean();
    echo "      my account: " . trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($line))) . "\n";
    cwot_check('my account: the line shows the date the customer was told', true, strpos($line, wp_date(wc_date_format(), $sent_at)) !== false);

    // --- Email off, then re-record after a mistake ------------------------
    $email->enabled = 'no';
    $order2 = cwot_fixture_order('processing');
    $cwot_mail = array();
    cwot_check('email off: still recorded', true, CWOT_Norway_Transfer::record($order2, $admin->ID));
    $order2 = wc_get_order($order2->get_id());
    cwot_check('email off: no email, no flag', array(0, null), array(count(cwot_transfer_mails()), CWOT_Norway_Transfer::get_email_sent_at($order2)));

    $email->enabled = 'yes';
    CWOT_Norway_Transfer::mark_mistake($order2, $admin->ID);
    $order2 = wc_get_order($order2->get_id());
    CWOT_Norway_Transfer::record($order2, $admin->ID);
    $order2 = wc_get_order($order2->get_id());
    cwot_check('email on again: the re-record sends it', 1, count(cwot_transfer_mails()));
    cwot_check('email on again: flag set', true, null !== CWOT_Norway_Transfer::get_email_sent_at($order2));

    // --- Bulk action over mixed statuses ----------------------------------
    $fresh     = cwot_fixture_order('processing');
    $pending   = cwot_fixture_order('pending');
    $completed = cwot_fixture_order('completed');
    $ids       = array($fresh->get_id(), $pending->get_id(), $completed->get_id(), $order->get_id());
    $redirect  = CWOT_Norway_Transfer::get_instance()->handle_bulk_action(admin_url('admin.php?page=wc-orders'), CWOT_Norway_Transfer::BULK_ACTION, $ids);
    parse_str((string) wp_parse_url($redirect, PHP_URL_QUERY), $query);
    cwot_check('bulk: 1 recorded, 3 skipped', array('1', '3'), array($query['cwot_nt_recorded'] ?? null, $query['cwot_nt_skipped'] ?? null));
    cwot_check('bulk: other bulk actions pass through', 'x', CWOT_Norway_Transfer::get_instance()->handle_bulk_action('x', 'mark_completed', $ids));

    // --- Completed without a transfer -------------------------------------
    $completed = wc_get_order($completed->get_id());
    cwot_check('completed: no list button', array(), CWOT_Norway_Transfer::get_instance()->add_list_action(array(), $completed));
    ob_start();
    CWOT_Norway_Transfer::get_instance()->render_customer_line($completed);
    cwot_check('completed: no My account line', '', trim(ob_get_clean()));
    cwot_check('completed with a transfer: mistake refused', true, (function () use ($order) {
        $order->update_status('completed');
        return !CWOT_Norway_Transfer::mark_mistake(wc_get_order($order->get_id()), get_current_user_id());
    })());

    // --- Per-order lock against two concurrent requests -------------------
    $locked    = cwot_fixture_order('processing');
    $lock_name = 'cwot_nt_lock_' . $locked->get_id();
    add_option($lock_name, time(), '', false); // a concurrent request in flight
    $cwot_mail = array();
    cwot_check('lock held: record refused', false, CWOT_Norway_Transfer::record($locked, $admin->ID));
    $locked = wc_get_order($locked->get_id());
    cwot_check('lock held: no entry written', array(), CWOT_Norway_Transfer::get_entries($locked));
    cwot_check('lock held: no email', 0, count(cwot_transfer_mails()));
    cwot_check('lock held: the other request\'s lock is left alone', true, null !== cwot_lock_row($lock_name));

    // The other request finishes: it records and releases the lock
    delete_option($lock_name);
    CWOT_Norway_Transfer::record($locked, $admin->ID);
    add_option($lock_name, time(), '', false);
    cwot_check('lock held: mistake refused', false, CWOT_Norway_Transfer::mark_mistake(wc_get_order($locked->get_id()), $admin->ID));
    cwot_check('lock held: the transfer is not marked', true, empty(CWOT_Norway_Transfer::get_entries(wc_get_order($locked->get_id()))[0]['mistake']));
    delete_option($lock_name);

    $stale      = cwot_fixture_order('processing');
    $stale_lock = 'cwot_nt_lock_' . $stale->get_id();
    add_option($stale_lock, time() - 120, '', false); // left by a request that died
    $cwot_mail = array();
    cwot_check('stale lock: record goes through', true, CWOT_Norway_Transfer::record($stale, $admin->ID));
    cwot_check('stale lock: one entry, one email', array(1, 1), array(count(CWOT_Norway_Transfer::get_entries(wc_get_order($stale->get_id()))), count(cwot_transfer_mails())));
    cwot_check('stale lock: removed afterwards', null, cwot_lock_row($stale_lock));

    $racing = cwot_fixture_order('processing');
    CWOT_Norway_Transfer::record(wc_get_order($racing->get_id()), $admin->ID);
    $stale_copy = new WC_Order(); // a copy as it was before the other request saved
    $stale_copy->set_id($racing->get_id());
    $stale_copy->set_status('processing');
    cwot_check('re-read under the lock: an outdated order object is refused', false, CWOT_Norway_Transfer::record($stale_copy, $admin->ID));
    cwot_check('re-read under the lock: still one entry', 1, count(CWOT_Norway_Transfer::get_entries(wc_get_order($racing->get_id()))));

    cwot_check('after record: no lock remains', null, cwot_lock_row('cwot_nt_lock_' . $fresh->get_id()));
    cwot_check('after mistake: no lock remains', true, (function () use ($stale) {
        $marked = CWOT_Norway_Transfer::mark_mistake(wc_get_order($stale->get_id()), get_current_user_id());
        return $marked && null === cwot_lock_row('cwot_nt_lock_' . $stale->get_id());
    })());
} finally {
    foreach ($cwot_orders as $id) {
        delete_option('cwot_nt_lock_' . $id);
        $o = wc_get_order($id);
        if ($o) {
            $o->delete(true);
        }
    }
}

echo $cwot_failures ? "\n{$cwot_failures} failed\n" : "\nAll passed\n";
exit($cwot_failures ? 1 : 0);
