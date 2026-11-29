<?php
/**
 * The rules of the Norway transfer, with no WordPress in them.
 *
 * A transfer list is an array of entries, oldest first:
 *
 *     array(
 *         'recorded_at' => int UTC timestamp of the click,
 *         'user_id'     => int who clicked,
 *         'mistake'     => null | array('marked_at' => int, 'user_id' => int),
 *     )
 *
 * Entries are never removed. A mistake is a mark on an entry.
 */

// Prevent direct access (the policy check runs it from the CLI without WordPress)
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

class CWOT_Norway_Transfer_Policy {

    /**
     * The order status a transfer can be recorded or corrected in.
     */
    const STATUS = 'processing';

    /**
     * The latest entry with no mistake mark, or null.
     */
    public static function valid_transfer(array $entries) {
        for ($i = count($entries) - 1; $i >= 0; $i--) {
            if (empty($entries[$i]['mistake'])) {
                return $entries[$i];
            }
        }
        return null;
    }

    public static function can_record(array $entries, $status) {
        return $status === self::STATUS && null === self::valid_transfer($entries);
    }

    public static function can_mark_mistake(array $entries, $status) {
        return $status === self::STATUS && null !== self::valid_transfer($entries);
    }

    /**
     * The list with a new transfer appended, or null when one cannot be recorded.
     */
    public static function record(array $entries, $status, $user_id, $now) {
        if (!self::can_record($entries, $status)) {
            return null;
        }
        $entries[] = array(
            'recorded_at' => (int) $now,
            'user_id'     => (int) $user_id,
            'mistake'     => null,
        );
        return $entries;
    }

    /**
     * The list with the valid transfer marked as a mistake, or null when there
     * is nothing to mark.
     */
    public static function mark_mistake(array $entries, $status, $user_id, $now) {
        if (!self::can_mark_mistake($entries, $status)) {
            return null;
        }
        for ($i = count($entries) - 1; $i >= 0; $i--) {
            if (empty($entries[$i]['mistake'])) {
                $entries[$i]['mistake'] = array(
                    'marked_at' => (int) $now,
                    'user_id'   => (int) $user_id,
                );
                break;
            }
        }
        return $entries;
    }

    /**
     * Whether recording a transfer now sends the customer email: only while no
     * email has gone out for this order.
     *
     * @param int|null $email_sent_at When the email was sent, null if never.
     */
    public static function should_send_email($email_sent_at) {
        return empty($email_sent_at);
    }

    /**
     * The date the customer is shown: when they were emailed, or the first
     * transfer if they never were. Mistake marks do not change it.
     *
     * @param int|null $email_sent_at Timestamp of the transfer whose email was sent.
     * @return int|null
     */
    public static function customer_date(array $entries, $email_sent_at) {
        if (!empty($email_sent_at)) {
            return (int) $email_sent_at;
        }
        return $entries ? (int) $entries[0]['recorded_at'] : null;
    }
}
