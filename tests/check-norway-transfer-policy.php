<?php
/**
 * Checks CWOT_Norway_Transfer_Policy (#137), the pure seam that decides whether a
 * Norway transfer can be recorded or marked as a mistake, whether the customer
 * email goes out, and which date the customer is shown.
 *
 * Needs no WordPress:
 *
 *     php tests/check-norway-transfer-policy.php
 *
 * Exits 0 when every case passes, 1 on any failure.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__) . '/includes/class-cwot-norway-transfer-policy.php';

$failures = 0;

function check($label, $expected, $actual) {
    global $failures;
    if ($expected === $actual) {
        echo "PASS  {$label}\n";
        return;
    }
    ++$failures;
    echo "FAIL  {$label}\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
}

$P     = 'CWOT_Norway_Transfer_Policy';
$ANNA  = 7;
$OLA   = 9;
$DAY_1 = 1795000000; // 2026-11-18
$DAY_2 = $DAY_1 + 86400;
$DAY_3 = $DAY_2 + 86400;

// --- First transfer -----------------------------------------------------------

$entries = array();
check('first: a processing order with no transfer can be recorded', true, $P::can_record($entries, 'processing'));
check('first: nothing to mark as a mistake yet', false, $P::can_mark_mistake($entries, 'processing'));
check('first: no date for the customer yet', null, $P::customer_date($entries, null));

$entries = $P::record($entries, 'processing', $ANNA, $DAY_1);
check('first: the entry stores the click and who clicked', array(
    array('recorded_at' => $DAY_1, 'user_id' => $ANNA, 'mistake' => null),
), $entries);
check('first: the entry is the valid transfer', $entries[0], $P::valid_transfer($entries));
check('first: the email goes out when none was sent', true, $P::should_send_email(null));
check('first: the customer sees the date they were told', $DAY_1, $P::customer_date($entries, $DAY_1));

// --- Double click -------------------------------------------------------------

$once = $P::record(array(), 'processing', $ANNA, $DAY_1);
check('double click: a second record is refused', null, $P::record($once, 'processing', $ANNA, $DAY_1 + 1));
check('double click: the button is no longer active', false, $P::can_record($once, 'processing'));
check('double click: an email already sent is not sent again', false, $P::should_send_email($DAY_1));

// --- Mistake, then the real transfer ------------------------------------------

$entries = $P::record(array(), 'processing', $ANNA, $DAY_1);
check('mistake: a valid transfer of a processing order can be marked', true, $P::can_mark_mistake($entries, 'processing'));

$entries = $P::mark_mistake($entries, 'processing', $OLA, $DAY_2);
check('mistake: the entry stays, with the mark and who made it', array(
    array('recorded_at' => $DAY_1, 'user_id' => $ANNA, 'mistake' => array('marked_at' => $DAY_2, 'user_id' => $OLA)),
), $entries);
check('mistake: no valid transfer is left', null, $P::valid_transfer($entries));
check('mistake: it cannot be marked twice', null, $P::mark_mistake($entries, 'processing', $OLA, $DAY_2 + 1));
check('mistake: the button is active again', true, $P::can_record($entries, 'processing'));
check('mistake: the customer still sees the date they were told', $DAY_1, $P::customer_date($entries, $DAY_1));

$entries = $P::record($entries, 'processing', $ANNA, $DAY_3);
check('re-record: the real transfer is appended with its own date', array($DAY_1, $DAY_3), array_column($entries, 'recorded_at'));
check('re-record: it is the valid transfer', $DAY_3, $P::valid_transfer($entries)['recorded_at']);
check('re-record: no second email, the first one went out', false, $P::should_send_email($DAY_1));
check('re-record: the customer date does not move', $DAY_1, $P::customer_date($entries, $DAY_1));

// --- Email off, then a re-record after a mistake ------------------------------

// The first click went out with the email turned off: nothing was sent.
$entries = $P::record(array(), 'processing', $ANNA, $DAY_1);
$sent_at = null;
check('email off: the customer is shown the first transfer', $DAY_1, $P::customer_date($entries, $sent_at));

$entries = $P::mark_mistake($entries, 'processing', $OLA, $DAY_2);
$entries = $P::record($entries, 'processing', $ANNA, $DAY_3);
check('email on again: the re-record sends the email', true, $P::should_send_email($sent_at));
$sent_at = $DAY_3;
check('email on again: the customer is shown the transfer they were emailed about', $DAY_3, $P::customer_date($entries, $sent_at));

// --- Bulk action over mixed statuses ------------------------------------------

$recorded_once = $P::record(array(), 'processing', $ANNA, $DAY_1);
$mistaken      = $P::mark_mistake($recorded_once, 'processing', $OLA, $DAY_2);
$selection     = array(
    'processing, no transfer'       => array(array(), 'processing'),
    'processing, already recorded'  => array($recorded_once, 'processing'),
    'processing, only a mistake'    => array($mistaken, 'processing'),
    'pending'                       => array(array(), 'pending'),
    'on-hold'                       => array(array(), 'on-hold'),
    'completed'                     => array(array(), 'completed'),
    'cancelled'                     => array(array(), 'cancelled'),
);
$picked = array();
foreach ($selection as $label => $case) {
    if (null !== $P::record($case[0], $case[1], $ANNA, $DAY_3)) {
        $picked[] = $label;
    }
}
check('bulk: only processing orders without a valid transfer are recorded', array(
    'processing, no transfer',
    'processing, only a mistake',
), $picked);

// --- Completed ----------------------------------------------------------------

check('completed without a transfer: nothing to record', false, $P::can_record(array(), 'completed'));
check('completed without a transfer: no date for the customer', null, $P::customer_date(array(), null));
check('completed with a transfer: it can no longer be marked as a mistake', null, $P::mark_mistake($recorded_once, 'completed', $OLA, $DAY_3));
check('completed with a transfer: the customer still sees the date', $DAY_1, $P::customer_date($recorded_once, $DAY_1));

echo $failures ? "\n{$failures} failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
