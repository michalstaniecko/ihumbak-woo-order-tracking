# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Carramba WooCommerce Order Tracking is a WordPress/WooCommerce plugin for managing shipping company profiles and attaching tracking information to customer orders. It displays tracking links in order emails and the customer account area.

**Requirements:** WordPress 5.0+, WooCommerce 4.0+, PHP 7.4+

## Development Commands

No build tools or linting configuration exist. This is a traditional WordPress plugin developed without npm/composer.

Checks live in `tests/` (left out of the release zip) and print PASS/FAIL per case:

```bash
# The Norway transfer rules, no WordPress needed
php tests/check-norway-transfer-policy.php

# End to end against WooCommerce: creates fixture orders, deletes them again.
# Mail is captured by pre_wp_mail; skip any plugin that replaces wp_mail().
wp --skip-plugins=transmail eval-file wp-content/plugins/carramba-woo-order-tracking/tests/check-norway-transfer-wp.php
```

Translations: `languages/*.po` are edited by hand and compiled with `msgfmt -o x.mo x.po`; commit both. Customer-facing strings get `nb_NO`, admin strings `pl_PL`.

To develop locally:
1. Symlink or copy the plugin to a WordPress installation's `/wp-content/plugins/` directory
2. Activate via WordPress admin or WP-CLI: `wp plugin activate carramba-woo-order-tracking`

## Architecture

### Class Structure (Singleton Pattern)

All core classes use `get_instance()` singleton pattern and are initialized in the main plugin file.

| Class | File | Responsibility |
|-------|------|----------------|
| `CWOT_Database` | `includes/class-cwot-database.php` | Shipper CRUD, table creation, default data |
| `CWOT_Admin` | `includes/class-cwot-admin.php` | Admin menu, settings page, form handling |
| `CWOT_Order_Tracking` | `includes/class-cwot-order-tracking.php` | Order meta box, tracking data save/retrieve, HPOS compatibility |
| `CWOT_Email` | `includes/class-cwot-email.php` | Email integration, frontend order details display |
| `CWOT_Norway_Transfer` | `includes/class-cwot-norway-transfer.php` | Norway transfer: record/mistake, list + bulk actions, meta box, My account line |
| `CWOT_Norway_Transfer_Policy` | `includes/class-cwot-norway-transfer-policy.php` | Pure rules of the Norway transfer (no WordPress) |
| `CWOT_Email_Norway_Transfer` | `includes/class-cwot-email-norway-transfer.php` | `WC_Email` «order being prepared for delivery» |

### Key Files

- **Entry point:** `carramba-woo-order-tracking.php` - Plugin bootstrap, activation/deactivation hooks
- **Templates:** `templates/admin/` - Settings page, shipper form, shippers list
- **Assets:** `assets/js/admin.js` (validation, delete confirm), `assets/js/order.js` (dynamic tracking fields)

### Database

- **Custom table:** `{prefix}_cwot_shippers` - Stores shipping company profiles
- **Order meta keys:**
  - `_cwot_tracking_shipper_id` - Selected shipper ID
  - `_cwot_tracking_shipper_name` - Shipper name snapshot (for deleted shipper fallback)
  - `_cwot_tracking_url` - Tracking URL template snapshot (for deleted shipper fallback)
  - `_cwot_tracking_numbers` - Array of tracking numbers
  - `_cwot_tracking_number` - Legacy single tracking (backward compat)
  - `_cwot_tracking_email_sent_at` - Timestamp when tracking email was sent
  - `_cwot_norway_transfers` - Norway transfer list: `{recorded_at, user_id, mistake: null|{marked_at, user_id}}`, never pruned
  - `_cwot_norway_transfer_email_sent_at` - `recorded_at` of the transfer whose customer email actually went out

### Norway transfer

The first leg of a two-leg delivery (Poland → Norway), recorded on a `processing` order as a dated entry, never as an order status. A wrong record is marked as a mistake, not deleted, and can then be recorded again. The customer email goes out on the first transfer for which it actually sends, never twice; the customer is never told about a mistake. All eligibility rules live in `CWOT_Norway_Transfer_Policy`, so change them there and in its check.

### HPOS Compatibility

The plugin supports WooCommerce High-Performance Order Storage. `CWOT_Order_Tracking` handles both HPOS and legacy post meta storage transparently.

## Coding Conventions

- All admin forms use WordPress nonce verification
- Output escaping via `esc_html()`, `esc_attr()`, `esc_url()`
- Capability checks use WooCommerce's `manage_woocommerce` capability
- Tracking URLs use `{tracking_number}` placeholder pattern
- Text domain: `carramba-woo-order-tracking`
