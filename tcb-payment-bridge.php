<?php
/*
Plugin Name: TCB Custom Checkout Bridge
Plugin URI: https://github.com/fareed-rifaideen-ecom/tcb-payment-bridge
Description: Custom checkout bridge with dynamic pricing, CSV exports, Trash/Restore, manual counter entry, Option A optimized order tables, interactive detail cards, Prepared & Picked Up tracking, channel & fulfillment tile toggles, private post-deadline booking link with Dubai-time date rollover, branded HTML emails, mobile-optimized PIN-protected FOH portal, and deadline enforcement.
Version: 6.9
Author: Fareed M Rifaideen
*/

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'TCB_BRIDGE_DB_VERSION', '6.7' );

// ==========================================
// 1. DATABASE SETUP & AUTO-MIGRATION
// ==========================================
register_activation_hook( __FILE__, 'tcb_create_local_transaction_table' );
add_action( 'plugins_loaded', 'tcb_maybe_upgrade_db' );

function tcb_maybe_upgrade_db() {
    if ( get_option( 'tcb_bridge_db_version' ) !== TCB_BRIDGE_DB_VERSION ) {
        tcb_create_local_transaction_table();
        update_option( 'tcb_bridge_db_version', TCB_BRIDGE_DB_VERSION );
    }
}

function tcb_create_local_transaction_table() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        order_ref varchar(50) NOT NULL,
        item_name varchar(150) DEFAULT '' NOT NULL,
        customer_name varchar(100) NOT NULL,
        customer_email varchar(100) DEFAULT '' NOT NULL,
        customer_phone varchar(50) DEFAULT '' NOT NULL,
        preferred_date varchar(50) DEFAULT '' NOT NULL,
        notes text,
        sets int(3) NOT NULL,
        promo_code varchar(50) DEFAULT '' NOT NULL,
        discount_amount decimal(10,2) DEFAULT 0 NOT NULL,
        amount decimal(10,2) NOT NULL,
        ngenius_ref varchar(100) DEFAULT '' NOT NULL,
        status varchar(50) DEFAULT 'Pending' NOT NULL,
        order_source varchar(50) DEFAULT 'Online' NOT NULL,
        is_prepared tinyint(1) DEFAULT 0 NOT NULL,
        prepared_at datetime DEFAULT NULL,
        is_picked_up tinyint(1) DEFAULT 0 NOT NULL,
        picked_up_at datetime DEFAULT NULL,
        is_trashed tinyint(1) DEFAULT 0 NOT NULL,
        order_date datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql ); 
}

// ==========================================
// 1B. STATUS, CHANNEL & FULFILLMENT HELPERS
// ==========================================
function tcb_normalize_phone_key($phone) {
    $digits = preg_replace('/\D+/', '', (string) $phone);
    $len = strlen($digits);
    if ($len >= 9) {
        return substr($digits, -9); // Matches +971 50..., 00971 50..., and 050...
    }
    return ($len >= 7) ? $digits : '';
}

function tcb_get_confirmed_contact_sets() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $confirmed_rows = $wpdb->get_results(
        "SELECT customer_email, customer_phone FROM $table_name WHERE is_trashed = 0 AND (status LIKE 'Paid%' OR status LIKE 'Confirmed%')",
        ARRAY_A
    );

    $emails = array();
    $phones = array();

    if (!empty($confirmed_rows)) {
        foreach ($confirmed_rows as $r) {
            $em = strtolower(trim((string) $r['customer_email']));
            $ph = tcb_normalize_phone_key($r['customer_phone']);
            if ($em !== '') { $emails[$em] = true; }
            if ($ph !== '') { $phones[$ph] = true; }
        }
    }

    return array(
        'emails' => $emails,
        'phones' => $phones,
    );
}

function tcb_classify_order_status($status, $email, $phone, $confirmed_lookup) {
    $is_paid        = (stripos((string) $status, 'Paid') !== false);
    $is_confirmed   = ($is_paid || stripos((string) $status, 'Confirmed') !== false);
    $is_raw_pending = (!$is_confirmed && stripos((string) $status, 'Pending') !== false);

    $has_confirmed_order = false;
    if ($is_raw_pending) {
        $em = strtolower(trim((string) $email));
        $ph = tcb_normalize_phone_key($phone);
        if (($em !== '' && isset($confirmed_lookup['emails'][$em])) || ($ph !== '' && isset($confirmed_lookup['phones'][$ph]))) {
            $has_confirmed_order = true;
        }
    }

    $is_resolved_pending   = ($is_raw_pending && $has_confirmed_order);
    $is_unresolved_pending = ($is_raw_pending && !$has_confirmed_order);
    $is_failed             = (!$is_confirmed && !$is_raw_pending);

    return array(
        'is_paid'               => $is_paid,
        'is_confirmed'          => $is_confirmed,
        'is_raw_pending'        => $is_raw_pending,
        'is_pending'            => $is_unresolved_pending,
        'is_resolved_pending'   => $is_resolved_pending,
        'is_failed'             => $is_failed,
    );
}

function tcb_is_pos_order($order_source) {
    return (stripos((string) $order_source, 'Manual') !== false);
}

function tcb_format_compact_status($raw_status, $is_resolved_pending = false) {
    if ($is_resolved_pending) {
        return 'Completed Later';
    }
    $s = trim((string) $raw_status);
    $low = strtolower($s);
    if (strpos($low, 'counter card') !== false)   { return 'Paid · Card'; }
    if (strpos($low, 'counter cash') !== false)   { return 'Paid · Cash'; }
    if (strpos($low, 'bank transfer') !== false)  { return 'Paid · Bank'; }
    if (strpos($low, 'vip') !== false)            { return 'Paid · VIP'; }
    if (strpos($low, 'pay on pickup') !== false)  { return 'Pay on Pickup'; }
    if (strpos($low, 'paid') === 0)               { return 'Paid'; }
    if (strpos($low, 'confirmed') === 0)          { return 'Confirmed'; }
    if (strpos($low, 'pending') === 0)            { return 'Pending'; }
    if (strpos($low, 'failed') === 0)             { return 'Declined'; }
    return $s;
}

function tcb_format_timestamp_display($mysql_dt) {
    if (empty($mysql_dt) || $mysql_dt === '0000-00-00 00:00:00') {
        return '';
    }
    $ts = strtotime($mysql_dt);
    return ($ts !== false) ? date('M j · g:i A', $ts) : '';
}

function tcb_get_dashboard_summary_metrics() {
    global $wpdb;
    $table_name       = $wpdb->prefix . 'tcb_transactions';
    $confirmed_lookup = tcb_get_confirmed_contact_sets();
    $rows             = $wpdb->get_results("SELECT status, order_source, sets, customer_email, customer_phone, is_prepared, is_picked_up FROM $table_name WHERE is_trashed = 0", ARRAY_A);

    $metrics = array(
        'active_orders'    => count($rows),
        'confirmed_orders' => 0,
        'confirmed_sets'   => 0,
        'pending_orders'   => 0,
        'online_orders'    => 0,
        'online_sets'      => 0,
        'pos_orders'       => 0,
        'pos_sets'         => 0,
        'prepared_orders'  => 0,
        'prepared_sets'    => 0,
        'picked_up_orders' => 0,
        'picked_up_sets'   => 0,
    );

    foreach ($rows as $r) {
        $cls  = tcb_classify_order_status($r['status'], $r['customer_email'], $r['customer_phone'], $confirmed_lookup);
        $sets = (int) $r['sets'];
        if ($cls['is_confirmed']) {
            $metrics['confirmed_orders']++;
            $metrics['confirmed_sets'] += $sets;

            if (tcb_is_pos_order($r['order_source'])) {
                $metrics['pos_orders']++;
                $metrics['pos_sets'] += $sets;
            } else {
                $metrics['online_orders']++;
                $metrics['online_sets'] += $sets;
            }

            if ((int) $r['is_prepared'] === 1) {
                $metrics['prepared_orders']++;
                $metrics['prepared_sets'] += $sets;
            }
            if ((int) $r['is_picked_up'] === 1) {
                $metrics['picked_up_orders']++;
                $metrics['picked_up_sets'] += $sets;
            }
        } elseif ($cls['is_pending']) {
            $metrics['pending_orders']++;
        }
    }

    return $metrics;
}

function tcb_update_order_fulfillment($order_id, $field, $state) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $order_id   = intval($order_id);
    $state      = $state ? 1 : 0;

    if ($order_id < 1 || !in_array($field, array('prepared', 'picked_up'), true)) {
        return new WP_Error('invalid_params', 'Invalid fulfillment update request.');
    }

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE id = %d AND is_trashed = 0", $order_id), ARRAY_A);
    if (!$row) {
        return new WP_Error('not_found', 'Order not found.');
    }

    $is_confirmed = (stripos($row['status'], 'Paid') !== false || stripos($row['status'], 'Confirmed') !== false);
    if (!$is_confirmed) {
        return new WP_Error('not_confirmed', 'Only confirmed orders can be marked Prepared or Picked Up.');
    }

    $now = current_time('mysql');

    $is_prepared  = (int) $row['is_prepared'];
    $prepared_at  = !empty($row['prepared_at']) ? $row['prepared_at'] : null;
    $is_picked_up = (int) $row['is_picked_up'];
    $picked_up_at = !empty($row['picked_up_at']) ? $row['picked_up_at'] : null;

    if ($field === 'prepared') {
        $is_prepared = $state;
        if ($state === 1) {
            if (empty($prepared_at)) { $prepared_at = $now; }
        } else {
            // Unchecking Prepared also clears Picked Up
            $prepared_at  = null;
            $is_picked_up = 0;
            $picked_up_at = null;
        }
    } else {
        $is_picked_up = $state;
        if ($state === 1) {
            $picked_up_at = $now;
            // Marking Picked Up automatically marks Prepared
            if ($is_prepared !== 1) {
                $is_prepared = 1;
                if (empty($prepared_at)) { $prepared_at = $now; }
            }
        } else {
            $picked_up_at = null;
        }
    }

    $updated = $wpdb->update(
        $table_name,
        array(
            'is_prepared'  => $is_prepared,
            'prepared_at'  => $prepared_at,
            'is_picked_up' => $is_picked_up,
            'picked_up_at' => $picked_up_at,
        ),
        array('id' => $order_id),
        array('%d', '%s', '%d', '%s'),
        array('%d')
    );

    if ($updated === false) {
        return new WP_Error('db_error', 'Database error updating fulfillment status.');
    }

    return array(
        'id'                  => $order_id,
        'order_ref'           => $row['order_ref'],
        'is_prepared'         => $is_prepared === 1,
        'prepared_at_display' => tcb_format_timestamp_display($prepared_at),
        'is_picked_up'        => $is_picked_up === 1,
        'picked_up_at_display'=> tcb_format_timestamp_display($picked_up_at),
        'metrics'             => tcb_get_dashboard_summary_metrics(),
    );
}

// ==========================================
// 2. ADMIN MENUS, ASSETS & ORDER DASHBOARD
// ==========================================
add_action('admin_menu', 'tcb_register_admin_menus');
add_action('admin_enqueue_scripts', 'tcb_enqueue_admin_media');

function tcb_enqueue_admin_media() {
    if (isset($_GET['page']) && $_GET['page'] === 'tcb-settings') {
        wp_enqueue_media();
    }
}

function tcb_register_admin_menus() {
    add_menu_page('Catering Orders', 'Catering Orders', 'manage_options', 'tcb-turkey-orders', 'tcb_render_order_dashboard', 'dashicons-list-view', 56);
    add_submenu_page('tcb-turkey-orders', 'View Orders', 'View Orders', 'manage_options', 'tcb-turkey-orders', 'tcb_render_order_dashboard');
    add_submenu_page('tcb-turkey-orders', 'Settings', 'Settings', 'manage_options', 'tcb-settings', 'tcb_render_settings_page');
}

function tcb_get_manual_status_options() {
    return array(
        'Paid - Counter Card',
        'Paid - Counter Cash',
        'Paid - Bank Transfer',
        'Confirmed - Pay on Pickup',
    );
}

add_action('wp_ajax_tcb_admin_toggle_fulfillment', 'tcb_ajax_admin_toggle_fulfillment');

function tcb_ajax_admin_toggle_fulfillment() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized.');
    }
    if (!check_ajax_referer('tcb_admin_fulfillment_action', 'nonce', false)) {
        wp_send_json_error('Security check failed. Please reload the page.');
    }

    $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
    $field    = isset($_POST['field']) ? sanitize_key($_POST['field']) : '';
    $state    = (isset($_POST['state']) && $_POST['state'] === '1') ? 1 : 0;

    $result = tcb_update_order_fulfillment($order_id, $field, $state);
    if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
    }

    wp_send_json_success($result);
}

function tcb_render_order_dashboard() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';

    $view = ( isset($_GET['view']) && $_GET['view'] === 'trash' ) ? 'trash' : 'all';
    $allowed_filters = array('confirmed', 'pending', 'online', 'pos', 'prepared', 'picked_up');
    $status_filter   = isset($_GET['status']) ? sanitize_key($_GET['status']) : '';
    if (!in_array($status_filter, $allowed_filters, true)) {
        $status_filter = '';
    }
    $sort_by = ( isset($_GET['sort']) && $_GET['sort'] === 'pickup' ) ? 'pickup' : 'placed';

    $trash_count      = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table_name WHERE is_trashed = 1");
    $confirmed_lookup = tcb_get_confirmed_contact_sets();
    $metrics          = tcb_get_dashboard_summary_metrics();

    $raw_rows = ($view === 'trash')
        ? $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 1 ORDER BY order_date DESC LIMIT 250")
        : $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 0 ORDER BY order_date DESC LIMIT 300");

    $filtered_rows = array();
    foreach ($raw_rows as $row) {
        $cls = tcb_classify_order_status($row->status, $row->customer_email, $row->customer_phone, $confirmed_lookup);
        $is_pos = tcb_is_pos_order($row->order_source);

        if ($view === 'all' && $status_filter !== '') {
            if ($status_filter === 'confirmed' && !$cls['is_confirmed']) { continue; }
            if ($status_filter === 'pending' && !$cls['is_pending'])     { continue; }
            if ($status_filter === 'online' && (!$cls['is_confirmed'] || $is_pos)) { continue; }
            if ($status_filter === 'pos' && (!$cls['is_confirmed'] || !$is_pos))   { continue; }
            if ($status_filter === 'prepared' && (!$cls['is_confirmed'] || (int) $row->is_prepared !== 1))   { continue; }
            if ($status_filter === 'picked_up' && (!$cls['is_confirmed'] || (int) $row->is_picked_up !== 1)) { continue; }
        }
        $filtered_rows[] = $row;
    }

    if ($sort_by === 'pickup') {
        usort($filtered_rows, function($a, $b) {
            $sa = tcb_parse_pickup_schedule($a->preferred_date);
            $sb = tcb_parse_pickup_schedule($b->preferred_date);
            $cmp = strcmp($sa['sort_key'], $sb['sort_key']);
            if ($cmp !== 0) { return $cmp; }
            return strcmp($b->order_date, $a->order_date);
        });
    }

    $results = array_slice($filtered_rows, 0, 250);

    $base_url = admin_url('admin.php?page=tcb-turkey-orders');
    $tile_url = function($key) use ($base_url, $view, $status_filter, $sort_by) {
        $args = array();
        if ($sort_by === 'pickup') { $args['sort'] = 'pickup'; }
        if (!($view === 'all' && $status_filter === $key)) {
            $args['status'] = $key;
        }
        return empty($args) ? $base_url : add_query_arg($args, $base_url);
    };

    $sort_pickup_url = add_query_arg(array_filter(array('view' => ($view === 'trash' ? 'trash' : null), 'status' => ($status_filter ?: null), 'sort' => 'pickup')), $base_url);
    $sort_placed_url = add_query_arg(array_filter(array('view' => ($view === 'trash' ? 'trash' : null), 'status' => ($status_filter ?: null), 'sort' => 'placed')), $base_url);
    $export_url      = wp_nonce_url(admin_url('admin.php?action=tcb_export_csv'), 'tcb_export_csv_action');
    $fulfill_nonce   = wp_create_nonce('tcb_admin_fulfillment_action');

    $admin_orders_map = array();
    foreach ($results as $row) {
        $schedule       = tcb_parse_pickup_schedule($row->preferred_date);
        $cls            = tcb_classify_order_status($row->status, $row->customer_email, $row->customer_phone, $confirmed_lookup);
        $display_status = $cls['is_resolved_pending'] ? 'Pending (Completed Later)' : $row->status;

        $admin_orders_map[(int) $row->id] = array(
            'id'                   => (int) $row->id,
            'order_ref'            => $row->order_ref,
            'order_source'         => !empty($row->order_source) ? $row->order_source : 'Online',
            'item_name'            => $row->item_name,
            'customer_name'        => $row->customer_name,
            'customer_email'       => $row->customer_email,
            'customer_phone'       => $row->customer_phone,
            'pickup_date'          => $schedule['date'],
            'pickup_short_date'    => $schedule['short_date'],
            'pickup_time'          => $schedule['time'],
            'sets'                 => (int) $row->sets,
            'promo_code'           => $row->promo_code,
            'discount_amount'      => number_format((float) $row->discount_amount, 2),
            'discount_raw'         => (float) $row->discount_amount,
            'amount'               => number_format((float) $row->amount, 2),
            'ngenius_ref'          => $row->ngenius_ref,
            'status'               => $display_status,
            'compact_status'       => tcb_format_compact_status($row->status, $cls['is_resolved_pending']),
            'is_confirmed'         => $cls['is_confirmed'],
            'is_resolved_pending'  => $cls['is_resolved_pending'],
            'is_prepared'          => (int) $row->is_prepared === 1,
            'prepared_at_display'  => tcb_format_timestamp_display($row->prepared_at),
            'is_picked_up'         => (int) $row->is_picked_up === 1,
            'picked_up_at_display' => tcb_format_timestamp_display($row->picked_up_at),
            'notes'                => (string) $row->notes,
            'order_date'           => date('M j, Y · g:i A', strtotime($row->order_date)),
        );
    }
    ?>
    <style>
      .tcb-adm-tiles { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:12px; margin:16px 0 14px; max-width:1080px; }
      .tcb-adm-tile { display:block; text-decoration:none; border-radius:12px; padding:14px 16px; border:2px solid transparent; transition:transform .15s ease, box-shadow .15s ease, border-color .15s ease, background-color .15s ease; }
      .tcb-adm-tile:hover { transform:translateY(-2px); }
      .tcb-adm-tile:focus { outline:none; }
      .tcb-adm-tile--green  { background:#edf7df; border-color:#cbe3b8; }
      .tcb-adm-tile--green:hover  { background:#e1f2cc; border-color:#176b3b; }
      .tcb-adm-tile--green .tcb-adm-tile__label  { color:#176b3b; }
      .tcb-adm-tile--green.is-active  { background:#e5f5d3; border-color:#176b3b; box-shadow:0 0 0 3px rgba(23,107,59,.15); }

      .tcb-adm-tile--amber  { background:#fffbeb; border-color:#f3d285; }
      .tcb-adm-tile--amber:hover  { background:#fef3c7; border-color:#b45309; }
      .tcb-adm-tile--amber .tcb-adm-tile__label  { color:#b45309; }
      .tcb-adm-tile--amber.is-active  { background:#fef3c7; border-color:#b45309; box-shadow:0 0 0 3px rgba(180,83,9,.16); }

      .tcb-adm-tile--teal   { background:#f0fdfa; border-color:#99f6e4; }
      .tcb-adm-tile--teal:hover   { background:#ccfbf1; border-color:#0f766e; }
      .tcb-adm-tile--teal .tcb-adm-tile__label   { color:#0f766e; }
      .tcb-adm-tile--teal.is-active   { background:#ccfbf1; border-color:#0f766e; box-shadow:0 0 0 3px rgba(15,118,110,.15); }

      .tcb-adm-tile--blue   { background:#f0f9ff; border-color:#bae6fd; }
      .tcb-adm-tile--blue:hover   { background:#e0f2fe; border-color:#0369a1; }
      .tcb-adm-tile--blue .tcb-adm-tile__label   { color:#0369a1; }
      .tcb-adm-tile--blue.is-active   { background:#e0f2fe; border-color:#0369a1; box-shadow:0 0 0 3px rgba(3,105,161,.15); }

      .tcb-adm-tile--indigo { background:#eef2ff; border-color:#c7d2fe; }
      .tcb-adm-tile--indigo:hover { background:#e0e7ff; border-color:#4338ca; }
      .tcb-adm-tile--indigo .tcb-adm-tile__label { color:#4338ca; }
      .tcb-adm-tile--indigo.is-active { background:#e0e7ff; border-color:#4338ca; box-shadow:0 0 0 3px rgba(67,56,202,.15); }

      .tcb-adm-tile--emerald { background:#ecfdf5; border-color:#a7f3d0; }
      .tcb-adm-tile--emerald:hover { background:#d1fae5; border-color:#047857; }
      .tcb-adm-tile--emerald .tcb-adm-tile__label { color:#047857; }
      .tcb-adm-tile--emerald.is-active { background:#d1fae5; border-color:#047857; box-shadow:0 0 0 3px rgba(4,120,87,.15); }

      .tcb-adm-tile__label { display:block; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.07em; }
      .tcb-adm-tile__val { display:block; font-size:26px; font-weight:800; color:#1d2327; margin-top:4px; line-height:1.1; }
      .tcb-adm-tile__hint { display:block; font-size:11px; color:#50575e; margin-top:4px; }

      .tcb-adm-bar { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px; margin-bottom:6px; }
      .tcb-adm-sort { font-size:12px; color:#50575e; display:flex; align-items:center; gap:6px; }
      .tcb-adm-sort a { text-decoration:none; padding:3px 9px; border-radius:999px; border:1px solid #dcdcde; background:#fff; color:#2c3338; font-weight:600; }
      .tcb-adm-sort a.is-current { background:#176b3b; border-color:#176b3b; color:#fff; }

      /* Option A Clean Admin Table */
      .tcb-adm-table { border-collapse:collapse; border:1px solid #dcdcde; background:#fff; border-radius:8px; overflow:hidden; table-layout:fixed; }
      .tcb-adm-table thead th { background:#f7faf4; color:#176b3b; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.05em; border-bottom:1px solid #dcdcde; padding:10px 12px; }
      .tcb-adm-table tbody tr.tcb-order-row { cursor:pointer; height:86px; }
      .tcb-adm-table tbody td { padding:10px 12px; vertical-align:middle; border-bottom:1px solid #eef2ec; line-height:1.35; overflow:hidden; }
      .tcb-order-row:hover td { background:#f5faf0 !important; }
      .tcb-adm-guest { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
      .tcb-adm-contact { display:flex; align-items:center; gap:8px; margin-top:2px; overflow:hidden; }
      .tcb-adm-email { font-size:12px; color:#50575e; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; min-width:0; }
      .tcb-adm-note { margin-top:4px; padding:3px 8px; background:#fffbeb; border-left:3px solid #d97706; border-radius:4px; font-size:11px; color:#78350f; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
      .tcb-nowrap { white-space:nowrap; }
      .tcb-tabular { font-variant-numeric:tabular-nums; }
      .tcb-qty-pill { display:inline-flex; align-items:center; justify-content:center; min-width:26px; height:24px; padding:0 7px; border-radius:999px; background:#edf7df; color:#176b3b; font-weight:800; font-size:13px; }
      .tcb-fulfill-cell { display:flex; flex-direction:column; gap:5px; }
      .tcb-fulfill-lbl { display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#1d2327; cursor:pointer; white-space:nowrap; user-select:none; }
      .tcb-fulfill-lbl input { margin:0; accent-color:#176b3b; }
      .tcb-fulfill-lbl.is-done { color:#176b3b; }

      .tcb-card-pill { display:inline-block; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; white-space:nowrap; line-height:1.3; }
      .tcb-card-pill--paid { background:#e6f6ea; color:#176b3b; }
      .tcb-card-pill--confirmed { background:#e0f2fe; color:#0369a1; }
      .tcb-card-pill--pending { background:#fef3c7; color:#92400e; }
      .tcb-card-pill--muted { background:#f1f5f9; color:#475569; }
      .tcb-card-pill--failed { background:#fee2e2; color:#991b1b; }
      .tcb-card-pill--src { background:#f1f5f9; color:#334155; }

      /* Admin Detail Card Modal */
      .tcb-adm-modal-bg { display:none; position:fixed; inset:0; z-index:100000; background:rgba(15,23,18,.58); padding:20px; overflow-y:auto; align-items:center; justify-content:center; }
      .tcb-adm-modal-bg.is-open { display:flex; }
      .tcb-adm-modal { background:#fff; border-radius:16px; width:100%; max-width:610px; overflow:hidden; box-shadow:0 24px 64px rgba(0,0,0,.28); margin:auto; font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; }
      .tcb-adm-modal-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:20px 24px 16px; border-bottom:1px solid #e5e7eb; }
      .tcb-adm-modal-body { padding:20px 24px; max-height:74vh; overflow-y:auto; }
      .tcb-adm-modal-foot { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px; padding:14px 24px; background:#f8fafc; border-top:1px solid #e5e7eb; }
      .tcb-card-spot { display:grid; grid-template-columns:1fr 1fr .75fr; gap:10px; background:#edf7df; border:1px solid #c6e4a8; border-radius:12px; padding:14px 16px; margin-bottom:16px; }
      .tcb-card-spot span { display:block; font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:#176b3b; }
      .tcb-card-spot strong { display:block; font-size:15px; color:#1d2327; margin-top:2px; }
      .tcb-card-fulfill-box { display:grid; grid-template-columns:1fr 1fr; gap:10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:12px 14px; margin-bottom:16px; }
      .tcb-card-fulfill-item label { display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; color:#1d2327; cursor:pointer; }
      .tcb-card-fulfill-item small { display:block; margin:3px 0 0 24px; font-size:11px; color:#64748b; }
      .tcb-card-sec { margin-bottom:16px; }
      .tcb-card-sec h4 { margin:0 0 8px; font-size:11px; text-transform:uppercase; letter-spacing:.07em; color:#64748b; }
      .tcb-card-grid { display:grid; grid-template-columns:1fr 1fr; gap:8px 16px; font-size:13px; }
      .tcb-card-grid div span { display:block; color:#64748b; font-size:11px; }
      .tcb-card-grid div strong { color:#1d2327; font-size:13px; word-break:break-word; }
      .tcb-card-notes { padding:10px 14px; background:#fffbeb; border-left:4px solid #d97706; border-radius:8px; font-size:13px; color:#78350f; white-space:pre-wrap; }
      .tcb-card-contact-btns { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
      .tcb-wa-btn { display:inline-flex; align-items:center; padding:5px 12px; border-radius:999px; background:#176b3b; color:#fff !important; font-size:12px; font-weight:700; text-decoration:none; }
      .tcb-call-btn { display:inline-flex; align-items:center; padding:5px 12px; border-radius:999px; background:#fff; border:1px solid #cbd5e1; color:#1d2327 !important; font-size:12px; font-weight:700; text-decoration:none; }

      @media(max-width:960px) {
        .tcb-adm-tiles { grid-template-columns:repeat(2, minmax(0, 1fr)); }
      }
      @media(max-width:640px) {
        .tcb-adm-tiles, .tcb-card-spot, .tcb-card-grid, .tcb-card-fulfill-box { grid-template-columns:1fr; }
      }
      @media print {
        body.tcb-printing-ticket * { visibility:hidden !important; }
        body.tcb-printing-ticket #tcb-admin-detail-modal,
        body.tcb-printing-ticket #tcb-admin-detail-modal * { visibility:visible !important; }
        body.tcb-printing-ticket #tcb-admin-detail-modal { position:fixed; inset:0; background:#fff !important; padding:0 !important; display:block !important; }
        body.tcb-printing-ticket .tcb-adm-modal { box-shadow:none !important; border:1px solid #ccc; max-width:100% !important; }
        body.tcb-printing-ticket .tcb-adm-modal-body { max-height:none !important; overflow:visible !important; }
        body.tcb-printing-ticket .tcb-adm-modal-foot,
        body.tcb-printing-ticket #tcb-adm-close-detail,
        body.tcb-printing-ticket .tcb-card-contact-btns { display:none !important; }
      }
    </style>

    <div class="wrap">
        <h1 class="wp-heading-inline">Checkout Bridge Orders</h1>
        <button type="button" id="tcb-toggle-manual-form" class="page-title-action" style="cursor:pointer;">+ Add Manual Order</button>
        <a href="<?php echo esc_url($export_url); ?>" class="page-title-action">Export Active to CSV</a>
        <hr class="wp-header-end">

        <?php if (isset($_GET['manual_added']) && $_GET['manual_added'] === '1') : ?>
            <div class="notice notice-success is-dismissible">
                <p>Manual counter order <strong><?php echo esc_html(sanitize_text_field($_GET['ref'] ?? '')); ?></strong> added to the orders list.</p>
            </div>
        <?php elseif (isset($_GET['manual_error']) && !empty($_GET['manual_error'])) : ?>
            <div class="notice notice-error is-dismissible">
                <p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['manual_error']))); ?></p>
            </div>
        <?php elseif (isset($_GET['trashed']) && $_GET['trashed'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order moved to Trash.</p></div>
        <?php elseif (isset($_GET['restored']) && $_GET['restored'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order restored from Trash.</p></div>
        <?php elseif (isset($_GET['deleted']) && $_GET['deleted'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order permanently deleted.</p></div>
        <?php endif; ?>

        <!-- Always-Visible 6-Tile Admin Dashboard -->
        <div class="tcb-adm-tiles">
            <a href="<?php echo esc_url($tile_url('confirmed')); ?>" class="tcb-adm-tile tcb-adm-tile--green <?php echo ($view === 'all' && $status_filter === 'confirmed') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">Confirmed Orders</span>
                <strong class="tcb-adm-tile__val" id="tcb-adm-stat-confirmed"><?php echo esc_html($metrics['confirmed_orders']); ?></strong>
                <span class="tcb-adm-tile__hint" id="tcb-adm-stat-confirmed-sub"><?php echo esc_html($metrics['confirmed_sets']); ?> total sets · Paid &amp; Pay on Pickup</span>
            </a>
            <a href="<?php echo esc_url($tile_url('pending')); ?>" class="tcb-adm-tile tcb-adm-tile--amber <?php echo ($view === 'all' && $status_filter === 'pending') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">Pending Orders</span>
                <strong class="tcb-adm-tile__val"><?php echo esc_html($metrics['pending_orders']); ?></strong>
                <span class="tcb-adm-tile__hint">No confirmed order yet</span>
            </a>
            <a href="<?php echo esc_url($tile_url('online')); ?>" class="tcb-adm-tile tcb-adm-tile--teal <?php echo ($view === 'all' && $status_filter === 'online') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">Online Orders</span>
                <strong class="tcb-adm-tile__val"><?php echo esc_html($metrics['online_orders']); ?></strong>
                <span class="tcb-adm-tile__hint"><?php echo esc_html($metrics['online_sets']); ?> sets · Confirmed website checkout</span>
            </a>
            <a href="<?php echo esc_url($tile_url('pos')); ?>" class="tcb-adm-tile tcb-adm-tile--blue <?php echo ($view === 'all' && $status_filter === 'pos') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">POS Orders</span>
                <strong class="tcb-adm-tile__val"><?php echo esc_html($metrics['pos_orders']); ?></strong>
                <span class="tcb-adm-tile__hint"><?php echo esc_html($metrics['pos_sets']); ?> sets · Confirmed counter / manual</span>
            </a>
            <a href="<?php echo esc_url($tile_url('prepared')); ?>" class="tcb-adm-tile tcb-adm-tile--indigo <?php echo ($view === 'all' && $status_filter === 'prepared') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">Prepared</span>
                <strong class="tcb-adm-tile__val" id="tcb-adm-stat-prepared"><?php echo esc_html($metrics['prepared_orders']); ?></strong>
                <span class="tcb-adm-tile__hint" id="tcb-adm-stat-prepared-sub"><?php echo esc_html($metrics['prepared_sets'] . ' / ' . $metrics['confirmed_sets']); ?> sets prepared</span>
            </a>
            <a href="<?php echo esc_url($tile_url('picked_up')); ?>" class="tcb-adm-tile tcb-adm-tile--emerald <?php echo ($view === 'all' && $status_filter === 'picked_up') ? 'is-active' : ''; ?>">
                <span class="tcb-adm-tile__label">Picked Up</span>
                <strong class="tcb-adm-tile__val" id="tcb-adm-stat-pickedup"><?php echo esc_html($metrics['picked_up_orders']); ?></strong>
                <span class="tcb-adm-tile__hint" id="tcb-adm-stat-pickedup-sub"><?php echo esc_html($metrics['picked_up_sets'] . ' / ' . $metrics['confirmed_sets']); ?> sets picked up</span>
            </a>
        </div>

        <!-- Collapsible Manual Over-the-Counter Order Form -->
        <div id="tcb-admin-manual-wrap" style="display:none; background:#fff; border:1px solid #c3c4c7; border-left:4px solid #176b3b; border-radius:6px; padding:18px 22px; margin:14px 0 18px; max-width:1080px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                <h2 style="margin:0; color:#176b3b;">Add Over-the-Counter / POS Order</h2>
                <button type="button" id="tcb-close-manual-form" class="button">Close</button>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="tcb-admin-manual-form">
                <input type="hidden" name="action" value="tcb_add_manual_order" />
                <?php wp_nonce_field('tcb_add_manual_order_action', 'tcb_manual_order_nonce'); ?>

                <div style="display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:14px;">
                    <div>
                        <label for="tcb_m_name" style="display:block; font-weight:600; margin-bottom:4px;">Customer Name *</label>
                        <input type="text" name="customer_name" id="tcb_m_name" class="regular-text" style="width:100%;" required />
                    </div>
                    <div>
                        <label for="tcb_m_phone" style="display:block; font-weight:600; margin-bottom:4px;">Mobile / WhatsApp *</label>
                        <input type="tel" name="customer_phone" id="tcb_m_phone" class="regular-text" style="width:100%;" required />
                    </div>
                    <div>
                        <label for="tcb_m_email" style="display:block; font-weight:600; margin-bottom:4px;">Email (Optional for walk-ins)</label>
                        <input type="email" name="customer_email" id="tcb_m_email" class="regular-text" style="width:100%;" placeholder="guest@example.com" />
                    </div>

                    <div>
                        <label for="tcb_m_item" style="display:block; font-weight:600; margin-bottom:4px;">Item Name *</label>
                        <input type="text" name="item_name" id="tcb_m_item" value="Turkey Takeaway 2026" class="regular-text" style="width:100%;" required />
                    </div>
                    <div>
                        <label for="tcb_m_sets" style="display:block; font-weight:600; margin-bottom:4px;">Quantity (Sets) *</label>
                        <input type="number" name="sets" id="tcb_m_sets" value="1" min="1" max="50" style="width:100%;" required />
                    </div>
                    <div>
                        <label for="tcb_m_amount" style="display:block; font-weight:600; margin-bottom:4px;">Final Amount (AED) *</label>
                        <input type="number" name="amount" id="tcb_m_amount" value="600.00" min="0" step="0.01" style="width:100%;" required />
                    </div>

                    <div>
                        <label for="tcb_m_date" style="display:block; font-weight:600; margin-bottom:4px;">Pickup Date *</label>
                        <input type="date" name="pickup_date" id="tcb_m_date" value="2026-12-24" style="width:100%;" required />
                    </div>
                    <div>
                        <label for="tcb_m_time" style="display:block; font-weight:600; margin-bottom:4px;">Pickup Time *</label>
                        <select name="pickup_time" id="tcb_m_time" style="width:100%;" required></select>
                    </div>
                    <div>
                        <label for="tcb_m_status" style="display:block; font-weight:600; margin-bottom:4px;">Payment Status *</label>
                        <select name="status" id="tcb_m_status" style="width:100%;" required>
                            <?php foreach (tcb_get_manual_status_options() as $opt) : ?>
                                <option value="<?php echo esc_attr($opt); ?>"><?php echo esc_html($opt); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="tcb_m_ref" style="display:block; font-weight:600; margin-bottom:4px;">POS Receipt / Ref (Optional)</label>
                        <input type="text" name="pos_ref" id="tcb_m_ref" class="regular-text" style="width:100%;" placeholder="e.g., POS-1042 or Counter" />
                    </div>
                    <div>
                        <label for="tcb_m_staff" style="display:block; font-weight:600; margin-bottom:4px;">Logged By Staff (Optional)</label>
                        <input type="text" name="staff_name" id="tcb_m_staff" class="regular-text" style="width:100%;" placeholder="Staff name or initials" />
                    </div>
                    <div>
                        <label for="tcb_m_notes" style="display:block; font-weight:600; margin-bottom:4px;">Additional Notes</label>
                        <input type="text" name="notes" id="tcb_m_notes" class="regular-text" style="width:100%;" placeholder="Allergies or special requests" />
                    </div>
                </div>

                <div style="margin-top:14px; display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:12px;">
                    <label style="font-weight:600;">
                        <input type="checkbox" name="send_email" value="yes" />
                        Send confirmation email now (Team + Customer if email provided)
                    </label>
                    <button type="submit" class="button button-primary">Save Manual Order</button>
                </div>
            </form>
        </div>

        <div class="tcb-adm-bar">
            <ul class="subsubsub" style="margin:0;">
                <li><a href="<?php echo esc_url($base_url); ?>" class="<?php echo ($view === 'all' && $status_filter === '') ? 'current' : ''; ?>">All <span class="count">(<?php echo esc_html($metrics['active_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('confirmed')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'confirmed') ? 'current' : ''; ?>">Confirmed <span class="count">(<?php echo esc_html($metrics['confirmed_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('pending')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'pending') ? 'current' : ''; ?>">Pending <span class="count">(<?php echo esc_html($metrics['pending_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('online')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'online') ? 'current' : ''; ?>">Online <span class="count">(<?php echo esc_html($metrics['online_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('pos')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'pos') ? 'current' : ''; ?>">POS <span class="count">(<?php echo esc_html($metrics['pos_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('prepared')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'prepared') ? 'current' : ''; ?>">Prepared <span class="count">(<?php echo esc_html($metrics['prepared_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url($tile_url('picked_up')); ?>" class="<?php echo ($view === 'all' && $status_filter === 'picked_up') ? 'current' : ''; ?>">Picked Up <span class="count">(<?php echo esc_html($metrics['picked_up_orders']); ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url(add_query_arg('view', 'trash', $base_url)); ?>" class="<?php echo ($view === 'trash') ? 'current' : ''; ?>">Trash <span class="count">(<?php echo esc_html($trash_count); ?>)</span></a></li>
            </ul>
            <div class="tcb-adm-sort">
                <span>Sort:</span>
                <a href="<?php echo esc_url($sort_placed_url); ?>" class="<?php echo ($sort_by === 'placed') ? 'is-current' : ''; ?>">Newest Placed</a>
                <a href="<?php echo esc_url($sort_pickup_url); ?>" class="<?php echo ($sort_by === 'pickup') ? 'is-current' : ''; ?>">Pickup Time</a>
            </div>
        </div>

        <table class="wp-list-table widefat fixed tcb-adm-table" style="margin-top:6px;">
            <thead>
                <tr>
                    <th style="width: 125px;">Pickup</th>
                    <th style="width: 180px;">Order &amp; Item</th>
                    <th>Customer &amp; Contact</th>
                    <th style="width: 55px; text-align:center;">Qty</th>
                    <th style="width: 105px;">Total</th>
                    <th style="width: 120px;">Fulfillment</th>
                    <th style="width: 128px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($results)) : ?>
                    <tr><td colspan="7" style="text-align:center; padding:24px; color:#64748b;"><?php echo ($view === 'trash') ? 'Trash is empty.' : 'No matching orders found.'; ?></td></tr>
                <?php else : ?>
                    <?php foreach ($results as $row) : 
                        $cls = tcb_classify_order_status($row->status, $row->customer_email, $row->customer_phone, $confirmed_lookup);
                        if ($cls['is_paid']) {
                            $pill_class = 'tcb-card-pill--paid';
                        } elseif ($cls['is_confirmed']) {
                            $pill_class = 'tcb-card-pill--confirmed';
                        } elseif ($cls['is_resolved_pending']) {
                            $pill_class = 'tcb-card-pill--muted';
                        } elseif ($cls['is_pending']) {
                            $pill_class = 'tcb-card-pill--pending';
                        } else {
                            $pill_class = 'tcb-card-pill--failed';
                        }

                        $schedule     = tcb_parse_pickup_schedule($row->preferred_date);
                        $source_label = !empty($row->order_source) ? $row->order_source : 'Online';
                        $is_manual    = tcb_is_pos_order($source_label);
                        $compact_st   = tcb_format_compact_status($row->status, $cls['is_resolved_pending']);
                        $is_prep      = (int) $row->is_prepared === 1;
                        $is_pick      = (int) $row->is_picked_up === 1;
                    ?>
                        <tr class="tcb-order-row" data-order-id="<?php echo esc_attr($row->id); ?>" title="Click to view full order card">
                            <td class="tcb-nowrap">
                                <strong style="color:#176b3b; font-size:13px;"><?php echo esc_html($schedule['short_date']); ?></strong><br>
                                <strong style="color:#1d2327; font-size:12px;"><?php echo esc_html($schedule['time']); ?></strong>
                            </td>
                            <td>
                                <strong class="tcb-nowrap"><?php echo esc_html($row->order_ref); ?></strong>
                                <?php if ($is_manual) : ?>
                                    <span style="display:inline-block; margin-left:4px; background:#e0f2fe; color:#0369a1; padding:1px 6px; border-radius:4px; font-size:10px; font-weight:700;">POS</span>
                                <?php endif; ?>
                                <br><span style="color:#50575e; font-size:12px;"><?php echo esc_html($row->item_name); ?></span>
                                <br><small class="tcb-nowrap" style="color:#8c8f94;">Placed <?php echo esc_html(date('M j · g:i A', strtotime($row->order_date))); ?></small>
                                <div class="row-actions">
                                    <span class="view"><a href="#" class="tcb-open-detail-link" data-order-id="<?php echo esc_attr($row->id); ?>">View Card</a> | </span>
                                    <?php if ($view === 'trash') : 
                                        $restore_url = wp_nonce_url(admin_url('admin-post.php?action=tcb_restore_order&id=' . $row->id), 'tcb_restore_order_' . $row->id);
                                        $perm_delete_url = wp_nonce_url(admin_url('admin-post.php?action=tcb_delete_order_permanent&id=' . $row->id), 'tcb_delete_order_permanent_' . $row->id);
                                    ?>
                                        <span class="untrash"><a href="<?php echo esc_url($restore_url); ?>">Restore</a> | </span>
                                        <span class="delete"><a href="<?php echo esc_url($perm_delete_url); ?>" style="color:#b32d2e;" onclick="return confirm('Permanently delete this order? This cannot be undone.');">Delete Permanently</a></span>
                                    <?php else : 
                                        $trash_url = wp_nonce_url(admin_url('admin-post.php?action=tcb_trash_order&id=' . $row->id), 'tcb_trash_order_' . $row->id);
                                    ?>
                                        <span class="trash"><a href="<?php echo esc_url($trash_url); ?>" style="color:#b32d2e;">Trash</a></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="tcb-adm-guest"><strong><?php echo esc_html($row->customer_name); ?></strong></div>
                                <div class="tcb-adm-contact">
                                    <span style="color:#176b3b; font-weight:600; white-space:nowrap;"><?php echo esc_html($row->customer_phone); ?></span>
                                    <?php if (!empty($row->customer_email)) : ?>
                                        <a class="tcb-adm-email" href="mailto:<?php echo esc_attr($row->customer_email); ?>" title="<?php echo esc_attr($row->customer_email); ?>"><?php echo esc_html($row->customer_email); ?></a>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($row->notes)) : ?>
                                    <div class="tcb-adm-note" title="<?php echo esc_attr($row->notes); ?>">
                                        <strong>Note:</strong> <?php echo esc_html($row->notes); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <span class="tcb-qty-pill"><?php echo esc_html($row->sets); ?></span>
                            </td>
                            <td class="tcb-nowrap tcb-tabular">
                                <strong>AED <?php echo esc_html(number_format((float)$row->amount, 2)); ?></strong>
                                <?php if($row->promo_code): ?>
                                    <br><span style="background:#edf7df; color:#176b3b; padding:1px 5px; border-radius:4px; font-size:10px; font-weight:700;"><?php echo esc_html($row->promo_code); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($cls['is_confirmed'] && $view !== 'trash') : ?>
                                    <div class="tcb-fulfill-cell">
                                        <label class="tcb-fulfill-lbl <?php echo $is_prep ? 'is-done' : ''; ?>">
                                            <input type="checkbox" class="tcb-adm-fulfill-cb" data-order-id="<?php echo esc_attr($row->id); ?>" data-field="prepared" <?php checked($is_prep); ?> />
                                            <span>Prepared</span>
                                        </label>
                                        <label class="tcb-fulfill-lbl <?php echo $is_pick ? 'is-done' : ''; ?>">
                                            <input type="checkbox" class="tcb-adm-fulfill-cb" data-order-id="<?php echo esc_attr($row->id); ?>" data-field="picked_up" <?php checked($is_pick); ?> />
                                            <span>Picked Up</span>
                                        </label>
                                    </div>
                                <?php else : ?>
                                    <span style="color:#a7aaad;">&mdash;</span>
                                <?php endif; ?>
                            </td>
                            <td class="tcb-nowrap">
                                <span class="tcb-card-pill <?php echo esc_attr($pill_class); ?>"><?php echo esc_html($compact_st); ?></span>
                                <span style="float:right; color:#94a3b8; font-weight:700;">&rsaquo;</span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Admin Order Details Card Modal -->
    <div class="tcb-adm-modal-bg" id="tcb-admin-detail-modal" aria-hidden="true">
        <div class="tcb-adm-modal" role="dialog" aria-modal="true" aria-labelledby="tcb-adm-detail-title">
            <div class="tcb-adm-modal-head">
                <div>
                    <h3 id="tcb-adm-detail-title" style="margin:0 0 6px; font-size:20px; color:#176b3b;">Order Details</h3>
                    <div id="tcb-adm-detail-badges" style="display:flex; flex-wrap:wrap; gap:6px; align-items:center;"></div>
                </div>
                <button type="button" class="button" id="tcb-adm-close-detail">Close</button>
            </div>
            <div class="tcb-adm-modal-body" id="tcb-adm-detail-body"></div>
            <div class="tcb-adm-modal-foot">
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="button button-secondary" id="tcb-adm-copy-detail">Copy Details</button>
                    <button type="button" class="button button-primary" id="tcb-adm-print-ticket">Print Order Ticket</button>
                </div>
                <span id="tcb-adm-copy-msg" style="font-size:12px; font-weight:700; color:#176b3b;"></span>
            </div>
        </div>
    </div>

    <script>
    (function(){
        var adminOrders  = <?php echo wp_json_encode($admin_orders_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> || {};
        var ajaxUrl      = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
        var fulfillNonce = '<?php echo esc_js($fulfill_nonce); ?>';

        var toggleBtn = document.getElementById('tcb-toggle-manual-form');
        var closeBtn  = document.getElementById('tcb-close-manual-form');
        var wrap      = document.getElementById('tcb-admin-manual-wrap');
        var setsInput = document.getElementById('tcb_m_sets');
        var amtInput  = document.getElementById('tcb_m_amount');
        var dateInput = document.getElementById('tcb_m_date');
        var timeSel   = document.getElementById('tcb_m_time');
        var manualAmtEdited = false;

        function esc(str) {
            return String(str || '').replace(/[&<>"']/g, function(m) {
                return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
            });
        }

        function formatWaPhone(phone) {
            var d = String(phone || '').replace(/\D/g, '');
            if (!d) return '';
            if (d.indexOf('00') === 0) { d = d.slice(2); }
            else if (d.length === 10 && d.charAt(0) === '0') { d = '971' + d.slice(1); }
            return d.length >= 7 ? d : '';
        }

        function populateTimes(dateStr) {
            if (!timeSel) return;
            var prev = timeSel.value;
            var parts = (dateStr || '').split('-');
            var month = parts.length === 3 ? parseInt(parts[1], 10) : 0;
            var day   = parts.length === 3 ? parseInt(parts[2], 10) : 0;
            var endHour = (month === 12 && (day === 24 || day === 25)) ? 15 : 19;

            timeSel.innerHTML = '';
            for (var h = 11; h <= endHour; h++) {
                var dispH = h > 12 ? h - 12 : h;
                var ampm  = h >= 12 ? 'PM' : 'AM';
                var opt   = document.createElement('option');
                opt.value = h + ':00';
                opt.textContent = dispH + ':00 ' + ampm;
                timeSel.appendChild(opt);
            }
            if (prev && timeSel.querySelector('option[value="' + prev + '"]')) {
                timeSel.value = prev;
            }
        }

        if (dateInput) {
            populateTimes(dateInput.value);
            dateInput.addEventListener('change', function(){ populateTimes(this.value); });
        }
        if (amtInput) {
            amtInput.addEventListener('input', function(){ manualAmtEdited = true; });
        }
        if (setsInput && amtInput) {
            setsInput.addEventListener('input', function(){
                if (!manualAmtEdited) {
                    var q = parseInt(this.value, 10) || 0;
                    amtInput.value = (q * 600).toFixed(2);
                }
            });
        }
        if (toggleBtn && wrap) {
            toggleBtn.addEventListener('click', function(){
                wrap.style.display = (wrap.style.display === 'none') ? 'block' : 'none';
            });
        }
        if (closeBtn && wrap) {
            closeBtn.addEventListener('click', function(){ wrap.style.display = 'none'; });
        }

        function syncRowCheckboxes(orderId, isPrepared, isPickedUp) {
            document.querySelectorAll('.tcb-adm-fulfill-cb[data-order-id="' + orderId + '"]').forEach(function(cb){
                var f = cb.getAttribute('data-field');
                if (f === 'prepared')  { cb.checked = !!isPrepared; }
                if (f === 'picked_up') { cb.checked = !!isPickedUp; }
                var lbl = cb.closest('.tcb-fulfill-lbl');
                if (lbl) lbl.classList.toggle('is-done', cb.checked);
            });
        }

        function showAdminNotice(msg, isError) {
            var existing = document.getElementById('tcb-adm-live-notice');
            if (existing) existing.remove();
            var wrapEl = document.querySelector('.wrap');
            if (!wrapEl) return;
            var div = document.createElement('div');
            div.id = 'tcb-adm-live-notice';
            div.className = 'notice ' + (isError ? 'notice-error' : 'notice-info') + ' is-dismissible';
            var p = document.createElement('p');
            p.textContent = msg;
            div.appendChild(p);
            var hr = wrapEl.querySelector('.wp-header-end');
            if (hr && hr.parentNode) {
                hr.parentNode.insertBefore(div, hr.nextSibling);
            } else {
                wrapEl.insertBefore(div, wrapEl.firstChild);
            }
            setTimeout(function(){ if (div.parentNode) div.remove(); }, 6000);
        }

        function updateAdminFulfillment(orderId, field, checked, triggerEl) {
            var o = adminOrders[orderId];
            var isPayOnPickup = (field === 'picked_up' && checked && o && String(o.status || '').toLowerCase().indexOf('pay on pickup') !== -1);

            if (triggerEl) triggerEl.disabled = true;

            var body = new URLSearchParams();
            body.append('action', 'tcb_admin_toggle_fulfillment');
            body.append('nonce', fulfillNonce);
            body.append('order_id', orderId);
            body.append('field', field);
            body.append('state', checked ? '1' : '0');

            fetch(ajaxUrl, { method: 'POST', body: body })
                .then(function(r){ return r.json(); })
                .then(function(res){
                    if (triggerEl) triggerEl.disabled = false;
                    if (res.success && res.data) {
                        var d = res.data;
                        if (adminOrders[orderId]) {
                            adminOrders[orderId].is_prepared          = d.is_prepared;
                            adminOrders[orderId].prepared_at_display  = d.prepared_at_display;
                            adminOrders[orderId].is_picked_up         = d.is_picked_up;
                            adminOrders[orderId].picked_up_at_display = d.picked_up_at_display;
                        }
                        syncRowCheckboxes(orderId, d.is_prepared, d.is_picked_up);

                        if (d.metrics) {
                            var pVal = document.getElementById('tcb-adm-stat-prepared');
                            var pSub = document.getElementById('tcb-adm-stat-prepared-sub');
                            var uVal = document.getElementById('tcb-adm-stat-pickedup');
                            var uSub = document.getElementById('tcb-adm-stat-pickedup-sub');
                            if (pVal) pVal.textContent = d.metrics.prepared_orders;
                            if (pSub) pSub.textContent = d.metrics.prepared_sets + ' / ' + d.metrics.confirmed_sets + ' sets prepared';
                            if (uVal) uVal.textContent = d.metrics.picked_up_orders;
                            if (uSub) uSub.textContent = d.metrics.picked_up_sets + ' / ' + d.metrics.confirmed_sets + ' sets picked up';
                        }

                        if (isPayOnPickup) {
                            showAdminNotice('Order ' + o.order_ref + ' marked Picked Up. Reminder: confirm counter payment has been collected for this Pay on Pickup order.', false);
                        }

                        if (currentOrder && String(currentOrder.id) === String(orderId)) {
                            openOrderCard(orderId);
                        }
                    } else {
                        if (triggerEl) triggerEl.checked = !checked;
                        showAdminNotice(res.data || 'Could not update fulfillment status.', true);
                    }
                })
                .catch(function(){
                    if (triggerEl) {
                        triggerEl.disabled = false;
                        triggerEl.checked = !checked;
                    }
                    showAdminNotice('Connection error. Please try again.', true);
                });
        }

        document.addEventListener('change', function(e){
            if (e.target && e.target.classList.contains('tcb-adm-fulfill-cb')) {
                updateAdminFulfillment(
                    e.target.getAttribute('data-order-id'),
                    e.target.getAttribute('data-field'),
                    e.target.checked,
                    e.target
                );
            }
        });

        // Order Details Modal Logic
        var dModal   = document.getElementById('tcb-admin-detail-modal');
        var dTitle   = document.getElementById('tcb-adm-detail-title');
        var dBadges  = document.getElementById('tcb-adm-detail-badges');
        var dBody    = document.getElementById('tcb-adm-detail-body');
        var dClose   = document.getElementById('tcb-adm-close-detail');
        var dCopyBtn = document.getElementById('tcb-adm-copy-detail');
        var dPrint   = document.getElementById('tcb-adm-print-ticket');
        var dCopyMsg = document.getElementById('tcb-adm-copy-msg');
        var currentOrder = null;

        function statusPillClass(o) {
            if (o.is_resolved_pending) return 'tcb-card-pill--muted';
            var s = String(o.status || '').toLowerCase();
            if (s.indexOf('paid') !== -1) return 'tcb-card-pill--paid';
            if (s.indexOf('confirmed') !== -1) return 'tcb-card-pill--confirmed';
            if (s.indexOf('pending') !== -1) return 'tcb-card-pill--pending';
            return 'tcb-card-pill--failed';
        }

        function openOrderCard(orderId) {
            var o = adminOrders[orderId];
            if (!o) return;
            currentOrder = o;
            dCopyMsg.textContent = '';

            dTitle.textContent = o.order_ref;
            dBadges.innerHTML =
                '<span class="tcb-card-pill ' + statusPillClass(o) + '">' + esc(o.status) + '</span>' +
                '<span class="tcb-card-pill tcb-card-pill--src">' + esc(o.order_source) + '</span>' +
                '<span style="font-size:12px; color:#64748b;">Placed: ' + esc(o.order_date) + '</span>';

            var telClean = String(o.customer_phone || '').replace(/[^+\d]/g, '');
            var waNum    = formatWaPhone(o.customer_phone);
            var contactBtns = '';
            if (telClean) { contactBtns += '<a class="tcb-call-btn" href="tel:' + esc(telClean) + '">Call Guest</a>'; }
            if (waNum)    { contactBtns += '<a class="tcb-wa-btn" href="https://wa.me/' + esc(waNum) + '" target="_blank" rel="noopener noreferrer">WhatsApp Guest</a>'; }
            if (o.customer_email) { contactBtns += '<a class="tcb-call-btn" href="mailto:' + esc(o.customer_email) + '">Email Guest</a>'; }

            var fulfillBlock = '';
            if (o.is_confirmed) {
                fulfillBlock =
                    '<div class="tcb-card-fulfill-box">' +
                      '<div class="tcb-card-fulfill-item">' +
                        '<label><input type="checkbox" class="tcb-adm-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="prepared"' + (o.is_prepared ? ' checked' : '') + '> Prepared</label>' +
                        '<small>' + (o.prepared_at_display ? 'Marked: ' + esc(o.prepared_at_display) : 'Not prepared yet') + '</small>' +
                      '</div>' +
                      '<div class="tcb-card-fulfill-item">' +
                        '<label><input type="checkbox" class="tcb-adm-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="picked_up"' + (o.is_picked_up ? ' checked' : '') + '> Picked Up</label>' +
                        '<small>' + (o.picked_up_at_display ? 'Marked: ' + esc(o.picked_up_at_display) : 'Not picked up yet') + '</small>' +
                      '</div>' +
                    '</div>';
            }

            var notesBlock = o.notes
                ? '<div class="tcb-card-notes">' + esc(o.notes) + '</div>'
                : '<p style="margin:0; font-size:13px; color:#64748b;">No special notes or allergy requests.</p>';

            var discRow = (parseFloat(o.discount_raw) > 0)
                ? '<div><span>Discount</span><strong>- AED ' + esc(o.discount_amount) + '</strong></div>'
                : '';

            dBody.innerHTML =
                '<div class="tcb-card-spot">' +
                  '<div><span>Pickup Date</span><strong>' + esc(o.pickup_date) + '</strong></div>' +
                  '<div><span>Pickup Time</span><strong>' + esc(o.pickup_time) + '</strong></div>' +
                  '<div><span>Quantity</span><strong>' + esc(o.sets) + (o.sets === 1 ? ' Set' : ' Sets') + '</strong></div>' +
                '</div>' +
                fulfillBlock +
                '<div class="tcb-card-sec">' +
                  '<h4>Customer &amp; Contact</h4>' +
                  '<div class="tcb-card-grid">' +
                    '<div><span>Name</span><strong>' + esc(o.customer_name) + '</strong></div>' +
                    '<div><span>Phone / WhatsApp</span><strong>' + esc(o.customer_phone || 'Not provided') + '</strong></div>' +
                    '<div style="grid-column:1 / -1;"><span>Email Address</span><strong>' + esc(o.customer_email || 'Not provided') + '</strong></div>' +
                  '</div>' +
                  (contactBtns ? '<div class="tcb-card-contact-btns">' + contactBtns + '</div>' : '') +
                '</div>' +
                '<div class="tcb-card-sec">' +
                  '<h4>Notes &amp; Allergies</h4>' +
                  notesBlock +
                '</div>' +
                '<div class="tcb-card-sec" style="margin-bottom:0;">' +
                  '<h4>Payment &amp; Item Breakdown</h4>' +
                  '<div class="tcb-card-grid">' +
                    '<div><span>Item</span><strong>' + esc(o.item_name) + '</strong></div>' +
                    '<div><span>Promo Code</span><strong>' + esc(o.promo_code || 'None') + '</strong></div>' +
                    discRow +
                    '<div><span>Final Amount</span><strong style="color:#176b3b; font-size:15px;">AED ' + esc(o.amount) + '</strong></div>' +
                    '<div style="grid-column:1 / -1;"><span>Gateway / POS Reference</span><strong>' + esc(o.ngenius_ref || 'N/A') + '</strong></div>' +
                  '</div>' +
                '</div>';

            dModal.classList.add('is-open');
            dModal.setAttribute('aria-hidden', 'false');
        }

        function closeOrderCard() {
            dModal.classList.remove('is-open');
            dModal.setAttribute('aria-hidden', 'true');
            currentOrder = null;
        }

        document.querySelectorAll('.tcb-order-row').forEach(function(tr){
            tr.addEventListener('click', function(e){
                if (e.target.closest('a, button, input, select, label')) return;
                openOrderCard(tr.getAttribute('data-order-id'));
            });
        });

        document.querySelectorAll('.tcb-open-detail-link').forEach(function(link){
            link.addEventListener('click', function(e){
                e.preventDefault();
                openOrderCard(link.getAttribute('data-order-id'));
            });
        });

        dClose.addEventListener('click', closeOrderCard);
        dModal.addEventListener('click', function(e){ if (e.target === dModal) closeOrderCard(); });
        document.addEventListener('keydown', function(e){
            if (e.key === 'Escape' && dModal.classList.contains('is-open')) closeOrderCard();
        });

        dCopyBtn.addEventListener('click', function(){
            if (!currentOrder) return;
            var o = currentOrder;
            var text = [
                'Order Ref: ' + o.order_ref + ' (' + o.order_source + ')',
                'Status: ' + o.status,
                'Item: ' + o.item_name + ' x ' + o.sets + ' set(s)',
                'Pickup: ' + o.pickup_date + ' at ' + o.pickup_time,
                'Prepared: ' + (o.is_prepared ? 'Yes' + (o.prepared_at_display ? ' (' + o.prepared_at_display + ')' : '') : 'No'),
                'Picked Up: ' + (o.is_picked_up ? 'Yes' + (o.picked_up_at_display ? ' (' + o.picked_up_at_display + ')' : '') : 'No'),
                'Guest: ' + o.customer_name + ' | ' + o.customer_phone + (o.customer_email ? ' | ' + o.customer_email : ''),
                'Amount: AED ' + o.amount + (o.promo_code ? ' (Promo: ' + o.promo_code + ')' : ''),
                'Ref: ' + (o.ngenius_ref || 'N/A'),
                'Notes: ' + (o.notes || 'None')
            ].join('\n');

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function(){
                    dCopyMsg.textContent = 'Copied to clipboard!';
                    setTimeout(function(){ dCopyMsg.textContent = ''; }, 3000);
                });
            } else {
                var ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); dCopyMsg.textContent = 'Copied!'; } catch (err) {}
                document.body.removeChild(ta);
                setTimeout(function(){ dCopyMsg.textContent = ''; }, 3000);
            }
        });

        dPrint.addEventListener('click', function(){
            document.body.classList.add('tcb-printing-ticket');
            var cleanup = function(){ document.body.classList.remove('tcb-printing-ticket'); };
            window.addEventListener('afterprint', cleanup, { once: true });
            window.print();
            setTimeout(cleanup, 1500);
        });
    }());
    </script>
    <?php
}

// ==========================================
// 3. MANUAL ORDER ENGINE + TRASH/RESTORE HANDLERS
// ==========================================
function tcb_insert_manual_order($raw_data, $source = 'Manual - Admin') {
    global $wpdb;

    $customer_name  = isset($raw_data['customer_name']) ? sanitize_text_field(wp_unslash($raw_data['customer_name'])) : '';
    $customer_phone = isset($raw_data['customer_phone']) ? sanitize_text_field(wp_unslash($raw_data['customer_phone'])) : '';
    $customer_email = isset($raw_data['customer_email']) ? sanitize_email(wp_unslash($raw_data['customer_email'])) : '';
    $item_name      = isset($raw_data['item_name']) ? sanitize_text_field(wp_unslash($raw_data['item_name'])) : 'Turkey Takeaway 2026';
    $sets           = isset($raw_data['sets']) ? intval($raw_data['sets']) : 0;
    $pickup_date    = isset($raw_data['pickup_date']) ? sanitize_text_field(wp_unslash($raw_data['pickup_date'])) : '';
    $pickup_time    = isset($raw_data['pickup_time']) ? sanitize_text_field(wp_unslash($raw_data['pickup_time'])) : '';
    $status         = isset($raw_data['status']) ? sanitize_text_field(wp_unslash($raw_data['status'])) : '';
    $amount         = isset($raw_data['amount']) ? round(floatval($raw_data['amount']), 2) : -1;
    $pos_ref        = isset($raw_data['pos_ref']) ? sanitize_text_field(wp_unslash($raw_data['pos_ref'])) : '';
    $staff_name     = isset($raw_data['staff_name']) ? sanitize_text_field(wp_unslash($raw_data['staff_name'])) : '';
    $notes          = isset($raw_data['notes']) ? sanitize_textarea_field(wp_unslash($raw_data['notes'])) : '';
    $send_email     = (isset($raw_data['send_email']) && $raw_data['send_email'] === 'yes');

    if (empty($customer_name) || empty($customer_phone) || $sets < 1 || empty($pickup_date) || empty($pickup_time)) {
        return new WP_Error('missing_fields', 'Please complete Customer Name, Phone, Quantity, Pickup Date, and Pickup Time.');
    }

    if (!empty($customer_email) && !is_email($customer_email)) {
        return new WP_Error('invalid_email', 'Please enter a valid customer email address or leave it blank.');
    }

    if (!in_array($status, tcb_get_manual_status_options(), true)) {
        return new WP_Error('invalid_status', 'Invalid payment status selected.');
    }

    if ($amount < 0) {
        $amount = $sets * 600.00;
    }

    if (empty($item_name)) {
        $item_name = 'Turkey Takeaway 2026';
    }

    $preferred_date = $pickup_date . ' at ' . $pickup_time;
    $gateway_ref    = !empty($pos_ref) ? $pos_ref : 'Over the Counter';

    if (!empty($staff_name)) {
        $staff_tag = '[Logged by: ' . $staff_name . ']';
        $notes = !empty($notes) ? ($notes . ' ' . $staff_tag) : $staff_tag;
    }

    $base_total   = $sets * 600.00;
    $discount_amt = ($amount < $base_total) ? round($base_total - $amount, 2) : 0.00;
    $order_ref    = 'TCB-OTC-' . strtoupper(substr(uniqid(), -6));
    $table_name   = $wpdb->prefix . 'tcb_transactions';

    $inserted = $wpdb->insert(
        $table_name,
        array(
            'order_ref'       => $order_ref,
            'item_name'       => $item_name,
            'customer_name'   => $customer_name,
            'customer_email'  => $customer_email,
            'customer_phone'  => $customer_phone,
            'preferred_date'  => $preferred_date,
            'notes'           => $notes,
            'sets'            => $sets,
            'promo_code'      => '',
            'discount_amount' => $discount_amt,
            'amount'          => $amount,
            'ngenius_ref'     => $gateway_ref,
            'status'          => $status,
            'order_source'    => sanitize_text_field($source),
            'is_prepared'     => 0,
            'is_picked_up'    => 0,
            'is_trashed'      => 0,
        ),
        array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%f', '%f', '%s', '%s', '%s', '%d', '%d', '%d')
    );

    if ($inserted === false) {
        return new WP_Error('db_error', 'Database error: could not save manual order.');
    }

    if ($send_email) {
        $order_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE order_ref = %s", $order_ref), ARRAY_A);
        if ($order_data) {
            tcb_send_new_order_email($order_data);
        }
    }

    return array(
        'order_ref' => $order_ref,
        'emailed'   => $send_email,
    );
}

add_action('admin_post_tcb_add_manual_order', 'tcb_handle_add_manual_order');
add_action('admin_post_tcb_trash_order', 'tcb_handle_trash_order');
add_action('admin_post_tcb_restore_order', 'tcb_handle_restore_order');
add_action('admin_post_tcb_delete_order_permanent', 'tcb_handle_delete_order_permanent');

function tcb_handle_add_manual_order() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    if (!isset($_POST['tcb_manual_order_nonce']) || !wp_verify_nonce($_POST['tcb_manual_order_nonce'], 'tcb_add_manual_order_action')) {
        wp_die('Security check failed.');
    }

    $result = tcb_insert_manual_order($_POST, 'Manual - Admin');

    if (is_wp_error($result)) {
        wp_redirect(add_query_arg(array(
            'page'         => 'tcb-turkey-orders',
            'manual_error' => rawurlencode($result->get_error_message()),
        ), admin_url('admin.php')));
        exit;
    }

    wp_redirect(add_query_arg(array(
        'page'         => 'tcb-turkey-orders',
        'manual_added' => '1',
        'ref'          => rawurlencode($result['order_ref']),
    ), admin_url('admin.php')));
    exit;
}

function tcb_handle_trash_order() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    if (!$id || !isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tcb_trash_order_' . $id)) {
        wp_die('Security check failed.');
    }

    global $wpdb;
    $wpdb->update($wpdb->prefix . 'tcb_transactions', array('is_trashed' => 1), array('id' => $id), array('%d'), array('%d'));
    wp_redirect(admin_url('admin.php?page=tcb-turkey-orders&trashed=1'));
    exit;
}

function tcb_handle_restore_order() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    if (!$id || !isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tcb_restore_order_' . $id)) {
        wp_die('Security check failed.');
    }

    global $wpdb;
    $wpdb->update($wpdb->prefix . 'tcb_transactions', array('is_trashed' => 0), array('id' => $id), array('%d'), array('%d'));
    wp_redirect(admin_url('admin.php?page=tcb-turkey-orders&view=trash&restored=1'));
    exit;
}

function tcb_handle_delete_order_permanent() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    if (!$id || !isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tcb_delete_order_permanent_' . $id)) {
        wp_die('Security check failed.');
    }

    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'tcb_transactions', array('id' => $id), array('%d'));
    wp_redirect(admin_url('admin.php?page=tcb-turkey-orders&view=trash&deleted=1'));
    exit;
}

// ==========================================
// 4. SETTINGS DASHBOARD, TEST EMAIL & EXPORT
// ==========================================
function tcb_get_email_defaults() {
    return array(
        'logo_url'             => '',
        'logo_width'           => 160,
        'from_name'            => 'The Cycle Bistro',
        'from_email'           => 'foh@thecyclebistro.com',
        'reply_to'             => 'foh@thecyclebistro.com',
        'admin_emails'         => 'fareed@thecyclehub.com, marketing@thecyclehub.com',
        'admin_subject'        => 'New Order Confirmed - {order_ref} ({pickup_date} at {pickup_time})',
        'admin_body'           => "<p>A new catering order has been confirmed and paid.</p>\n{order_details_table}\n<p><strong>Customer Notes:</strong><br>{notes}</p>",
        'customer_subject'     => 'Your Order is Confirmed - {item_name} ({order_ref})',
        'customer_body'        => "<p>Hi {customer_name},</p>\n<p>Thank you for ordering with The Cycle Bistro. Your payment has been received and your reservation is confirmed.</p>\n{order_details_table}\n<p><strong>Your Notes:</strong><br>{notes}</p>\n<p>If you need to adjust your pickup slot or have any questions about allergens, please reply to this email and our Front of House team will assist you.</p>\n<p>Warm regards,<br><strong>The Cycle Bistro Team</strong></p>",
        'foh_pin'              => '2026',
        'late_access_key'      => 'TCB26FOH',
        'late_access_url'      => 'https://thecyclebistro.com/whole-roasted-turkey-set-menu-in-dubai-for-christmas-2026/',
        'late_min_pickup_date' => '2026-12-24',
    );
}

function tcb_sanitize_checkbox($val) {
    return ($val === 'yes') ? 'yes' : 'no';
}

function tcb_sanitize_pin($val) {
    $clean = preg_replace('/[^a-zA-Z0-9]/', '', (string) $val);
    return !empty($clean) ? $clean : '2026';
}

function tcb_sanitize_access_key($val) {
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $val);
    return !empty($clean) ? $clean : 'TCB26FOH';
}

function tcb_sanitize_pickup_date($val) {
    $str = trim((string) $val);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
        if ($str < '2026-12-24') { return '2026-12-24'; }
        if ($str > '2026-12-31') { return '2026-12-31'; }
        return $str;
    }
    return '2026-12-24';
}

function tcb_get_dubai_tomorrow_date() {
    try {
        $dt = new DateTimeImmutable('now', new DateTimeZone('Asia/Dubai'));
        return $dt->modify('+1 day')->format('Y-m-d');
    } catch (Exception $e) {
        return gmdate('Y-m-d', time() + (4 * HOUR_IN_SECONDS) + DAY_IN_SECONDS);
    }
}

function tcb_get_late_access_config() {
    $defaults = tcb_get_email_defaults();
    $enabled  = (get_option('tcb_enable_late_access', 'no') === 'yes');
    $key      = tcb_sanitize_access_key(get_option('tcb_late_access_key', $defaults['late_access_key']));
    $base_url = esc_url_raw(get_option('tcb_late_access_url', $defaults['late_access_url']));
    if (empty($base_url)) {
        $base_url = $defaults['late_access_url'];
    }

    $saved_min_date = tcb_sanitize_pickup_date(get_option('tcb_late_min_pickup_date', $defaults['late_min_pickup_date']));
    $max_date       = '2026-12-31';
    $dubai_tomorrow = tcb_get_dubai_tomorrow_date();

    // Always enforce at least tomorrow (Dubai time) so same-day and past dates are never selectable
    $effective_min  = ($dubai_tomorrow > $saved_min_date) ? $dubai_tomorrow : $saved_min_date;
    $is_expired     = ($effective_min > $max_date);
    $share_url      = add_query_arg('access', rawurlencode($key), $base_url) . '#order';

    return array(
        'enabled'               => $enabled,
        'active'                => ($enabled && !$is_expired),
        'is_expired'            => $is_expired,
        'key'                   => $key,
        'base_url'              => $base_url,
        'saved_min_pickup_date' => $saved_min_date,
        'min_pickup_date'       => $effective_min,
        'max_pickup_date'       => $max_date,
        'share_url'             => $share_url,
    );
}

function tcb_is_valid_late_access_key($submitted_key) {
    $cfg       = tcb_get_late_access_config();
    $submitted = trim((string) $submitted_key);
    if (!$cfg['active'] || empty($cfg['key']) || empty($submitted)) {
        return false;
    }
    return hash_equals($cfg['key'], $submitted);
}

function tcb_sanitize_logo_width($val) {
    $w = intval($val);
    if ($w < 80)  { return 80; }
    if ($w > 300) { return 300; }
    return $w;
}

add_action('admin_init', 'tcb_register_settings');

function tcb_register_settings() {
    register_setting('tcb_settings_group', 'tcb_enable_promo_field', array('sanitize_callback' => 'tcb_sanitize_checkbox'));
    register_setting('tcb_settings_group', 'tcb_foh_portal_pin', array('sanitize_callback' => 'tcb_sanitize_pin'));
    register_setting('tcb_settings_group', 'tcb_enable_foh_channel_tiles', array('sanitize_callback' => 'tcb_sanitize_checkbox'));
    register_setting('tcb_settings_group', 'tcb_enable_foh_fulfillment', array('sanitize_callback' => 'tcb_sanitize_checkbox'));

    register_setting('tcb_settings_group', 'tcb_enable_late_access', array('sanitize_callback' => 'tcb_sanitize_checkbox'));
    register_setting('tcb_settings_group', 'tcb_late_access_key', array('sanitize_callback' => 'tcb_sanitize_access_key'));
    register_setting('tcb_settings_group', 'tcb_late_access_url', array('sanitize_callback' => 'esc_url_raw'));
    register_setting('tcb_settings_group', 'tcb_late_min_pickup_date', array('sanitize_callback' => 'tcb_sanitize_pickup_date'));

    register_setting('tcb_settings_group', 'tcb_email_logo_url', array('sanitize_callback' => 'esc_url_raw'));
    register_setting('tcb_settings_group', 'tcb_email_logo_width', array('sanitize_callback' => 'tcb_sanitize_logo_width'));
    register_setting('tcb_settings_group', 'tcb_email_from_name', array('sanitize_callback' => 'sanitize_text_field'));
    register_setting('tcb_settings_group', 'tcb_email_from_address', array('sanitize_callback' => 'sanitize_email'));
    register_setting('tcb_settings_group', 'tcb_email_reply_to', array('sanitize_callback' => 'sanitize_email'));

    register_setting('tcb_settings_group', 'tcb_notification_emails', array('sanitize_callback' => 'sanitize_text_field'));
    register_setting('tcb_settings_group', 'tcb_admin_email_subject', array('sanitize_callback' => 'sanitize_text_field'));
    register_setting('tcb_settings_group', 'tcb_admin_email_body', array('sanitize_callback' => 'wp_kses_post'));

    register_setting('tcb_settings_group', 'tcb_enable_customer_email', array('sanitize_callback' => 'tcb_sanitize_checkbox'));
    register_setting('tcb_settings_group', 'tcb_customer_email_subject', array('sanitize_callback' => 'sanitize_text_field'));
    register_setting('tcb_settings_group', 'tcb_customer_email_body', array('sanitize_callback' => 'wp_kses_post'));
}

function tcb_render_settings_page() {
    $defaults     = tcb_get_email_defaults();
    $current_user = wp_get_current_user();

    $promo_enabled       = get_option('tcb_enable_promo_field', 'yes');
    $foh_pin             = get_option('tcb_foh_portal_pin', $defaults['foh_pin']);
    $foh_channel_tiles   = get_option('tcb_enable_foh_channel_tiles', 'yes');
    $foh_fulfillment     = get_option('tcb_enable_foh_fulfillment', 'no');
    $late_cfg            = tcb_get_late_access_config();

    $logo_url         = get_option('tcb_email_logo_url', $defaults['logo_url']);
    $logo_width       = (int) get_option('tcb_email_logo_width', $defaults['logo_width']);
    $from_name        = get_option('tcb_email_from_name', $defaults['from_name']);
    $from_email       = get_option('tcb_email_from_address', $defaults['from_email']);
    $reply_to         = get_option('tcb_email_reply_to', $defaults['reply_to']);

    $admin_emails     = get_option('tcb_notification_emails', $defaults['admin_emails']);
    $admin_subject    = get_option('tcb_admin_email_subject', $defaults['admin_subject']);
    $admin_body       = get_option('tcb_admin_email_body', $defaults['admin_body']);

    $customer_enabled = get_option('tcb_enable_customer_email', 'yes');
    $customer_subject = get_option('tcb_customer_email_subject', $defaults['customer_subject']);
    $customer_body    = get_option('tcb_customer_email_body', $defaults['customer_body']);

    $report_key = 'tcb_test_email_report_' . get_current_user_id();
    $report     = get_transient($report_key);
    if ($report) {
        delete_transient($report_key);
    }
    ?>
    <div class="wrap">
        <h1>Bridge, Email &amp; FOH Portal Settings</h1>

        <?php if (!empty($report) && is_array($report)) : ?>
            <div class="notice <?php echo !empty($report['all_ok']) ? 'notice-success' : 'notice-warning'; ?> is-dismissible">
                <p><strong>Test Email Report (To: <?php echo esc_html($report['to']); ?>)</strong></p>
                <ul style="margin:0 0 10px 18px; list-style:disc;">
                    <?php foreach ($report['items'] as $item) : ?>
                        <li><?php echo esc_html($item); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div style="background:#fff; border-left:4px solid #176b3b; padding:12px 16px; margin:15px 0; box-shadow:0 1px 1px rgba(0,0,0,.04);">
            <strong>Available Email Placeholders:</strong><br>
            <code style="display:inline-block; margin:4px 4px 0 0;">{order_ref}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{item_name}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{sets}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{customer_name}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{customer_email}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{customer_phone}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{pickup_date}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{pickup_time}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{notes}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{promo_code}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{discount_amount}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{amount}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{ngenius_ref}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{status}</code>
            <code style="display:inline-block; margin:4px 4px 0 0;">{order_details_table}</code>
        </div>

        <form method="post" action="options.php">
            <?php settings_fields('tcb_settings_group'); ?>

            <h2 class="title">General &amp; FOH Frontend Portal Settings</h2>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Enable Promo Code Field</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_promo_field" id="tcb_enable_promo_field" value="yes" <?php checked($promo_enabled, 'yes'); ?> />
                        <label for="tcb_enable_promo_field">Display the promo code input box on the public checkout form.</label>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_foh_portal_pin">FOH Portal Access PIN</label></th>
                    <td>
                        <input type="text" name="tcb_foh_portal_pin" id="tcb_foh_portal_pin" value="<?php echo esc_attr($foh_pin); ?>" class="regular-text" style="max-width: 220px; font-weight: bold; letter-spacing: 0.1em;" required />
                        <p class="description">
                            Create any WordPress page (e.g., <code>/foh-orders/</code>) and paste the shortcode <code>[tcb_foh_orders]</code>.<br>
                            Share that link and this PIN with the FOH team. Changing the PIN immediately locks out older sessions.
                        </p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">FOH Online &amp; POS Tiles</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_foh_channel_tiles" id="tcb_enable_foh_channel_tiles" value="yes" <?php checked($foh_channel_tiles, 'yes'); ?> />
                        <label for="tcb_enable_foh_channel_tiles">Show the <strong>Online Orders</strong> and <strong>POS Orders</strong> tiles on the frontend FOH portal.</label>
                        <p class="description">These tiles always stay visible in the WordPress Admin dashboard.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">FOH Prepared &amp; Picked Up</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_foh_fulfillment" id="tcb_enable_foh_fulfillment" value="yes" <?php checked($foh_fulfillment, 'yes'); ?> />
                        <label for="tcb_enable_foh_fulfillment">Show the <strong>Prepared</strong> and <strong>Picked Up</strong> tiles and checkboxes on the frontend FOH portal.</label>
                        <p class="description">Off by default on the frontend. Always stays visible in the WordPress Admin dashboard. Takes effect on the FOH page immediately after clicking Refresh.</p>
                    </td>
                </tr>
            </table>

            <hr />
            <h2 class="title">Extended Booking Link (Post-Deadline Customer Access)</h2>
            <p class="description">Allow FOH staff to share a private link with approved customers so they can still place an order after the public December 22 deadline closes.</p>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Enable Extended Booking Link</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_late_access" id="tcb_enable_late_access" value="yes" <?php checked($late_cfg['enabled'], true); ?> />
                        <label for="tcb_enable_late_access">Allow orders via the private access link after the public deadline.</label>
                        <p class="description">Uncheck and save at any time to immediately deactivate all shared customer links.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_late_access_key">Private Access Key</label></th>
                    <td>
                        <input type="text" name="tcb_late_access_key" id="tcb_late_access_key" value="<?php echo esc_attr($late_cfg['key']); ?>" class="regular-text" style="max-width: 240px; font-weight: bold; letter-spacing: 0.05em;" required />
                        <p class="description">Letters, numbers, hyphens, or underscores only. Changing this key immediately invalidates older shared links.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_late_min_pickup_date">Earliest Allowed Pickup Date</label></th>
                    <td>
                        <input type="date" name="tcb_late_min_pickup_date" id="tcb_late_min_pickup_date" value="<?php echo esc_attr($late_cfg['saved_min_pickup_date']); ?>" min="2026-12-24" max="2026-12-31" />
                        <p class="description">
                            Same-day and past dates are automatically blocked in Dubai time (<code>Asia/Dubai</code>).
                            <?php if ($late_cfg['is_expired']) : ?>
                                <strong style="color:#b32d2e;">Current status: Extended window automatically closed (no future pickup dates left before Dec 31).</strong>
                            <?php else : ?>
                                Currently active earliest date: <strong><?php echo esc_html(date('F j, Y', strtotime($late_cfg['min_pickup_date']))); ?></strong>.
                            <?php endif; ?>
                        </p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_late_access_url">Landing Page Base URL</label></th>
                    <td>
                        <input type="url" name="tcb_late_access_url" id="tcb_late_access_url" value="<?php echo esc_attr($late_cfg['base_url']); ?>" class="regular-text" style="width: 100%; max-width: 600px;" required />
                        <p class="description">The public URL of your Christmas Turkey landing page.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb-share-link-preview">Shareable Customer Link</label></th>
                    <td>
                        <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                            <input type="text" id="tcb-share-link-preview" value="<?php echo esc_attr($late_cfg['share_url']); ?>" class="regular-text" style="width: 100%; max-width: 520px; background:#f8fafc; font-family:monospace;" readonly />
                            <button type="button" class="button button-secondary" id="tcb-copy-share-link-btn">Copy Link</button>
                            <span id="tcb-copy-share-link-msg" style="font-weight:700; color:#176b3b;"></span>
                        </div>
                        <p class="description">Remember to click <strong>Save All Settings</strong> after enabling or changing the key. Once enabled, FOH staff can also copy this link directly inside the PIN-protected FOH portal.</p>
                    </td>
                </tr>
            </table>

            <hr />
            <h2 class="title">Email Branding &amp; Sender Settings</h2>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_logo_url">Email &amp; FOH Header Logo</label></th>
                    <td>
                        <div id="tcb-logo-preview-wrap" style="margin-bottom:10px; <?php echo empty($logo_url) ? 'display:none;' : ''; ?>">
                            <div style="display:inline-block; background:#ffffff; border:1px dashed #c3c4c7; border-radius:8px; padding:12px 18px;">
                                <img id="tcb-logo-preview" src="<?php echo esc_url($logo_url); ?>" alt="Logo Preview" style="display:block; width:<?php echo esc_attr($logo_width); ?>px; max-width:100%; height:auto;" />
                            </div>
                        </div>
                        <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                            <input type="url" name="tcb_email_logo_url" id="tcb_email_logo_url" value="<?php echo esc_attr($logo_url); ?>" class="regular-text" style="width: 100%; max-width: 440px;" placeholder="Upload or select a logo from Media Library" />
                            <button type="button" class="button button-secondary" id="tcb-upload-logo-btn">Upload / Choose Logo</button>
                            <button type="button" class="button" id="tcb-remove-logo-btn" style="color:#b32d2e; <?php echo empty($logo_url) ? 'display:none;' : ''; ?>">Remove</button>
                        </div>
                        <p class="description">Tip: For best display across Gmail and Outlook, upload a clean JPG (on a white background) or standard 24-bit PNG around 320px to 400px wide.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_logo_width">Logo Display Width (px)</label></th>
                    <td>
                        <input type="number" name="tcb_email_logo_width" id="tcb_email_logo_width" value="<?php echo esc_attr($logo_width); ?>" min="80" max="300" step="5" style="width:90px;" /> px
                        <p class="description">Recommended: <code>140</code> to <code>180</code> px. Scales automatically on mobile screens.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_from_name">Sender Name</label></th>
                    <td>
                        <input type="text" name="tcb_email_from_name" id="tcb_email_from_name" value="<?php echo esc_attr($from_name); ?>" class="regular-text" />
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_from_address">Sender Email (From)</label></th>
                    <td>
                        <input type="email" name="tcb_email_from_address" id="tcb_email_from_address" value="<?php echo esc_attr($from_email); ?>" class="regular-text" />
                        <p class="description">Default: <code>foh@thecyclebistro.com</code>. If you use an SMTP plugin, ensure "Force From Email" does not override this address.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_reply_to">Customer Reply-To Email</label></th>
                    <td>
                        <input type="email" name="tcb_email_reply_to" id="tcb_email_reply_to" value="<?php echo esc_attr($reply_to); ?>" class="regular-text" />
                        <p class="description">Where replies go when a customer responds to their confirmation email.</p>
                    </td>
                </tr>
            </table>

            <hr />
            <h2 class="title">Team New Order Notification Email</h2>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row"><label for="tcb_notification_emails">Recipient Emails</label></th>
                    <td>
                        <input type="text" name="tcb_notification_emails" id="tcb_notification_emails" value="<?php echo esc_attr($admin_emails); ?>" class="regular-text" style="width: 100%; max-width: 600px;" />
                        <p class="description">Enter team email addresses separated by commas.</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_admin_email_subject">Email Subject</label></th>
                    <td>
                        <input type="text" name="tcb_admin_email_subject" id="tcb_admin_email_subject" value="<?php echo esc_attr($admin_subject); ?>" class="regular-text" style="width: 100%; max-width: 600px;" />
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">Email Body</th>
                    <td>
                        <div style="max-width: 720px;">
                            <?php
                            wp_editor($admin_body, 'tcb_admin_email_body', array(
                                'textarea_name' => 'tcb_admin_email_body',
                                'media_buttons' => false,
                                'textarea_rows' => 8,
                                'teeny'         => true,
                            ));
                            ?>
                        </div>
                        <p class="description">Use <code>{order_details_table}</code> to insert the full formatted summary including Pickup Date and Pickup Time.</p>
                    </td>
                </tr>
            </table>

            <hr />
            <h2 class="title">Customer Confirmation Email</h2>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Enable Customer Email</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_customer_email" id="tcb_enable_customer_email" value="yes" <?php checked($customer_enabled, 'yes'); ?> />
                        <label for="tcb_enable_customer_email">Automatically send a confirmation email to the customer after payment is confirmed.</label>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_customer_email_subject">Email Subject</label></th>
                    <td>
                        <input type="text" name="tcb_customer_email_subject" id="tcb_customer_email_subject" value="<?php echo esc_attr($customer_subject); ?>" class="regular-text" style="width: 100%; max-width: 600px;" />
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">Email Body</th>
                    <td>
                        <div style="max-width: 720px;">
                            <?php
                            wp_editor($customer_body, 'tcb_customer_email_body', array(
                                'textarea_name' => 'tcb_customer_email_body',
                                'media_buttons' => false,
                                'textarea_rows' => 10,
                                'teeny'         => true,
                            ));
                            ?>
                        </div>
                        <p class="description">Sent directly to the customer's email address from your configured Sender Email above.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button('Save All Settings'); ?>
        </form>

        <hr style="margin: 30px 0;" />

        <!-- Separate Form: Send Test Email Tool -->
        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:20px 24px; max-width:740px;">
            <h2 style="margin-top:0;">Send Test Email</h2>
            <p class="description" style="margin-bottom:15px;">Save your settings above first, then send a sample order email to preview your logo, formatting, Pickup Date/Time, and sender address.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tcb_send_test_email" />
                <?php wp_nonce_field('tcb_send_test_email_action', 'tcb_test_email_nonce'); ?>
                <table class="form-table" style="margin-top:0;">
                    <tr>
                        <th scope="row" style="width:160px;"><label for="tcb_test_email_to">Send Test To</label></th>
                        <td>
                            <input type="email" name="tcb_test_email_to" id="tcb_test_email_to" value="<?php echo esc_attr($current_user->user_email); ?>" class="regular-text" required />
                            <p class="description">Both test templates will be sent to this address (or select one template below).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="tcb_test_email_type">Email Template</label></th>
                        <td>
                            <select name="tcb_test_email_type" id="tcb_test_email_type">
                                <option value="both">Both (Team + Customer Confirmation)</option>
                                <option value="admin">Team New Order Email Only</option>
                                <option value="customer">Customer Confirmation Email Only</option>
                            </select>
                        </td>
                    </tr>
                </table>
                <p class="submit" style="margin-bottom:0; padding-bottom:0;">
                    <button type="submit" class="button button-secondary">Send Test Email Now</button>
                </p>
            </form>
        </div>
    </div>

    <script>
    jQuery(document).ready(function($){
        var mediaFrame;
        $('#tcb-upload-logo-btn').on('click', function(e){
            e.preventDefault();
            if (mediaFrame) {
                mediaFrame.open();
                return;
            }
            mediaFrame = wp.media({
                title: 'Select or Upload Email Logo',
                button: { text: 'Use This Logo' },
                library: { type: 'image' },
                multiple: false
            });
            mediaFrame.on('select', function(){
                var attachment = mediaFrame.state().get('selection').first().toJSON();
                if (attachment && attachment.url) {
                    $('#tcb_email_logo_url').val(attachment.url);
                    $('#tcb-logo-preview').attr('src', attachment.url);
                    $('#tcb-logo-preview-wrap').show();
                    $('#tcb-remove-logo-btn').show();
                }
            });
            mediaFrame.open();
        });

        $('#tcb-remove-logo-btn').on('click', function(e){
            e.preventDefault();
            $('#tcb_email_logo_url').val('');
            $('#tcb-logo-preview').attr('src', '');
            $('#tcb-logo-preview-wrap').hide();
            $(this).hide();
        });

        $('#tcb_email_logo_width').on('input change', function(){
            var w = parseInt($(this).val(), 10);
            if (w >= 80 && w <= 300) {
                $('#tcb-logo-preview').css('width', w + 'px');
            }
        });

        function updateShareLinkPreview() {
            var base = ($('#tcb_late_access_url').val() || '').trim();
            var key  = ($('#tcb_late_access_key').val() || '').replace(/[^a-zA-Z0-9_-]/g, '');
            if (!base || !key) return;
            try {
                var u = new URL(base);
                u.searchParams.set('access', key);
                u.hash = 'order';
                $('#tcb-share-link-preview').val(u.toString());
            } catch (err) {
                var sep = base.indexOf('?') === -1 ? '?' : '&';
                $('#tcb-share-link-preview').val(base + sep + 'access=' + encodeURIComponent(key) + '#order');
            }
        }

        $('#tcb_late_access_url, #tcb_late_access_key').on('input change', updateShareLinkPreview);

        $('#tcb-copy-share-link-btn').on('click', function(){
            var val = $('#tcb-share-link-preview').val();
            if (!val) return;
            var msgEl = $('#tcb-copy-share-link-msg');
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(val).then(function(){
                    msgEl.text('Copied!');
                    setTimeout(function(){ msgEl.text(''); }, 3000);
                });
            } else {
                var input = document.getElementById('tcb-share-link-preview');
                input.select();
                try { document.execCommand('copy'); msgEl.text('Copied!'); } catch (err) {}
                setTimeout(function(){ msgEl.text(''); }, 3000);
            }
        });
    });
    </script>
    <?php
}

add_action('admin_post_tcb_send_test_email', 'tcb_handle_send_test_email');

function tcb_handle_send_test_email() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    if (!isset($_POST['tcb_test_email_nonce']) || !wp_verify_nonce($_POST['tcb_test_email_nonce'], 'tcb_send_test_email_action')) {
        wp_die('Security check failed.');
    }

    $to_email   = isset($_POST['tcb_test_email_to']) ? sanitize_email($_POST['tcb_test_email_to']) : '';
    $type       = isset($_POST['tcb_test_email_type']) ? sanitize_text_field($_POST['tcb_test_email_type']) : 'both';
    $report_key = 'tcb_test_email_report_' . get_current_user_id();

    if (empty($to_email) || !is_email($to_email)) {
        set_transient($report_key, array(
            'to'     => $to_email,
            'all_ok' => false,
            'items'  => array('Invalid email address provided.'),
        ), 60);
        wp_redirect(admin_url('admin.php?page=tcb-settings'));
        exit;
    }

    $sample_order = array(
        'order_ref'       => 'TCB-TEST2026',
        'item_name'       => 'Turkey Takeaway 2026',
        'customer_name'   => 'Alex Sample',
        'customer_email'  => 'sample.customer@example.com',
        'customer_phone'  => '+971 50 000 0000',
        'preferred_date'  => '2026-12-24 at 14:00',
        'notes'           => 'Test order note: Please pack gravy separately. No nuts.',
        'sets'            => 2,
        'promo_code'      => 'VIPTEST',
        'discount_amount' => 100.00,
        'amount'          => 1100.00,
        'ngenius_ref'     => 'TEST-NGENIUS-REF-001',
        'status'          => 'Paid - CAPTURED (Test)',
        'order_source'    => 'Online',
    );

    $last_mail_error = '';
    $capture_error = function($wp_error) use (&$last_mail_error) {
        if (is_wp_error($wp_error)) {
            $last_mail_error = $wp_error->get_error_message();
        }
    };
    add_action('wp_mail_failed', $capture_error);

    $items  = array();
    $all_ok = true;

    if ($type === 'both' || $type === 'admin') {
        $last_mail_error = '';
        $ok = tcb_send_admin_order_email($sample_order, $to_email, true);
        if ($ok) {
            $items[] = 'Team New Order Email: Sent successfully ([TEST - Team] subject).';
        } else {
            $all_ok = false;
            $items[] = 'Team New Order Email: Failed' . ($last_mail_error ? ' (' . $last_mail_error . ')' : '.');
        }
    }

    if ($type === 'both') {
        usleep(400000);
    }

    if ($type === 'both' || $type === 'customer') {
        $last_mail_error = '';
        $ok = tcb_send_customer_order_email($sample_order, $to_email, true, true);
        if ($ok) {
            $items[] = 'Customer Confirmation Email: Sent successfully ([TEST - Customer] subject).';
        } else {
            $all_ok = false;
            $items[] = 'Customer Confirmation Email: Failed' . ($last_mail_error ? ' (' . $last_mail_error . ')' : '.');
        }
    }

    remove_action('wp_mail_failed', $capture_error);

    set_transient($report_key, array(
        'to'     => $to_email,
        'all_ok' => $all_ok,
        'items'  => $items,
    ), 60);

    wp_redirect(admin_url('admin.php?page=tcb-settings'));
    exit;
}

function tcb_csv_safe_cell($value) {
    $str = (string) $value;
    if ($str === '') {
        return '';
    }
    if (preg_match('/^[=@\t\r]/', $str) || preg_match('/^[+-](?![0-9\s\-()]+$)/', $str)) {
        return "'" . $str;
    }
    return $str;
}

add_action('admin_action_tcb_export_csv', 'tcb_export_orders_csv');

function tcb_export_orders_csv() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tcb_export_csv_action')) {
        wp_die('Security check failed.');
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $results = $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 0 ORDER BY order_date DESC", ARRAY_A);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=catering-orders-' . date('Y-m-d') . '.csv');

    $output = fopen('php://output', 'w');
    
    fputcsv($output, array(
        'Order Ref', 'Order Source', 'Item Name', 'Customer Name', 'Email', 'Phone', 'Pickup Date', 'Pickup Time', 'Qty', 'Promo Code', 'Discount (AED)', 'Amount Paid (AED)', 'Gateway / POS Ref', 'Status', 'Prepared', 'Prepared At', 'Picked Up', 'Picked Up At', 'Order Placed On', 'Notes'
    ));

    foreach ($results as $row) {
        $schedule    = explode(' at ', $row['preferred_date']);
        $pickup_date = isset($schedule[0]) ? $schedule[0] : $row['preferred_date'];
        $pickup_time = isset($schedule[1]) ? $schedule[1] : '';
        $source      = !empty($row['order_source']) ? $row['order_source'] : 'Online';

        fputcsv($output, array_map('tcb_csv_safe_cell', array(
            $row['order_ref'],
            $source,
            $row['item_name'],
            $row['customer_name'],
            $row['customer_email'],
            $row['customer_phone'],
            $pickup_date,
            $pickup_time,
            $row['sets'],
            $row['promo_code'],
            $row['discount_amount'],
            $row['amount'],
            $row['ngenius_ref'],
            $row['status'],
            ((int) $row['is_prepared'] === 1) ? 'Yes' : 'No',
            !empty($row['prepared_at']) ? $row['prepared_at'] : '',
            ((int) $row['is_picked_up'] === 1) ? 'Yes' : 'No',
            !empty($row['picked_up_at']) ? $row['picked_up_at'] : '',
            $row['order_date'],
            $row['notes']
        )));
    }
    
    fclose($output);
    exit;
}

// ==========================================
// 5. FRONTEND DATA BRIDGE (JS GLOBALS)
// ==========================================
add_action('wp_head', 'tcb_inject_frontend_settings');

function tcb_inject_frontend_settings() {
    $show_promo = get_option('tcb_enable_promo_field', 'yes') === 'yes' ? 'true' : 'false';
    echo "<script>window.tcbSettings = { showPromo: {$show_promo} };</script>\n";
}

// ==========================================
// 6. PROMO CODE MANAGEMENT (CPT)
// ==========================================
add_action('init', 'tcb_register_promo_cpt');

function tcb_register_promo_cpt() {
    register_post_type('tcb_promo', array(
        'labels' => array('name' => 'Promo Codes', 'singular_name' => 'Promo Code', 'add_new' => 'Add New Promo', 'add_new_item' => 'Add New Promo Code', 'edit_item' => 'Edit Promo Code'),
        'public' => false, 'show_ui' => true, 'show_in_menu'=> 'tcb-turkey-orders', 'supports' => array('title'), 
    ));
}

add_action('add_meta_boxes', 'tcb_add_promo_meta_box');
function tcb_add_promo_meta_box() { add_meta_box('tcb_promo_details', 'Discount Details', 'tcb_render_promo_meta_box', 'tcb_promo', 'normal', 'high'); }

function tcb_render_promo_meta_box($post) {
    wp_nonce_field('tcb_save_promo_data', 'tcb_promo_nonce');
    $type = get_post_meta($post->ID, '_promo_type', true) ?: 'fixed';
    $value = get_post_meta($post->ID, '_promo_value', true) ?: '';
    ?>
    <table class="form-table">
        <tr>
            <th><label for="promo_type">Discount Type</label></th>
            <td>
                <select name="promo_type" id="promo_type">
                    <option value="fixed" <?php selected($type, 'fixed'); ?>>Fixed Amount (AED)</option>
                    <option value="percent" <?php selected($type, 'percent'); ?>>Percentage (%)</option>
                </select>
            </td>
        </tr>
        <tr>
            <th><label for="promo_value">Discount Value</label></th>
            <td><input type="number" step="0.01" name="promo_value" id="promo_value" value="<?php echo esc_attr($value); ?>" class="regular-text" required></td>
        </tr>
    </table>
    <?php
}

add_action('save_post', 'tcb_save_promo_meta');
function tcb_save_promo_meta($post_id) {
    if (!isset($_POST['tcb_promo_nonce']) || !wp_verify_nonce($_POST['tcb_promo_nonce'], 'tcb_save_promo_data')) return;
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('edit_post', $post_id)) return;
    if (isset($_POST['promo_type'])) { update_post_meta($post_id, '_promo_type', sanitize_text_field($_POST['promo_type'])); }
    if (isset($_POST['promo_value'])) { update_post_meta($post_id, '_promo_value', floatval($_POST['promo_value'])); }
}

function tcb_get_valid_promos() {
    $promos = array();
    $query = new WP_Query(array('post_type' => 'tcb_promo', 'posts_per_page' => -1, 'post_status' => 'publish'));
    if ($query->have_posts()) {
        foreach ($query->posts as $p) {
            $type = get_post_meta($p->ID, '_promo_type', true);
            $val = get_post_meta($p->ID, '_promo_value', true);
            $promos[strtoupper(trim($p->post_title))] = array('type' => $type, 'value' => (float)$val);
        }
    }
    return $promos;
}

// ==========================================
// 7. SERVER-SIDE SECURITY & MATH HELPERS
// ==========================================
function tcb_verify_checkout_payload($item_name, $base_price, $hash) {
    return wp_hash($item_name . '|' . $base_price, 'nonce') === $hash;
}

add_action('wp_ajax_nopriv_tcb_validate_promo', 'tcb_ajax_validate_promo');
add_action('wp_ajax_tcb_validate_promo', 'tcb_ajax_validate_promo');

function tcb_ajax_validate_promo() {
    $promo      = isset($_POST['promo']) ? strtoupper(sanitize_text_field($_POST['promo'])) : '';
    $sets       = isset($_POST['sets']) ? intval($_POST['sets']) : 0;
    $item_name  = isset($_POST['cb_item_name']) ? sanitize_text_field($_POST['cb_item_name']) : '';
    $base_price = isset($_POST['cb_base_price']) ? floatval($_POST['cb_base_price']) : 0;
    $hash       = isset($_POST['cb_price_hash']) ? sanitize_text_field($_POST['cb_price_hash']) : '';

    $is_valid = false;
    if (!empty($hash)) {
        $is_valid = tcb_verify_checkout_payload($item_name, $base_price, $hash);
    } else {
        $base_price = 600;
        $is_valid = true;
    }

    if (empty($promo) || $sets < 1 || !$is_valid) { 
        wp_send_json_error('Security validation failed.'); 
    }

    $promos = tcb_get_valid_promos();
    if (isset($promos[$promo])) {
        $base_total = $sets * $base_price;
        $discount_amt = ($promos[$promo]['type'] == 'fixed') ? $promos[$promo]['value'] : ($base_total * ($promos[$promo]['value'] / 100));
        $discount_amt = min($discount_amt, $base_total);
        wp_send_json_success(array('code' => $promo, 'discount' => round($discount_amt, 2)));
    } else {
        wp_send_json_error('Invalid code.');
    }
}

// ==========================================
// 8. AJAX: PUBLIC ONLINE PAYMENT PROCESSOR & LATE ACCESS VERIFIER
// ==========================================
add_action('wp_ajax_nopriv_tcb_verify_late_access', 'tcb_ajax_verify_late_access');
add_action('wp_ajax_tcb_verify_late_access', 'tcb_ajax_verify_late_access');

function tcb_ajax_verify_late_access() {
    nocache_headers();

    $ip_key   = 'tcb_late_fails_' . md5(tcb_foh_get_client_ip());
    $failures = (int) get_transient($ip_key);
    if ($failures >= 20) {
        wp_send_json_error('Too many invalid attempts. Please try again later.');
    }

    $submitted_key = isset($_POST['access_key']) ? trim(sanitize_text_field(wp_unslash($_POST['access_key']))) : '';
    if (tcb_is_valid_late_access_key($submitted_key)) {
        delete_transient($ip_key);
        $cfg = tcb_get_late_access_config();
        wp_send_json_success(array(
            'valid'           => true,
            'min_pickup_date' => $cfg['min_pickup_date'],
            'max_pickup_date' => $cfg['max_pickup_date'],
        ));
    }

    set_transient($ip_key, $failures + 1, 15 * MINUTE_IN_SECONDS);
    wp_send_json_error('Extended booking link is invalid or currently closed.');
}

add_action('wp_ajax_nopriv_tcb_process_turkey', 'tcb_process_turkey_payment');
add_action('wp_ajax_tcb_process_turkey', 'tcb_process_turkey_payment');

function tcb_process_turkey_payment() {
    $item_name     = isset($_POST['cb_item_name']) ? sanitize_text_field($_POST['cb_item_name']) : 'Turkey Takeaway 2026';
    $late_key      = isset($_POST['cb_late_key']) ? trim(sanitize_text_field(wp_unslash($_POST['cb_late_key']))) : '';
    $is_late_order = false;

    // Enforce Deadline Server-Side for the Public Turkey Campaign (Dubai Time)
    if (strpos(strtolower($item_name), 'turkey') !== false) {
        $deadline_timestamp = strtotime('2026-12-22T23:59:59+04:00');
        if (time() > $deadline_timestamp) {
            if (tcb_is_valid_late_access_key($late_key)) {
                $is_late_order = true;
            } else {
                wp_send_json_error('Booking is officially closed. No new orders can be accepted.');
            }
        }
    }

    global $wpdb;
    
    $first_name = isset($_POST['firstName']) ? sanitize_text_field($_POST['firstName']) : '';
    $last_name  = isset($_POST['lastName']) ? sanitize_text_field($_POST['lastName']) : '';
    $email      = isset($_POST['email']) ? sanitize_email($_POST['email']) : '';
    $phone      = isset($_POST['phone']) ? sanitize_text_field($_POST['phone']) : '';
    $date       = isset($_POST['date']) ? sanitize_text_field($_POST['date']) : '';
    $notes      = isset($_POST['notes']) ? sanitize_textarea_field($_POST['notes']) : '';
    $sets       = isset($_POST['sets']) ? intval($_POST['sets']) : 0;
    $promo      = isset($_POST['promo']) ? strtoupper(sanitize_text_field($_POST['promo'])) : '';
    
    $base_price = isset($_POST['cb_base_price']) ? floatval($_POST['cb_base_price']) : 0;
    $hash       = isset($_POST['cb_price_hash']) ? sanitize_text_field($_POST['cb_price_hash']) : '';

    $is_valid = false;
    if (!empty($hash)) {
        $is_valid = tcb_verify_checkout_payload($item_name, $base_price, $hash);
    } else {
        $item_name = 'Turkey Takeaway 2026';
        $base_price = 600;
        $is_valid = true;
    }

    if (empty($first_name) || empty($email) || $sets < 1 || !$is_valid) {
        wp_send_json_error('Invalid submission data.');
    }

    // Enforce Earliest Allowed Pickup Date server-side for Extended Link orders
    if ($is_late_order) {
        $late_cfg        = tcb_get_late_access_config();
        $parsed_schedule = tcb_parse_pickup_schedule($date);
        $raw_pickup_date = $parsed_schedule['raw_date'];
        if (empty($raw_pickup_date) || $raw_pickup_date < $late_cfg['min_pickup_date'] || $raw_pickup_date > $late_cfg['max_pickup_date']) {
            $min_label = date('F j, Y', strtotime($late_cfg['min_pickup_date']));
            wp_send_json_error('Please select an available pickup date between ' . $min_label . ' and December 31, 2026.');
        }
    }

    $base_total = $sets * $base_price;
    $discount_amt = 0;
    $promos = tcb_get_valid_promos();
    
    if (!empty($promo) && isset($promos[$promo])) {
        $discount_amt = ($promos[$promo]['type'] == 'fixed') ? $promos[$promo]['value'] : ($base_total * ($promos[$promo]['value'] / 100));
    }
    
    $final_amount = max(0, $base_total - $discount_amt);
    $local_order_id = 'TCB-' . strtoupper(uniqid());
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $order_source = $is_late_order ? 'Online - Extended Link' : 'Online';

    $wpdb->insert(
        $table_name,
        array(
            'order_ref'       => $local_order_id,
            'item_name'       => $item_name,
            'customer_name'   => trim($first_name . ' ' . $last_name),
            'customer_email'  => $email,
            'customer_phone'  => $phone,
            'preferred_date'  => $date,
            'notes'           => $notes,
            'sets'            => $sets,
            'promo_code'      => $promo,
            'discount_amount' => $discount_amt,
            'amount'          => $final_amount,
            'status'          => 'Pending',
            'order_source'    => $order_source,
            'is_prepared'     => 0,
            'is_picked_up'    => 0,
            'is_trashed'      => 0
        ),
        array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%f', '%f', '%s', '%s', '%d', '%d', '%d')
    );

    if ($final_amount <= 0) {
        $wpdb->update($table_name, array('status' => 'Paid - 100% Free VIP'), array('order_ref' => $local_order_id));
        $order_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE order_ref = %s", $local_order_id), ARRAY_A);
        if ($order_data) { tcb_send_new_order_email($order_data); }
        wp_send_json_success( array( 'payment_url' => site_url('/thank-you/?ref=' . $local_order_id . '-VIP') ) );
    }

    $endpoint = 'https://thecyclehub.com/wp-json/bistro-bridge/v1/pay';
    $payload = array(
        'order_id'   => $local_order_id,
        'amount'     => $final_amount,
        'currency'   => 'AED',
        'email'      => $email,
        'first_name' => $first_name,
        'last_name'  => $last_name,
        'return_url' => site_url('/thank-you/')
    );

    $response = wp_remote_post($endpoint, array(
        'headers' => array( 'Content-Type' => 'application/json', 'x-bistro-token' => defined('BISTRO_BRIDGE_SECRET') ? BISTRO_BRIDGE_SECRET : '' ),
        'body'    => wp_json_encode( $payload ),
        'timeout' => 20,
    ));

    if ( is_wp_error( $response ) ) { wp_send_json_error( 'Bridge Error: ' . $response->get_error_message() ); }
    $body = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( isset( $body['success'] ) && $body['success'] === true ) {
        $wpdb->update($table_name, array('ngenius_ref' => sanitize_text_field($body['reference'])), array('order_ref' => $local_order_id));
        wp_send_json_success( array( 'payment_url' => esc_url_raw( $body['payment_url'] ) ) );
    } else {
        wp_send_json_error( 'Gateway Error: Failed to generate payment link.' );
    }
}

// ==========================================
// 9. VERIFICATION SHORTCODE & EMAIL SYSTEM
// ==========================================
add_shortcode('tcb_verify_payment', 'tcb_render_verification_status');

function tcb_render_verification_status() {
    if ( !isset($_GET['ref']) || empty($_GET['ref']) ) {
        return '<h3>Order Received</h3><p>We are reviewing your submission. No payment reference found.</p>';
    }

    $reference = sanitize_text_field($_GET['ref']);
    if (strpos($reference, '-VIP') !== false) {
        return '<div style="padding:30px; background:#f4fdf4; border:2px solid #176b3b; text-align:center; border-radius:12px; margin-bottom: 20px;">
                    <h2 style="color:#176b3b; margin-top:0;">Reservation Confirmed!</h2>
                    <p>Your VIP reservation is confirmed. Reference: <strong>' . esc_html(str_replace('-VIP', '', $reference)) . '</strong></p>
                </div>';
    }

    $endpoint = 'https://thecyclehub.com/wp-json/bistro-bridge/v1/verify';
    $response = wp_remote_post($endpoint, array(
        'headers' => array( 'Content-Type' => 'application/json', 'x-bistro-token' => defined('BISTRO_BRIDGE_SECRET') ? BISTRO_BRIDGE_SECRET : '' ),
        'body'    => wp_json_encode( array('reference' => $reference) ),
        'timeout' => 20,
    ));

    if ( is_wp_error( $response ) ) return '<p>Error confirming payment connection. Please contact support.</p>';
    $body = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( isset($body['success']) && $body['success'] === true ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'tcb_transactions';
        $state = $body['state'];

        if ( in_array( $state, array('CAPTURED', 'AUTHORISED', 'PURCHASED'), true ) ) {
            $order_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE ngenius_ref = %s", $reference), ARRAY_A);
            
            if ($order_data && $order_data['status'] === 'Pending') {
                $wpdb->update($table_name, array('status' => 'Paid - ' . $state), array('ngenius_ref' => $reference));
                $order_data['status'] = 'Paid - ' . $state;
                tcb_send_new_order_email($order_data); 
            }

            return '<div style="padding:30px; background:#f4fdf4; border:2px solid #176b3b; text-align:center; border-radius:12px; margin-bottom: 20px;">
                        <h2 style="color:#176b3b; margin-top:0;">Payment Successful!</h2>
                        <p>Your reservation is confirmed. Reference: <strong>' . esc_html($reference) . '</strong></p>
                    </div>';
        } else {
            $wpdb->update($table_name, array('status' => 'Failed - ' . $state), array('ngenius_ref' => $reference));
            return '<div style="padding:30px; background:#fef2f2; border:2px solid #991b1b; text-align:center; border-radius:12px; margin-bottom: 20px;">
                        <h2 style="color:#991b1b; margin-top:0;">Payment Declined</h2>
                        <p>Your transaction was not completed. Please try again or contact support.</p>
                    </div>';
        }
    }
    return '<p>Unable to verify payment status. Please contact the restaurant.</p>';
}

function tcb_parse_pickup_schedule($preferred_date) {
    $raw      = trim((string) $preferred_date);
    $parts    = explode(' at ', $raw);
    $raw_date = isset($parts[0]) ? trim($parts[0]) : '';
    $raw_time = isset($parts[1]) ? trim($parts[1]) : '';

    $formatted_date = 'Not specified';
    $short_date     = 'Not set';
    $sort_date      = '9999-99-99';
    if (!empty($raw_date)) {
        $ts = strtotime($raw_date);
        if ($ts !== false) {
            $formatted_date = date('F j, Y', $ts);
            $short_date     = date('D, M j', $ts);
            $sort_date      = date('Y-m-d', $ts);
        } else {
            $formatted_date = $raw_date;
            $short_date     = $raw_date;
        }
    }

    $formatted_time = 'Not specified';
    $sort_time      = '99:99';
    if (!empty($raw_time)) {
        $ts_time = strtotime($raw_time);
        if ($ts_time !== false) {
            $formatted_time = date('g:i A', $ts_time);
            $sort_time      = date('H:i', $ts_time);
        } else {
            $formatted_time = $raw_time;
        }
    }

    return array(
        'raw_date'   => $raw_date,
        'date'       => $formatted_date,
        'short_date' => $short_date,
        'time'       => $formatted_time,
        'sort_key'   => $sort_date . ' ' . $sort_time,
    );
}

function tcb_build_order_details_table($order_data, $is_admin = false) {
    $schedule      = tcb_parse_pickup_schedule($order_data['preferred_date']);
    $discount      = floatval($order_data['discount_amount']);
    $amount        = floatval($order_data['amount']);
    $email_display = !empty($order_data['customer_email']) ? esc_html($order_data['customer_email']) : 'Not provided';

    $rows = array(
        'Order Reference'  => esc_html($order_data['order_ref']),
        'Item'             => esc_html($order_data['item_name']),
        'Quantity (Sets)'  => esc_html($order_data['sets']),
        'Pickup Date'      => '<strong>' . esc_html($schedule['date']) . '</strong>',
        'Pickup Time'      => '<strong>' . esc_html($schedule['time']) . '</strong>',
        'Customer Name'    => esc_html($order_data['customer_name']),
        'Phone / WhatsApp' => esc_html($order_data['customer_phone']),
        'Email Address'    => $email_display,
    );

    if (!empty($order_data['promo_code'])) {
        $rows['Promo Code'] = esc_html($order_data['promo_code']);
    }
    if ($discount > 0) {
        $rows['Discount'] = '- AED ' . number_format($discount, 2);
    }

    $rows['Total Amount'] = '<strong style="color:#176b3b; font-size:16px;">AED ' . number_format($amount, 2) . '</strong>';

    if ($is_admin) {
        $rows['Order Source']      = esc_html(!empty($order_data['order_source']) ? $order_data['order_source'] : 'Online');
        $rows['Payment Status']    = esc_html($order_data['status']);
        $rows['Gateway / POS Ref'] = esc_html($order_data['ngenius_ref'] ?: 'N/A (100% Free VIP)');
    }

    $html  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; border-collapse:collapse; margin:20px 0; border:1px solid #d9e8cb; border-radius:10px; overflow:hidden;">';
    $html .= '<tr><td colspan="2" style="background-color:#edf7df; color:#176b3b; font-size:13px; font-weight:700; text-transform:uppercase; letter-spacing:0.06em; padding:12px 16px; border-bottom:1px solid #d9e8cb;">Order &amp; Pickup Details</td></tr>';

    foreach ($rows as $label => $value) {
        $html .= '<tr>';
        $html .= '<td style="padding:10px 16px; border-bottom:1px solid #eef2ec; color:#5d655d; font-size:14px; width:40%; vertical-align:top;">' . esc_html($label) . '</td>';
        $html .= '<td style="padding:10px 16px; border-bottom:1px solid #eef2ec; color:#272329; font-size:14px; width:60%; vertical-align:top;">' . $value . '</td>';
        $html .= '</tr>';
    }

    $html .= '</table>';
    return $html;
}

function tcb_replace_email_placeholders($template, $order_data, $for_html = true, $is_admin = false) {
    $schedule  = tcb_parse_pickup_schedule($order_data['preferred_date']);
    $notes_raw = !empty($order_data['notes']) ? $order_data['notes'] : 'None provided';
    $promo_raw = !empty($order_data['promo_code']) ? $order_data['promo_code'] : 'None';
    $ref_raw   = !empty($order_data['ngenius_ref']) ? $order_data['ngenius_ref'] : 'N/A (100% Free VIP)';
    $email_raw = !empty($order_data['customer_email']) ? $order_data['customer_email'] : 'Not provided';

    $replacements = array(
        '{order_ref}'       => $for_html ? esc_html($order_data['order_ref']) : $order_data['order_ref'],
        '{item_name}'       => $for_html ? esc_html($order_data['item_name']) : $order_data['item_name'],
        '{sets}'            => $for_html ? esc_html($order_data['sets']) : $order_data['sets'],
        '{customer_name}'   => $for_html ? esc_html($order_data['customer_name']) : $order_data['customer_name'],
        '{customer_email}'  => $for_html ? esc_html($email_raw) : $email_raw,
        '{customer_phone}'  => $for_html ? esc_html($order_data['customer_phone']) : $order_data['customer_phone'],
        '{pickup_date}'     => $for_html ? esc_html($schedule['date']) : $schedule['date'],
        '{pickup_time}'     => $for_html ? esc_html($schedule['time']) : $schedule['time'],
        '{notes}'           => $for_html ? nl2br(esc_html($notes_raw)) : $notes_raw,
        '{promo_code}'      => $for_html ? esc_html($promo_raw) : $promo_raw,
        '{discount_amount}' => 'AED ' . number_format(floatval($order_data['discount_amount']), 2),
        '{amount}'          => 'AED ' . number_format(floatval($order_data['amount']), 2),
        '{ngenius_ref}'     => $for_html ? esc_html($ref_raw) : $ref_raw,
        '{status}'          => $for_html ? esc_html($order_data['status']) : $order_data['status'],
    );

    if ($for_html) {
        $replacements['{order_details_table}'] = tcb_build_order_details_table($order_data, $is_admin);
    }

    return strtr($template, $replacements);
}

function tcb_wrap_html_email($title, $inner_html) {
    $defaults   = tcb_get_email_defaults();
    $logo_url   = get_option('tcb_email_logo_url', $defaults['logo_url']);
    $logo_width = tcb_sanitize_logo_width(get_option('tcb_email_logo_width', $defaults['logo_width']));
    $mobile_w   = min($logo_width, 145);

    if (!empty($logo_url)) {
        $header_markup = '<tr>
            <td align="center" style="background-color:#ffffff; padding:24px 24px 18px; border-bottom:4px solid #176b3b;">
              <img src="' . esc_url($logo_url) . '" alt="The Cycle Bistro" width="' . esc_attr($logo_width) . '" class="tcb-logo" style="display:block; margin:0 auto; width:' . esc_attr($logo_width) . 'px; max-width:100%; height:auto; border:0; outline:none; text-decoration:none;">
            </td>
          </tr>';
    } else {
        $header_markup = '<tr>
            <td align="center" style="background-color:#176b3b; padding:22px 24px; color:#ffffff; font-size:20px; font-weight:800; letter-spacing:0.02em;">
              The Cycle Bistro
            </td>
          </tr>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . esc_html($title) . '</title>
<style>
  @media only screen and (max-width: 600px) {
    .tcb-email-container { width: 100% !important; border-radius: 0 !important; }
    .tcb-email-pad { padding: 22px 18px !important; }
    .tcb-logo { width: ' . esc_attr($mobile_w) . 'px !important; height: auto !important; }
  }
</style>
</head>
<body style="margin:0; padding:0; background-color:#f3f7ef; font-family:Inter, -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; color:#272329; -webkit-text-size-adjust:100%;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f7ef; width:100%; padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" class="tcb-email-container" style="width:600px; max-width:100%; background-color:#ffffff; border-radius:16px; overflow:hidden; border:1px solid #dce8d2;">
          ' . $header_markup . '
          <tr>
            <td class="tcb-email-pad" style="padding:30px 32px; font-size:15px; line-height:1.6; color:#272329;">
              <h2 style="margin:0 0 18px; font-size:22px; line-height:1.25; color:#176b3b;">' . esc_html($title) . '</h2>
              ' . $inner_html . '
            </td>
          </tr>
          <tr>
            <td align="center" style="background-color:#f8fbf5; padding:18px 24px; border-top:1px solid #e6eee0; font-size:12px; color:#5d655d;">
              The Cycle Bistro &middot; Dubai, United Arab Emirates<br>
              <a href="https://thecyclebistro.com/" style="color:#176b3b; text-decoration:none; font-weight:600;">thecyclebistro.com</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>';
}

function tcb_clean_header_value($str) {
    return trim(str_replace(array("\r", "\n"), '', (string) $str));
}

function tcb_send_admin_order_email($order_data, $override_to = '', $is_test = false) {
    $defaults   = tcb_get_email_defaults();
    $from_name  = tcb_clean_header_value(get_option('tcb_email_from_name', $defaults['from_name']));
    $from_email = sanitize_email(get_option('tcb_email_from_address', $defaults['from_email']));
    $reply_to   = sanitize_email(get_option('tcb_email_reply_to', $defaults['reply_to']));

    if (empty($from_email)) { $from_email = 'foh@thecyclebistro.com'; }
    if (empty($reply_to))   { $reply_to   = $from_email; }

    if (!empty($override_to)) {
        $admin_to = sanitize_email($override_to);
        $admin_to_list = array(strtolower($admin_to));
    } else {
        $emails_option = get_option('tcb_notification_emails', $defaults['admin_emails']);
        $parsed = array_filter(array_map('sanitize_email', array_map('trim', explode(',', $emails_option))));
        if (empty($parsed)) { return false; }
        $admin_to = $parsed;
        $admin_to_list = array_map('strtolower', $parsed);
    }

    if (empty($admin_to)) { return false; }

    $admin_subject_tpl = get_option('tcb_admin_email_subject', $defaults['admin_subject']);
    $admin_body_tpl    = get_option('tcb_admin_email_body', $defaults['admin_body']);

    $admin_subject = tcb_replace_email_placeholders($admin_subject_tpl, $order_data, false, true);
    if ($is_test) {
        $admin_subject = '[TEST - Team] ' . $admin_subject;
    }

    $admin_body = wpautop(tcb_replace_email_placeholders($admin_body_tpl, $order_data, true, true));
    $admin_html = tcb_wrap_html_email('New Order Confirmed', $admin_body);

    $admin_headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $from_name . ' <' . $from_email . '>',
    );

    $cust_email = isset($order_data['customer_email']) ? sanitize_email($order_data['customer_email']) : '';
    if (!$is_test && !empty($cust_email) && is_email($cust_email) && !in_array(strtolower($cust_email), $admin_to_list, true)) {
        $cust_name_clean = tcb_clean_header_value($order_data['customer_name']);
        $admin_headers[] = 'Reply-To: ' . $cust_name_clean . ' <' . $cust_email . '>';
    } else {
        $admin_headers[] = 'Reply-To: ' . $from_name . ' <' . $reply_to . '>';
    }

    return wp_mail($admin_to, $admin_subject, $admin_html, $admin_headers);
}

function tcb_send_customer_order_email($order_data, $override_to = '', $force_send = false, $is_test = false) {
    $defaults               = tcb_get_email_defaults();
    $customer_email_enabled = get_option('tcb_enable_customer_email', 'yes');

    if (!$force_send && $customer_email_enabled !== 'yes') { return false; }

    $customer_email = !empty($override_to) ? sanitize_email($override_to) : (isset($order_data['customer_email']) ? sanitize_email($order_data['customer_email']) : '');
    if (empty($customer_email) || !is_email($customer_email)) { return false; }

    $from_name  = tcb_clean_header_value(get_option('tcb_email_from_name', $defaults['from_name']));
    $from_email = sanitize_email(get_option('tcb_email_from_address', $defaults['from_email']));
    $reply_to   = sanitize_email(get_option('tcb_email_reply_to', $defaults['reply_to']));

    if (empty($from_email)) { $from_email = 'foh@thecyclebistro.com'; }
    if (empty($reply_to))   { $reply_to   = $from_email; }

    $cust_subject_tpl = get_option('tcb_customer_email_subject', $defaults['customer_subject']);
    $cust_body_tpl    = get_option('tcb_customer_email_body', $defaults['customer_body']);

    $cust_subject = tcb_replace_email_placeholders($cust_subject_tpl, $order_data, false, false);
    if ($is_test) {
        $cust_subject = '[TEST - Customer] ' . $cust_subject;
    }

    $cust_body = wpautop(tcb_replace_email_placeholders($cust_body_tpl, $order_data, true, false));
    $cust_html = tcb_wrap_html_email('Order Confirmation', $cust_body);

    $cust_headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $from_name . ' <' . $from_email . '>',
        'Reply-To: ' . $from_name . ' <' . $reply_to . '>',
    );

    return wp_mail($customer_email, $cust_subject, $cust_html, $cust_headers);
}

function tcb_send_new_order_email($order_data) {
    tcb_send_admin_order_email($order_data);
    tcb_send_customer_order_email($order_data);
}

// ==========================================
// 10. FRONTEND FOH ORDERS PORTAL (OPTION A TABLE + TOGGLEABLE TILES)
// ==========================================
function tcb_foh_get_client_ip() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return sanitize_text_field($_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : 'unknown';
}

function tcb_foh_make_token($pin) {
    return wp_hash('tcb_foh_access|' . $pin, 'auth');
}

function tcb_foh_verify_request_auth() {
    $defaults   = tcb_get_email_defaults();
    $stored_pin = (string) get_option('tcb_foh_portal_pin', $defaults['foh_pin']);
    $valid_tok  = tcb_foh_make_token($stored_pin);

    $submitted_pin   = isset($_POST['pin']) ? trim(sanitize_text_field($_POST['pin'])) : '';
    $submitted_token = isset($_POST['token']) ? trim(sanitize_text_field($_POST['token'])) : '';

    $ip_key   = 'tcb_foh_fails_' . md5(tcb_foh_get_client_ip());
    $failures = (int) get_transient($ip_key);
    if ($failures >= 10) {
        wp_send_json_error('Too many failed PIN attempts. Please wait 15 minutes and try again.');
    }

    if (!empty($submitted_token) && hash_equals($valid_tok, $submitted_token)) {
        return $valid_tok;
    }

    if (!empty($submitted_pin) && hash_equals($stored_pin, $submitted_pin)) {
        delete_transient($ip_key);
        return $valid_tok;
    }

    set_transient($ip_key, $failures + 1, 15 * MINUTE_IN_SECONDS);
    wp_send_json_error('Invalid PIN code. Please try again.');
}

add_action('wp_ajax_nopriv_tcb_foh_fetch_orders', 'tcb_ajax_foh_fetch_orders');
add_action('wp_ajax_tcb_foh_fetch_orders', 'tcb_ajax_foh_fetch_orders');

function tcb_ajax_foh_fetch_orders() {
    nocache_headers();
    $valid_tok = tcb_foh_verify_request_auth();

    global $wpdb;
    $table_name       = $wpdb->prefix . 'tcb_transactions';
    $confirmed_lookup = tcb_get_confirmed_contact_sets();
    $rows             = $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 0 ORDER BY order_date DESC LIMIT 300", ARRAY_A);

    $orders = array();
    foreach ($rows as $row) {
        $schedule       = tcb_parse_pickup_schedule($row['preferred_date']);
        $cls            = tcb_classify_order_status($row['status'], $row['customer_email'], $row['customer_phone'], $confirmed_lookup);
        $display_status = $cls['is_resolved_pending'] ? 'Pending (Completed Later)' : $row['status'];
        $source         = !empty($row['order_source']) ? $row['order_source'] : 'Online';

        $orders[] = array(
            'id'                   => (int) $row['id'],
            'order_ref'            => $row['order_ref'],
            'order_source'         => $source,
            'is_pos'               => tcb_is_pos_order($source),
            'item_name'            => $row['item_name'],
            'customer_name'        => $row['customer_name'],
            'customer_email'       => $row['customer_email'],
            'customer_phone'       => $row['customer_phone'],
            'pickup_raw'           => $schedule['raw_date'],
            'pickup_date'          => $schedule['date'],
            'pickup_short_date'    => $schedule['short_date'],
            'pickup_time'          => $schedule['time'],
            'pickup_sort'          => $schedule['sort_key'],
            'sets'                 => (int) $row['sets'],
            'promo_code'           => $row['promo_code'],
            'discount_amount'      => number_format((float) $row['discount_amount'], 2),
            'discount_raw'         => (float) $row['discount_amount'],
            'amount'               => number_format((float) $row['amount'], 2),
            'ngenius_ref'          => $row['ngenius_ref'],
            'status'               => $display_status,
            'compact_status'       => tcb_format_compact_status($row['status'], $cls['is_resolved_pending']),
            'is_paid'              => $cls['is_paid'],
            'is_confirmed'         => $cls['is_confirmed'],
            'is_pending'           => $cls['is_pending'],
            'is_resolved_pending'  => $cls['is_resolved_pending'],
            'is_failed'            => $cls['is_failed'],
            'is_prepared'          => (int) $row['is_prepared'] === 1,
            'prepared_at_display'  => tcb_format_timestamp_display($row['prepared_at']),
            'is_picked_up'         => (int) $row['is_picked_up'] === 1,
            'picked_up_at_display' => tcb_format_timestamp_display($row['picked_up_at']),
            'notes'                => (string) $row['notes'],
            'order_date'           => date('M j · g:i A', strtotime($row['order_date'])),
            'order_sort'           => $row['order_date'],
        );
    }

    $late_cfg = tcb_get_late_access_config();

    wp_send_json_success(array(
        'token'               => $valid_tok,
        'write_nonce'         => wp_create_nonce('tcb_foh_write_action'),
        'show_channel_tiles'  => (get_option('tcb_enable_foh_channel_tiles', 'yes') === 'yes'),
        'fulfillment_enabled' => (get_option('tcb_enable_foh_fulfillment', 'no') === 'yes'),
        'late_access_enabled' => $late_cfg['active'],
        'late_access_url'     => $late_cfg['active'] ? $late_cfg['share_url'] : '',
        'orders'              => $orders,
        'synced'              => current_time('M j, Y · g:i A'),
    ));
}

add_action('wp_ajax_nopriv_tcb_foh_add_order', 'tcb_ajax_foh_add_order');
add_action('wp_ajax_tcb_foh_add_order', 'tcb_ajax_foh_add_order');

function tcb_ajax_foh_add_order() {
    nocache_headers();
    tcb_foh_verify_request_auth();

    $nonce = isset($_POST['write_nonce']) ? sanitize_text_field($_POST['write_nonce']) : '';
    if (empty($nonce) || !wp_verify_nonce($nonce, 'tcb_foh_write_action')) {
        wp_send_json_error('Session expired. Please click Refresh and try again.');
    }

    $result = tcb_insert_manual_order($_POST, 'Manual - FOH');
    if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
    }

    wp_send_json_success(array(
        'order_ref' => $result['order_ref'],
        'message'   => 'Counter order ' . $result['order_ref'] . ' added successfully.',
    ));
}

add_action('wp_ajax_nopriv_tcb_foh_toggle_fulfillment', 'tcb_ajax_foh_toggle_fulfillment');
add_action('wp_ajax_tcb_foh_toggle_fulfillment', 'tcb_ajax_foh_toggle_fulfillment');

function tcb_ajax_foh_toggle_fulfillment() {
    nocache_headers();
    tcb_foh_verify_request_auth();

    if (get_option('tcb_enable_foh_fulfillment', 'no') !== 'yes') {
        wp_send_json_error('Fulfillment tracking is currently disabled for the frontend portal.');
    }

    $nonce = isset($_POST['write_nonce']) ? sanitize_text_field($_POST['write_nonce']) : '';
    if (empty($nonce) || !wp_verify_nonce($nonce, 'tcb_foh_write_action')) {
        wp_send_json_error('Session expired. Please click Refresh and try again.');
    }

    $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
    $field    = isset($_POST['field']) ? sanitize_key($_POST['field']) : '';
    $state    = (isset($_POST['state']) && $_POST['state'] === '1') ? 1 : 0;

    $result = tcb_update_order_fulfillment($order_id, $field, $state);
    if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
    }

    wp_send_json_success($result);
}

add_shortcode('tcb_foh_orders', 'tcb_render_foh_portal');

function tcb_render_foh_portal() {
    $defaults = tcb_get_email_defaults();
    $logo_url = get_option('tcb_email_logo_url', $defaults['logo_url']);

    ob_start();
    ?>
    <style>
      .tcb-foh { --g:#176b3b; --g2:#0d4d2b; --a:#76c84b; --bg:#edf7df; --amber:#b45309; --amber-bg:#fffbeb; --ink:#272329; --mut:#5d655d; --line:rgba(39,35,41,.14); font-family:Inter,system-ui,-apple-system,sans-serif; color:var(--ink); max-width:1200px; margin:20px auto; padding:0 12px; }
      .tcb-foh * { box-sizing:border-box; }
      .tcb-foh-card { background:#fff; border:1px solid var(--line); border-radius:20px; padding:26px 24px; box-shadow:0 18px 48px rgba(23,107,59,.10); }
      .tcb-foh-lock { max-width:420px; margin:30px auto; text-align:center; }
      .tcb-foh-lock img { width:160px; max-width:100%; height:auto; margin:0 auto 18px; display:block; }
      .tcb-foh-lock h2 { margin:0 0 8px; font-size:24px; color:var(--g); }
      .tcb-foh-lock p { margin:0 0 22px; color:var(--mut); font-size:14px; }
      .tcb-foh-pin-input { width:100%; padding:14px 16px; border:2px solid var(--line); border-radius:12px; font-size:20px; font-weight:700; text-align:center; letter-spacing:.25em; margin-bottom:14px; }
      .tcb-foh-pin-input:focus { border-color:var(--g); outline:none; }

      /* Scoped High-Specificity Buttons */
      #tcb-foh-root button.tcb-foh-btn,
      #tcb-foh-root a.tcb-foh-btn {
        display:inline-flex !important;
        align-items:center !important;
        justify-content:center !important;
        min-height:40px !important;
        padding:9px 16px !important;
        border-radius:999px !important;
        border:1px solid transparent !important;
        font-size:13px !important;
        font-weight:700 !important;
        letter-spacing:.01em !important;
        text-transform:none !important;
        cursor:pointer !important;
        transition:background-color .16s ease, border-color .16s ease, color .16s ease, transform .16s ease !important;
        text-decoration:none !important;
        box-shadow:none !important;
        line-height:1.2 !important;
      }
      #tcb-foh-root button.tcb-foh-btn--primary { background:#176b3b !important; color:#ffffff !important; width:100% !important; font-size:14px !important; min-height:46px !important; }
      #tcb-foh-root button.tcb-foh-btn--primary:hover,
      #tcb-foh-root button.tcb-foh-btn--primary:focus-visible { background:#0d4d2b !important; color:#ffffff !important; }

      #tcb-foh-root button.tcb-foh-btn--accent { background:#176b3b !important; color:#ffffff !important; }
      #tcb-foh-root button.tcb-foh-btn--accent:hover,
      #tcb-foh-root button.tcb-foh-btn--accent:focus-visible { background:#0d4d2b !important; color:#ffffff !important; }

      #tcb-foh-root button.tcb-foh-btn--ghost { background:#ffffff !important; color:#272329 !important; border-color:rgba(39,35,41,.22) !important; }
      #tcb-foh-root button.tcb-foh-btn--ghost:hover,
      #tcb-foh-root button.tcb-foh-btn--ghost:focus-visible { background:#f3f9ec !important; border-color:#176b3b !important; color:#176b3b !important; }

      .tcb-foh-err { color:#b32d2e; font-size:13px; font-weight:700; margin-top:12px; min-height:20px; }
      .tcb-foh-toast { display:none; margin-bottom:14px; padding:11px 15px; border-radius:12px; background:#e6f6ea; border:1px solid #a7ddb5; color:#176b3b; font-size:13px; font-weight:700; }

      .tcb-foh-top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:14px; padding-bottom:16px; border-bottom:1px solid var(--line); margin-bottom:18px; }
      .tcb-foh-brand { display:flex; align-items:center; gap:12px; }
      .tcb-foh-brand img { width:108px; height:auto; display:block; }
      .tcb-foh-brand h2 { margin:0; font-size:21px; color:var(--g); line-height:1.15; }
      .tcb-foh-brand small { display:block; color:var(--mut); font-size:12px; margin-top:2px; }
      .tcb-foh-top-actions { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }

      /* Adaptive Summary Tile Grid (2, 4, or 6 tiles) */
      .tcb-foh-stats { display:grid; gap:12px; margin-bottom:16px; }
      .tcb-foh-stats--2 { grid-template-columns:repeat(2, minmax(0, 1fr)); }
      .tcb-foh-stats--4 { grid-template-columns:repeat(4, minmax(0, 1fr)); }
      .tcb-foh-stats--6 { grid-template-columns:repeat(3, minmax(0, 1fr)); }

      #tcb-foh-root button.tcb-foh-stat {
        display:flex !important;
        flex-direction:column !important;
        align-items:flex-start !important;
        justify-content:center !important;
        text-align:left !important;
        width:100% !important;
        padding:14px 16px !important;
        border-radius:14px !important;
        background:#edf7df !important;
        border:2px solid #cbe3b8 !important;
        color:#272329 !important;
        font-family:inherit !important;
        font-weight:normal !important;
        text-transform:none !important;
        letter-spacing:normal !important;
        line-height:1.28 !important;
        box-shadow:none !important;
        outline:none !important;
        cursor:pointer !important;
        transition:background-color .16s ease, border-color .16s ease, box-shadow .16s ease, transform .16s ease !important;
      }
      #tcb-foh-root button.tcb-foh-stat:hover,
      #tcb-foh-root button.tcb-foh-stat:focus-visible {
        background:#e1f2cc !important;
        border-color:#176b3b !important;
        color:#272329 !important;
        transform:translateY(-2px) !important;
        box-shadow:0 8px 18px rgba(23,107,59,.10) !important;
      }
      #tcb-foh-root button.tcb-foh-stat.is-active {
        background:#e5f5d3 !important;
        border-color:#176b3b !important;
        box-shadow:0 0 0 3px rgba(23,107,59,.16) !important;
      }

      /* Tile Color Variants */
      #tcb-foh-root button.tcb-foh-stat--amber { background:#fffbeb !important; border-color:#f3d285 !important; }
      #tcb-foh-root button.tcb-foh-stat--amber:hover,
      #tcb-foh-root button.tcb-foh-stat--amber:focus-visible,
      #tcb-foh-root button.tcb-foh-stat--amber.is-active { background:#fef3c7 !important; border-color:#b45309 !important; }
      #tcb-foh-root button.tcb-foh-stat--amber.is-active { box-shadow:0 0 0 3px rgba(180,83,9,.18) !important; }

      #tcb-foh-root button.tcb-foh-stat--teal { background:#f0fdfa !important; border-color:#99f6e4 !important; }
      #tcb-foh-root button.tcb-foh-stat--teal:hover,
      #tcb-foh-root button.tcb-foh-stat--teal:focus-visible,
      #tcb-foh-root button.tcb-foh-stat--teal.is-active { background:#ccfbf1 !important; border-color:#0f766e !important; }
      #tcb-foh-root button.tcb-foh-stat--teal.is-active { box-shadow:0 0 0 3px rgba(15,118,110,.16) !important; }

      #tcb-foh-root button.tcb-foh-stat--blue { background:#f0f9ff !important; border-color:#bae6fd !important; }
      #tcb-foh-root button.tcb-foh-stat--blue:hover,
      #tcb-foh-root button.tcb-foh-stat--blue:focus-visible,
      #tcb-foh-root button.tcb-foh-stat--blue.is-active { background:#e0f2fe !important; border-color:#0369a1 !important; }
      #tcb-foh-root button.tcb-foh-stat--blue.is-active { box-shadow:0 0 0 3px rgba(3,105,161,.16) !important; }

      #tcb-foh-root button.tcb-foh-stat--indigo { background:#eef2ff !important; border-color:#c7d2fe !important; }
      #tcb-foh-root button.tcb-foh-stat--indigo:hover,
      #tcb-foh-root button.tcb-foh-stat--indigo:focus-visible,
      #tcb-foh-root button.tcb-foh-stat--indigo.is-active { background:#e0e7ff !important; border-color:#4338ca !important; }
      #tcb-foh-root button.tcb-foh-stat--indigo.is-active { box-shadow:0 0 0 3px rgba(67,56,202,.16) !important; }
      /* Option A Optimized Desktop Table (Theme-Isolated, Zero Vertical Gridlines, Uniform Row Heights) */
      .tcb-foh-table-wrap { overflow-x:auto; border:1px solid var(--line); border-radius:14px; background:#fff; }
      #tcb-foh-root table.tcb-foh-table { width:100% !important; table-layout:fixed !important; border-collapse:collapse !important; border:0 !important; margin:0 !important; font-size:13.5px !important; line-height:1.35 !important; min-width:940px; }
      #tcb-foh-root table.tcb-foh-table thead th {
        position:sticky; top:0; z-index:2;
        background:#f7faf4 !important;
        color:#176b3b !important;
        text-align:left !important;
        font-size:11px !important;
        font-weight:800 !important;
        text-transform:uppercase !important;
        letter-spacing:.06em !important;
        padding:11px 14px !important;
        border:0 !important;
        border-bottom:1px solid rgba(39,35,41,.14) !important;
        white-space:nowrap !important;
      }
      /* Balanced 6-column widths (Fulfillment hidden) */
      #tcb-foh-root table.tcb-foh-table th.tcb-col-pickup   { width:13%; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-order    { width:22%; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-customer { width:34%; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-qty      { width:6%; text-align:center !important; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-total    { width:12%; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-fulfill  { width:10%; }
      #tcb-foh-root table.tcb-foh-table th.tcb-col-status   { width:13%; }
      /* Balanced 7-column widths (Fulfillment visible) */
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-pickup   { width:12%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-order    { width:20%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-customer { width:29%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-qty      { width:6%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-total    { width:11%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-fulfill  { width:10%; }
      #tcb-foh-root table.tcb-foh-table.tcb-foh-table--has-fulfill th.tcb-col-status   { width:12%; }

      #tcb-foh-root table.tcb-foh-table tbody tr.tcb-foh-row { cursor:pointer; height:84px !important; transition:background-color .12s ease; }
      #tcb-foh-root table.tcb-foh-table tbody td {
        padding:10px 14px !important;
        border:0 !important;
        border-bottom:1px solid #edf1ea !important;
        vertical-align:middle !important;
        line-height:1.35 !important;
        color:#272329 !important;
        background:transparent !important;
        overflow:hidden !important;
      }
      #tcb-foh-root table.tcb-foh-table tbody tr:last-child td { border-bottom:0 !important; }
      #tcb-foh-root table.tcb-foh-table tbody tr.tcb-foh-row:hover td { background:#f5faf0 !important; }

      .tcb-t-nowrap { white-space:nowrap !important; }
      .tcb-t-tabular { font-variant-numeric:tabular-nums !important; }
      .tcb-t-pickup-date { display:block; color:#176b3b; font-weight:800; font-size:14px; white-space:nowrap; }
      .tcb-t-pickup-time { display:inline-block; margin-top:3px; padding:2px 8px; border-radius:6px; background:#f2f6ef; color:#272329; font-weight:700; font-size:12px; white-space:nowrap; }
      .tcb-t-ref-line { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
      .tcb-t-ref { font-weight:800; color:#272329; font-size:13.5px; white-space:nowrap; }
      .tcb-t-item { display:block; color:#5d655d; font-size:12.5px; margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
      .tcb-t-placed { display:block; color:#8b928b; font-size:11.5px; margin-top:2px; white-space:nowrap; }
      .tcb-t-guest { font-weight:800; color:#272329; font-size:14px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
      .tcb-t-contact { display:flex; flex-wrap:nowrap; align-items:center; gap:8px; margin-top:3px; font-size:12.5px; overflow:hidden; }
      .tcb-t-email { color:#5d655d; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; min-width:0; }
      #tcb-foh-root table.tcb-foh-table .tcb-note-box { margin-top:4px; padding:3px 8px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:100%; }
      .tcb-t-qty { display:inline-flex; align-items:center; justify-content:center; min-width:28px; height:26px; padding:0 8px; border-radius:999px; background:#edf7df; color:#176b3b; font-weight:800; font-size:13px; }
      .tcb-t-price { font-weight:800; color:#272329; font-size:14px; white-space:nowrap; font-variant-numeric:tabular-nums; }
      .tcb-t-status-wrap { display:flex; align-items:center; justify-content:space-between; gap:8px; white-space:nowrap; }
      .tcb-t-chev { color:#9ca3af; font-size:16px; font-weight:700; line-height:1; }

      .tcb-foh-fulfill-stack { display:flex; flex-direction:column; gap:5px; }
      .tcb-foh-fulfill-lbl { display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:700; color:#272329; cursor:pointer; white-space:nowrap; user-select:none; }
      .tcb-foh-fulfill-lbl input { margin:0; width:15px; height:15px; accent-color:#176b3b; cursor:pointer; }
      .tcb-foh-fulfill-lbl.is-done { color:#176b3b; }

      /* Mobile Card List (Hidden on Desktop) */
      .tcb-foh-mobile-list { display:none; flex-direction:column; gap:12px; }
      .tcb-mcard { border:1px solid var(--line); border-radius:16px; padding:15px; background:#fff; box-shadow:0 4px 14px rgba(23,107,59,.05); cursor:pointer; transition:border-color .15s ease; }
      .tcb-mcard:active { border-color:var(--g); background:#fafdf7; }
      .tcb-mcard-top { display:flex; justify-content:space-between; align-items:flex-start; gap:8px; padding-bottom:10px; border-bottom:1px solid #eef2ec; margin-bottom:10px; }
      .tcb-mcard-pickup strong { display:block; font-size:15px; color:var(--g); line-height:1.2; }
      .tcb-mcard-pickup span { display:inline-block; font-size:12px; font-weight:700; color:var(--ink); background:#f2f6ef; padding:2px 8px; border-radius:6px; margin-top:4px; }
      .tcb-mcard-right { text-align:right; }
      .tcb-mcard-qty { display:inline-block; background:var(--bg); color:var(--g); font-size:12px; font-weight:800; padding:3px 9px; border-radius:999px; margin-bottom:4px; }
      .tcb-mcard-guest { font-size:16px; font-weight:800; color:var(--ink); margin-bottom:2px; }
      .tcb-mcard-sub { font-size:12px; color:var(--mut); margin-bottom:10px; }
      .tcb-mcard-actions { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
      .tcb-mcard-pill-btn { display:inline-flex; align-items:center; justify-content:center; min-height:36px; padding:6px 12px; border-radius:999px; font-size:12px; font-weight:700; text-decoration:none; }
      .tcb-mcard-pill-btn--call { background:#f8fafc; border:1px solid var(--line); color:var(--ink); }
      .tcb-mcard-pill-btn--wa { background:var(--g); color:#fff; }
      .tcb-mcard-fulfill { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
      .tcb-mcard-check-pill { display:inline-flex; align-items:center; gap:7px; padding:7px 12px; border-radius:999px; border:1px solid var(--line); background:#f8fafc; font-size:12.5px; font-weight:700; color:#272329; cursor:pointer; }
      .tcb-mcard-check-pill.is-done { background:#e6f6ea; border-color:#86efac; color:#176b3b; }
      .tcb-mcard-check-pill input { margin:0; width:16px; height:16px; accent-color:#176b3b; }
      .tcb-mcard-foot { display:flex; justify-content:space-between; align-items:center; padding-top:10px; border-top:1px solid #eef2ec; font-size:13px; }
      .tcb-mcard-tap { font-size:12px; font-weight:700; color:var(--g); }

      /* Crisp Single-Line Badges */
      #tcb-foh-root .tcb-badge {
        display:inline-flex !important;
        align-items:center !important;
        padding:4px 10px !important;
        border-radius:999px !important;
        font-size:11.5px !important;
        font-weight:800 !important;
        line-height:1.2 !important;
        white-space:nowrap !important;
        letter-spacing:.01em !important;
      }
      .tcb-badge--paid { background:#e6f6ea; color:#176b3b; }
      .tcb-badge--confirmed { background:#e0f2fe; color:#0369a1; }
      .tcb-badge--pending { background:#fef3c7; color:#92400e; }
      .tcb-badge--muted { background:#f1f5f9; color:#475569; }
      .tcb-badge--failed { background:#fee2e2; color:#991b1b; }
      .tcb-source-tag { display:inline-block; margin-left:5px; padding:2px 6px; border-radius:5px; background:#e0f2fe; color:#0369a1; font-size:10px; font-weight:800; vertical-align:middle; }
      .tcb-note-box { margin-top:6px; padding:6px 9px; background:#fffbeb; border-left:3px solid #d97706; border-radius:6px; font-size:12px; color:#78350f; line-height:1.35; }
      .tcb-foh-empty { text-align:center; padding:32px 16px; color:var(--mut); }

      /* Shared Modals */
      .tcb-foh-modal-bg { display:none; position:fixed; inset:0; z-index:99999; background:rgba(15,23,18,.6); padding:16px; overflow-y:auto; align-items:center; justify-content:center; }
      .tcb-foh-modal-bg.is-open { display:flex; }
      .tcb-foh-modal { background:#fff; border-radius:20px; width:100%; max-width:640px; max-height:92vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 24px 64px rgba(0,0,0,.25); margin:auto; }
      .tcb-foh-modal-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:18px 22px 14px; border-bottom:1px solid var(--line); flex-shrink:0; }
      .tcb-foh-modal-head h3 { margin:0; font-size:20px; color:var(--g); }
      .tcb-foh-modal-body { padding:18px 22px; overflow-y:auto; -webkit-overflow-scrolling:touch; }
      .tcb-foh-modal-foot { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px; padding:14px 22px; background:#f8fafc; border-top:1px solid var(--line); flex-shrink:0; }
      .tcb-foh-modal-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
      .tcb-foh-modal-full { grid-column:1 / -1; }
      .tcb-foh-label { display:block; font-size:12px; font-weight:800; margin-bottom:5px; color:var(--ink); }

      /* Detail Card Internals */
      .tcb-d-spot { display:grid; grid-template-columns:1fr 1fr .75fr; gap:10px; background:var(--bg); border:1px solid #c6e4a8; border-radius:14px; padding:14px 16px; margin-bottom:16px; }
      .tcb-d-spot span { display:block; font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:var(--g); }
      .tcb-d-spot strong { display:block; font-size:15px; color:var(--ink); margin-top:2px; }
      .tcb-d-fulfill { display:grid; grid-template-columns:1fr 1fr; gap:10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:12px 14px; margin-bottom:16px; }
      .tcb-d-fulfill label { display:flex; align-items:center; gap:8px; font-size:13.5px; font-weight:700; color:#272329; cursor:pointer; }
      .tcb-d-fulfill input { width:17px; height:17px; accent-color:#176b3b; margin:0; }
      .tcb-d-fulfill small { display:block; margin:3px 0 0 25px; font-size:11.5px; color:#5d655d; }
      .tcb-d-sec { margin-bottom:16px; }
      .tcb-d-sec h4 { margin:0 0 8px; font-size:11px; text-transform:uppercase; letter-spacing:.07em; color:var(--mut); }
      .tcb-d-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px 16px; }
      .tcb-d-grid div span { display:block; font-size:11px; color:var(--mut); }
      .tcb-d-grid div strong { display:block; font-size:14px; color:var(--ink); word-break:break-word; }
      .tcb-d-notes { padding:11px 14px; background:#fffbeb; border-left:4px solid #d97706; border-radius:8px; font-size:13px; color:#78350f; white-space:pre-wrap; }

      /* Tablet */
      @media(max-width:980px) {
        .tcb-foh-stats--4, .tcb-foh-stats--6 { grid-template-columns:repeat(2, minmax(0, 1fr)); }
        .tcb-foh-controls { grid-template-columns:1fr 1fr; }
      }

      /* Mobile Breakpoint */
      @media(max-width:760px) {
        .tcb-foh { margin:10px auto; padding:0 8px; }
        .tcb-foh-card { padding:16px 14px; border-radius:16px; }
        .tcb-foh-brand img { width:84px; }
        .tcb-foh-brand h2 { font-size:18px; }
        .tcb-foh-top-actions { width:100%; display:grid; grid-template-columns:1fr 1fr; gap:8px; }
        #tcb-foh-open-add { grid-column:1 / -1; }
        .tcb-foh-stats--2, .tcb-foh-stats--4, .tcb-foh-stats--6 { grid-template-columns:repeat(2, minmax(0, 1fr)); gap:10px; }
        #tcb-foh-root button.tcb-foh-stat { padding:12px 13px !important; }
        #tcb-foh-root button.tcb-foh-stat .tcb-foh-stat__val { font-size:22px !important; }
        #tcb-foh-root button.tcb-foh-stat .tcb-foh-stat__sub { font-size:11px !important; }
        .tcb-foh-controls { grid-template-columns:1fr; gap:8px; }
        .tcb-foh-field, .tcb-foh-pin-input { font-size:16px; }
        .tcb-foh-table-wrap { display:none; }
        .tcb-foh-mobile-list { display:flex; }
        .tcb-foh-modal-bg { padding:8px; align-items:flex-end; }
        .tcb-foh-modal { border-radius:18px 18px 14px 14px; max-height:94vh; }
        .tcb-foh-modal-head, .tcb-foh-modal-body, .tcb-foh-modal-foot { padding-left:16px; padding-right:16px; }
        .tcb-foh-modal-grid, .tcb-d-spot, .tcb-d-grid, .tcb-d-fulfill { grid-template-columns:1fr; }
      }

      /* Print Styles: List vs. Single Ticket */
      @media print {
        .tcb-foh-top-actions, .tcb-foh-controls, .tcb-foh-toast, .tcb-foh-mobile-list, .tcb-foh-meta-row { display:none !important; }
        .tcb-foh-table-wrap { display:block !important; overflow:visible !important; }
        .tcb-foh-card { border:0; box-shadow:none; padding:0; }
        .tcb-foh-modal-bg { display:none !important; }

        body.tcb-printing-ticket * { visibility:hidden !important; }
        body.tcb-printing-ticket #tcb-foh-detail-modal,
        body.tcb-printing-ticket #tcb-foh-detail-modal * { visibility:visible !important; }
        body.tcb-printing-ticket #tcb-foh-detail-modal { display:block !important; position:fixed; inset:0; background:#fff !important; padding:0 !important; }
        body.tcb-printing-ticket #tcb-foh-detail-modal .tcb-foh-modal { box-shadow:none !important; border:1px solid #ccc; max-width:100% !important; max-height:none !important; }
        body.tcb-printing-ticket #tcb-foh-detail-modal .tcb-foh-modal-body { overflow:visible !important; }
        body.tcb-printing-ticket #tcb-foh-detail-modal .tcb-foh-modal-foot,
        body.tcb-printing-ticket #tcb-foh-close-detail,
        body.tcb-printing-ticket .tcb-mcard-actions { display:none !important; }
      }
    </style>

    <div class="tcb-foh" id="tcb-foh-root">
      <!-- PIN Lock View -->
      <div class="tcb-foh-card tcb-foh-lock" id="tcb-foh-lock">
        <?php if (!empty($logo_url)) : ?>
          <img src="<?php echo esc_url($logo_url); ?>" alt="The Cycle Bistro">
        <?php endif; ?>
        <h2>FOH Orders Portal</h2>
        <p>Enter the staff PIN code to view active catering reservations and log counter bookings.</p>
        <form id="tcb-foh-pin-form">
          <input type="password" inputmode="numeric" id="tcb-foh-pin-input" class="tcb-foh-pin-input" placeholder="••••" autocomplete="off" required>
          <button type="submit" class="tcb-foh-btn tcb-foh-btn--primary" id="tcb-foh-unlock-btn">Unlock Orders</button>
          <div class="tcb-foh-err" id="tcb-foh-err" role="alert"></div>
        </form>
      </div>

      <!-- Unlocked Dashboard View -->
      <div class="tcb-foh-card" id="tcb-foh-app" style="display:none;">
        <div class="tcb-foh-top">
          <div class="tcb-foh-brand">
            <?php if (!empty($logo_url)) : ?>
              <img src="<?php echo esc_url($logo_url); ?>" alt="The Cycle Bistro">
            <?php endif; ?>
            <div>
              <h2>FOH Pickup Schedule</h2>
              <small id="tcb-foh-synced">Live Orders</small>
            </div>
          </div>
          <div class="tcb-foh-top-actions">
            <button type="button" class="tcb-foh-btn tcb-foh-btn--accent" id="tcb-foh-open-add">+ Add Counter Order</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-copy-link" style="display:none !important;">Copy Customer Link</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-refresh">Refresh</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" onclick="window.print()">Print List</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-logout">Lock</button>
          </div>
        </div>

        <div class="tcb-foh-toast" id="tcb-foh-toast" role="status"></div>

        <!-- Dynamic Summary Tiles (Controlled by WordPress Settings) -->
        <div class="tcb-foh-stats tcb-foh-stats--4" id="tcb-foh-stats">
          <button type="button" class="tcb-foh-stat is-active" id="tcb-tile-confirmed" data-filter="confirmed">
            <span class="tcb-foh-stat__label">Confirmed Orders</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-confirmed">0</strong>
            <small class="tcb-foh-stat__sub" id="tcb-stat-confirmed-sub">0 total sets</small>
          </button>
          <button type="button" class="tcb-foh-stat tcb-foh-stat--amber" id="tcb-tile-pending" data-filter="pending">
            <span class="tcb-foh-stat__label">Pending Orders</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-pending">0</strong>
            <small class="tcb-foh-stat__sub">No confirmed order yet</small>
          </button>
          <button type="button" class="tcb-foh-stat tcb-foh-stat--teal" id="tcb-tile-online" data-filter="online">
            <span class="tcb-foh-stat__label">Online Orders</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-online">0</strong>
            <small class="tcb-foh-stat__sub" id="tcb-stat-online-sub">0 sets · Website</small>
          </button>
          <button type="button" class="tcb-foh-stat tcb-foh-stat--blue" id="tcb-tile-pos" data-filter="pos">
            <span class="tcb-foh-stat__label">POS Orders</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-pos">0</strong>
            <small class="tcb-foh-stat__sub" id="tcb-stat-pos-sub">0 sets · Counter</small>
          </button>
          <button type="button" class="tcb-foh-stat tcb-foh-stat--indigo" id="tcb-tile-prepared" data-filter="prepared" style="display:none !important;">
            <span class="tcb-foh-stat__label">Prepared</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-prepared">0</strong>
            <small class="tcb-foh-stat__sub" id="tcb-stat-prepared-sub">0 / 0 sets prepared</small>
          </button>
          <button type="button" class="tcb-foh-stat tcb-foh-stat--emerald" id="tcb-tile-pickedup" data-filter="picked_up" style="display:none !important;">
            <span class="tcb-foh-stat__label">Picked Up</span>
            <strong class="tcb-foh-stat__val" id="tcb-stat-pickedup">0</strong>
            <small class="tcb-foh-stat__sub" id="tcb-stat-pickedup-sub">0 / 0 sets picked up</small>
          </button>
        </div>

        <div class="tcb-foh-controls">
          <input type="search" id="tcb-foh-search" class="tcb-foh-field" placeholder="Search name, phone, order ref, or notes...">
          <select id="tcb-foh-date-filter" class="tcb-foh-field">
            <option value="">All Pickup Dates</option>
          </select>
          <select id="tcb-foh-status-filter" class="tcb-foh-field">
            <option value="confirmed">Paid / Confirmed Only</option>
            <option value="pending">Pending Only (Unresolved)</option>
            <option value="online">Online Orders Only</option>
            <option value="pos">POS Orders Only</option>
            <option value="prepared">Prepared Only</option>
            <option value="not_prepared">Not Yet Prepared</option>
            <option value="picked_up">Picked Up Only</option>
            <option value="failed">Failed / Declined Only</option>
            <option value="all">All Statuses</option>
          </select>
          <select id="tcb-foh-sort" class="tcb-foh-field">
            <option value="placed" selected>Sort: Newest Placed</option>
            <option value="pickup">Sort: Pickup Time</option>
          </select>
        </div>

        <div class="tcb-foh-meta-row">
          <span id="tcb-foh-showing-count">Showing 0 orders</span>
          <span>Tap any order to open details card</span>
        </div>

        <!-- Option A Optimized Desktop Table View -->
        <div class="tcb-foh-table-wrap">
          <table class="tcb-foh-table" id="tcb-foh-table">
            <thead>
              <tr>
                <th class="tcb-col-pickup">Pickup</th>
                <th class="tcb-col-order">Order &amp; Item</th>
                <th class="tcb-col-customer">Customer &amp; Contact</th>
                <th class="tcb-col-qty">Qty</th>
                <th class="tcb-col-total">Total</th>
                <th class="tcb-col-fulfill" id="tcb-foh-th-fulfill" style="display:none;">Fulfillment</th>
                <th class="tcb-col-status">Status</th>
              </tr>
            </thead>
            <tbody id="tcb-foh-tbody"></tbody>
          </table>
        </div>

        <!-- Mobile Card List View -->
        <div class="tcb-foh-mobile-list" id="tcb-foh-mobile-list"></div>
      </div>

      <!-- Modal 1: Order Details Card -->
      <div class="tcb-foh-modal-bg" id="tcb-foh-detail-modal" aria-hidden="true">
        <div class="tcb-foh-modal" role="dialog" aria-modal="true" aria-labelledby="tcb-foh-detail-title">
          <div class="tcb-foh-modal-head">
            <div>
              <h3 id="tcb-foh-detail-title">Order Details</h3>
              <div id="tcb-foh-detail-badges" style="display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-top:6px;"></div>
            </div>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-close-detail">Close</button>
          </div>
          <div class="tcb-foh-modal-body" id="tcb-foh-detail-body"></div>
          <div class="tcb-foh-modal-foot">
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
              <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-copy-detail">Copy Details</button>
              <button type="button" class="tcb-foh-btn tcb-foh-btn--accent" id="tcb-foh-print-ticket">Print Order Ticket</button>
            </div>
            <span id="tcb-foh-copy-msg" style="font-size:12px; font-weight:700; color:var(--g);"></span>
          </div>
        </div>
      </div>

      <!-- Modal 2: Add Over-the-Counter Order -->
      <div class="tcb-foh-modal-bg" id="tcb-foh-modal" aria-hidden="true">
        <div class="tcb-foh-modal" role="dialog" aria-modal="true" aria-labelledby="tcb-foh-modal-title">
          <div class="tcb-foh-modal-head">
            <h3 id="tcb-foh-modal-title">Add Over-the-Counter Order</h3>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-close-add">Close</button>
          </div>
          <div class="tcb-foh-modal-body">
            <form id="tcb-foh-add-form">
              <div class="tcb-foh-modal-grid">
                <div>
                  <label class="tcb-foh-label" for="tcb-f-name">Customer Name *</label>
                  <input type="text" id="tcb-f-name" name="customer_name" class="tcb-foh-field" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-phone">Mobile / WhatsApp *</label>
                  <input type="tel" id="tcb-f-phone" name="customer_phone" class="tcb-foh-field" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-email">Email (Optional)</label>
                  <input type="email" id="tcb-f-email" name="customer_email" class="tcb-foh-field" placeholder="guest@example.com">
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-item">Item Name *</label>
                  <input type="text" id="tcb-f-item" name="item_name" class="tcb-foh-field" value="Turkey Takeaway 2026" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-sets">Quantity (Sets) *</label>
                  <input type="number" id="tcb-f-sets" name="sets" class="tcb-foh-field" value="1" min="1" max="50" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-amount">Final Amount (AED) *</label>
                  <input type="number" id="tcb-f-amount" name="amount" class="tcb-foh-field" value="600.00" min="0" step="0.01" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-date">Pickup Date *</label>
                  <input type="date" id="tcb-f-date" name="pickup_date" class="tcb-foh-field" value="2026-12-24" required>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-time">Pickup Time *</label>
                  <select id="tcb-f-time" name="pickup_time" class="tcb-foh-field" required></select>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-status">Payment Status *</label>
                  <select id="tcb-f-status" name="status" class="tcb-foh-field" required>
                    <?php foreach (tcb_get_manual_status_options() as $opt) : ?>
                      <option value="<?php echo esc_attr($opt); ?>"><?php echo esc_html($opt); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-ref">POS Receipt / Ref (Optional)</label>
                  <input type="text" id="tcb-f-ref" name="pos_ref" class="tcb-foh-field" placeholder="e.g., POS-1042">
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-staff">Staff Name / Initials</label>
                  <input type="text" id="tcb-f-staff" name="staff_name" class="tcb-foh-field" placeholder="Logged by">
                </div>
                <div>
                  <label class="tcb-foh-label" for="tcb-f-notes">Allergies / Notes</label>
                  <input type="text" id="tcb-f-notes" name="notes" class="tcb-foh-field" placeholder="Special requests">
                </div>
                <div class="tcb-foh-modal-full" style="margin-top:4px;">
                  <label style="font-size:13px; font-weight:700; display:flex; align-items:center; gap:8px; cursor:pointer;">
                    <input type="checkbox" id="tcb-f-email-toggle" name="send_email" value="yes">
                    Send confirmation email now (Team + Customer if email entered)
                  </label>
                </div>
              </div>
              <div class="tcb-foh-err" id="tcb-foh-add-err" role="alert"></div>
              <div style="display:flex; flex-wrap:wrap; justify-content:flex-end; gap:10px; margin-top:16px;">
                <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-cancel-add">Cancel</button>
                <button type="submit" class="tcb-foh-btn tcb-foh-btn--accent" id="tcb-foh-save-btn">Save Counter Order</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>

    <script>
    (function(){
      'use strict';
      var ajaxUrl    = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
      var storageKey = 'tcb_foh_token_v1';

      var lockBox    = document.getElementById('tcb-foh-lock');
      var appBox     = document.getElementById('tcb-foh-app');
      var pinForm    = document.getElementById('tcb-foh-pin-form');
      var pinInput   = document.getElementById('tcb-foh-pin-input');
      var unlockBtn  = document.getElementById('tcb-foh-unlock-btn');
      var copyLinkBtn= document.getElementById('tcb-foh-copy-link');
      var errEl      = document.getElementById('tcb-foh-err');
      var toastEl    = document.getElementById('tcb-foh-toast');

      var statsWrap  = document.getElementById('tcb-foh-stats');
      var fohTable   = document.getElementById('tcb-foh-table');
      var tbody      = document.getElementById('tcb-foh-tbody');
      var thFulfill  = document.getElementById('tcb-foh-th-fulfill');
      var mobileList = document.getElementById('tcb-foh-mobile-list');
      var searchEl   = document.getElementById('tcb-foh-search');
      var dateEl     = document.getElementById('tcb-foh-date-filter');
      var statusEl   = document.getElementById('tcb-foh-status-filter');
      var sortEl     = document.getElementById('tcb-foh-sort');
      var syncedEl   = document.getElementById('tcb-foh-synced');
      var showingEl  = document.getElementById('tcb-foh-showing-count');

      // Tiles
      var tileConf   = document.getElementById('tcb-tile-confirmed');
      var tilePend   = document.getElementById('tcb-tile-pending');
      var tileOnline = document.getElementById('tcb-tile-online');
      var tilePos    = document.getElementById('tcb-tile-pos');
      var tilePrep   = document.getElementById('tcb-tile-prepared');
      var tilePick   = document.getElementById('tcb-tile-pickedup');

      var statConf     = document.getElementById('tcb-stat-confirmed');
      var statConfSub  = document.getElementById('tcb-stat-confirmed-sub');
      var statPend     = document.getElementById('tcb-stat-pending');
      var statOnline   = document.getElementById('tcb-stat-online');
      var statOnlineSub= document.getElementById('tcb-stat-online-sub');
      var statPos      = document.getElementById('tcb-stat-pos');
      var statPosSub   = document.getElementById('tcb-stat-pos-sub');
      var statPrep     = document.getElementById('tcb-stat-prepared');
      var statPrepSub  = document.getElementById('tcb-stat-prepared-sub');
      var statPick     = document.getElementById('tcb-stat-pickedup');
      var statPickSub  = document.getElementById('tcb-stat-pickedup-sub');

      // Add Order Modal
      var modalEl     = document.getElementById('tcb-foh-modal');
      var openAddBtn  = document.getElementById('tcb-foh-open-add');
      var closeAddBtn = document.getElementById('tcb-foh-close-add');
      var cancelBtn   = document.getElementById('tcb-foh-cancel-add');
      var addForm     = document.getElementById('tcb-foh-add-form');
      var saveBtn     = document.getElementById('tcb-foh-save-btn');
      var addErrEl    = document.getElementById('tcb-foh-add-err');
      var fSets       = document.getElementById('tcb-f-sets');
      var fAmount     = document.getElementById('tcb-f-amount');
      var fDate       = document.getElementById('tcb-f-date');
      var fTime       = document.getElementById('tcb-f-time');

      // Detail Card Modal
      var detailModal  = document.getElementById('tcb-foh-detail-modal');
      var detailTitle  = document.getElementById('tcb-foh-detail-title');
      var detailBadges = document.getElementById('tcb-foh-detail-badges');
      var detailBody   = document.getElementById('tcb-foh-detail-body');
      var detailClose  = document.getElementById('tcb-foh-close-detail');
      var detailCopy   = document.getElementById('tcb-foh-copy-detail');
      var detailPrint  = document.getElementById('tcb-foh-print-ticket');
      var detailMsg    = document.getElementById('tcb-foh-copy-msg');

      var allOrders          = [];
      var ordersByRef        = {};
      var ordersById         = {};
      var activeDetail       = null;
      var writeNonce         = '';
      var showChannelTiles   = true;
      var fulfillmentEnabled = false;
      var lateAccessUrl      = '';
      var fAmtEdited         = false;

      function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function(m) {
          return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
        });
      }

      function formatWaPhone(phone) {
        var d = String(phone || '').replace(/\D/g, '');
        if (!d) return '';
        if (d.indexOf('00') === 0) { d = d.slice(2); }
        else if (d.length === 10 && d.charAt(0) === '0') { d = '971' + d.slice(1); }
        return d.length >= 7 ? d : '';
      }

      function badgeClassFor(o) {
        if (o.is_paid) return 'tcb-badge--paid';
        if (o.is_confirmed) return 'tcb-badge--confirmed';
        if (o.is_resolved_pending) return 'tcb-badge--muted';
        if (o.is_pending) return 'tcb-badge--pending';
        return 'tcb-badge--failed';
      }

      function showToast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.style.display = 'block';
        setTimeout(function(){ toastEl.style.display = 'none'; }, 5500);
      }

      function setTileVisibility(el, visible) {
        if (!el) return;
        el.style.setProperty('display', visible ? 'flex' : 'none', 'important');
      }

      function applyPortalSettings() {
        setTileVisibility(tileOnline, showChannelTiles);
        setTileVisibility(tilePos, showChannelTiles);
        setTileVisibility(tilePrep, fulfillmentEnabled);
        setTileVisibility(tilePick, fulfillmentEnabled);

        if (copyLinkBtn) {
          copyLinkBtn.style.setProperty('display', lateAccessUrl ? 'inline-flex' : 'none', 'important');
        }

        var count = 2 + (showChannelTiles ? 2 : 0) + (fulfillmentEnabled ? 2 : 0);
        statsWrap.classList.remove('tcb-foh-stats--2', 'tcb-foh-stats--4', 'tcb-foh-stats--6');
        statsWrap.classList.add('tcb-foh-stats--' + count);

        thFulfill.style.display = fulfillmentEnabled ? '' : 'none';
        if (fohTable) {
          fohTable.classList.toggle('tcb-foh-table--has-fulfill', fulfillmentEnabled);
        }

        // Sync dropdown options with enabled features
        ['online', 'pos'].forEach(function(val){
          var opt = statusEl.querySelector('option[value="' + val + '"]');
          if (opt) opt.hidden = !showChannelTiles;
        });
        ['prepared', 'not_prepared', 'picked_up'].forEach(function(val){
          var opt = statusEl.querySelector('option[value="' + val + '"]');
          if (opt) opt.hidden = !fulfillmentEnabled;
        });

        if (!showChannelTiles && (statusEl.value === 'online' || statusEl.value === 'pos')) {
          statusEl.value = 'confirmed';
        }
        if (!fulfillmentEnabled && (statusEl.value === 'prepared' || statusEl.value === 'not_prepared' || statusEl.value === 'picked_up')) {
          statusEl.value = 'confirmed';
        }
      }

      function populateModalTimes(dateStr) {
        var prev = fTime.value;
        var parts = (dateStr || '').split('-');
        var month = parts.length === 3 ? parseInt(parts[1], 10) : 0;
        var day   = parts.length === 3 ? parseInt(parts[2], 10) : 0;
        var endHour = (month === 12 && (day === 24 || day === 25)) ? 15 : 19;

        fTime.innerHTML = '';
        for (var h = 11; h <= endHour; h++) {
          var dispH = h > 12 ? h - 12 : h;
          var ampm  = h >= 12 ? 'PM' : 'AM';
          var opt   = document.createElement('option');
          opt.value = h + ':00';
          opt.textContent = dispH + ':00 ' + ampm;
          fTime.appendChild(opt);
        }
        if (prev && fTime.querySelector('option[value="' + prev + '"]')) {
          fTime.value = prev;
        }
      }

      function openAddModal() {
        addErrEl.textContent = '';
        fAmtEdited = false;
        populateModalTimes(fDate.value);
        modalEl.classList.add('is-open');
        modalEl.setAttribute('aria-hidden', 'false');
      }

      function closeAddModal() {
        modalEl.classList.remove('is-open');
        modalEl.setAttribute('aria-hidden', 'true');
      }

      function toggleFohFulfillment(orderId, field, checked, triggerEl) {
        if (!fulfillmentEnabled) return;
        var o = ordersById[orderId];
        if (!o) return;

        var isPayOnPickup = (field === 'picked_up' && checked && String(o.status || '').toLowerCase().indexOf('pay on pickup') !== -1);

        var tok = sessionStorage.getItem(storageKey);
        if (!tok) return;

        if (triggerEl) triggerEl.disabled = true;

        var fd = new URLSearchParams();
        fd.append('action', 'tcb_foh_toggle_fulfillment');
        fd.append('token', tok);
        fd.append('write_nonce', writeNonce);
        fd.append('order_id', orderId);
        fd.append('field', field);
        fd.append('state', checked ? '1' : '0');

        fetch(ajaxUrl, { method: 'POST', body: fd })
          .then(function(r){ return r.json(); })
          .then(function(res){
            if (triggerEl) triggerEl.disabled = false;
            if (res.success && res.data) {
              var d = res.data;
              o.is_prepared          = d.is_prepared;
              o.prepared_at_display  = d.prepared_at_display;
              o.is_picked_up         = d.is_picked_up;
              o.picked_up_at_display = d.picked_up_at_display;
              renderOrders();
              if (isPayOnPickup) {
                showToast(o.order_ref + ' marked Picked Up. Reminder: collect counter payment for this Pay on Pickup order.');
              }
              if (activeDetail && activeDetail.id === o.id) {
                openDetailCard(o.order_ref);
              }
            } else {
              if (triggerEl) triggerEl.checked = !checked;
              showToast(res.data || 'Could not update fulfillment status.');
            }
          })
          .catch(function(){
            if (triggerEl) {
              triggerEl.disabled = false;
              triggerEl.checked = !checked;
            }
            showToast('Connection error. Please try again.');
          });
      }

      document.getElementById('tcb-foh-root').addEventListener('change', function(e){
        if (e.target && e.target.classList.contains('tcb-foh-fulfill-cb')) {
          toggleFohFulfillment(
            parseInt(e.target.getAttribute('data-order-id'), 10),
            e.target.getAttribute('data-field'),
            e.target.checked,
            e.target
          );
        }
      });

      function openDetailCard(ref) {
        var o = ordersByRef[ref];
        if (!o) return;
        activeDetail = o;
        detailMsg.textContent = '';

        detailTitle.textContent = o.order_ref;
        detailBadges.innerHTML =
          '<span class="tcb-badge ' + badgeClassFor(o) + '">' + esc(o.status) + '</span>' +
          '<span class="tcb-source-tag" style="margin-left:0;">' + esc(o.order_source) + '</span>' +
          '<span style="font-size:12px; color:#5d655d;">Placed: ' + esc(o.order_date) + '</span>';

        var telClean = String(o.customer_phone || '').replace(/[^+\d]/g, '');
        var waNum    = formatWaPhone(o.customer_phone);
        var contactBtns = '';
        if (telClean) { contactBtns += '<a class="tcb-mcard-pill-btn tcb-mcard-pill-btn--call" href="tel:' + esc(telClean) + '">Call Guest</a>'; }
        if (waNum)    { contactBtns += '<a class="tcb-mcard-pill-btn tcb-mcard-pill-btn--wa" href="https://wa.me/' + esc(waNum) + '" target="_blank" rel="noopener noreferrer">WhatsApp</a>'; }
        if (o.customer_email) { contactBtns += '<a class="tcb-mcard-pill-btn tcb-mcard-pill-btn--call" href="mailto:' + esc(o.customer_email) + '">Email</a>'; }

        var fulfillHtml = '';
        if (fulfillmentEnabled && o.is_confirmed) {
          fulfillHtml =
            '<div class="tcb-d-fulfill">' +
              '<div>' +
                '<label><input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="prepared"' + (o.is_prepared ? ' checked' : '') + '> Prepared</label>' +
                '<small>' + (o.prepared_at_display ? 'Marked: ' + esc(o.prepared_at_display) : 'Not prepared yet') + '</small>' +
              '</div>' +
              '<div>' +
                '<label><input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="picked_up"' + (o.is_picked_up ? ' checked' : '') + '> Picked Up</label>' +
                '<small>' + (o.picked_up_at_display ? 'Marked: ' + esc(o.picked_up_at_display) : 'Not picked up yet') + '</small>' +
              '</div>' +
            '</div>';
        }

        var notesBlock = o.notes
          ? '<div class="tcb-d-notes">' + esc(o.notes) + '</div>'
          : '<p style="margin:0; font-size:13px; color:#5d655d;">No special notes or allergy requests.</p>';

        var discRow = (parseFloat(o.discount_raw) > 0)
          ? '<div><span>Discount</span><strong>- AED ' + esc(o.discount_amount) + '</strong></div>'
          : '';

        detailBody.innerHTML =
          '<div class="tcb-d-spot">' +
            '<div><span>Pickup Date</span><strong>' + esc(o.pickup_date) + '</strong></div>' +
            '<div><span>Pickup Time</span><strong>' + esc(o.pickup_time) + '</strong></div>' +
            '<div><span>Quantity</span><strong>' + esc(o.sets) + (o.sets === 1 ? ' Set' : ' Sets') + '</strong></div>' +
          '</div>' +
          fulfillHtml +
          '<div class="tcb-d-sec">' +
            '<h4>Customer &amp; Contact</h4>' +
            '<div class="tcb-d-grid">' +
              '<div><span>Guest Name</span><strong>' + esc(o.customer_name) + '</strong></div>' +
              '<div><span>Mobile / WhatsApp</span><strong>' + esc(o.customer_phone || 'Not provided') + '</strong></div>' +
              '<div style="grid-column:1 / -1;"><span>Email Address</span><strong>' + esc(o.customer_email || 'Not provided') + '</strong></div>' +
            '</div>' +
            (contactBtns ? '<div class="tcb-mcard-actions" style="margin-top:12px; margin-bottom:0;">' + contactBtns + '</div>' : '') +
          '</div>' +
          '<div class="tcb-d-sec">' +
            '<h4>Notes &amp; Allergies</h4>' +
            notesBlock +
          '</div>' +
          '<div class="tcb-d-sec" style="margin-bottom:0;">' +
            '<h4>Payment &amp; Item Breakdown</h4>' +
            '<div class="tcb-d-grid">' +
              '<div><span>Item</span><strong>' + esc(o.item_name) + '</strong></div>' +
              '<div><span>Promo Code</span><strong>' + esc(o.promo_code || 'None') + '</strong></div>' +
              discRow +
              '<div><span>Final Amount</span><strong style="color:#176b3b; font-size:16px;">AED ' + esc(o.amount) + '</strong></div>' +
              '<div style="grid-column:1 / -1;"><span>Gateway / POS Reference</span><strong>' + esc(o.ngenius_ref || 'N/A') + '</strong></div>' +
            '</div>' +
          '</div>';

        detailModal.classList.add('is-open');
        detailModal.setAttribute('aria-hidden', 'false');
      }

      function closeDetailCard() {
        detailModal.classList.remove('is-open');
        detailModal.setAttribute('aria-hidden', 'true');
        activeDetail = null;
      }

      function syncTileHighlight() {
        var s = statusEl.value;
        tileConf.classList.toggle('is-active', s === 'confirmed');
        tilePend.classList.toggle('is-active', s === 'pending');
        tileOnline.classList.toggle('is-active', s === 'online');
        tilePos.classList.toggle('is-active', s === 'pos');
        tilePrep.classList.toggle('is-active', s === 'prepared');
        tilePick.classList.toggle('is-active', s === 'picked_up');
      }

      [tileConf, tilePend, tileOnline, tilePos, tilePrep, tilePick].forEach(function(tile){
        tile.addEventListener('click', function(){
          var target = tile.getAttribute('data-filter');
          statusEl.value = (statusEl.value === target) ? 'all' : target;
          tile.blur();
          renderOrders();
        });
      });

      fDate.addEventListener('change', function(){ populateModalTimes(this.value); });
      fAmount.addEventListener('input', function(){ fAmtEdited = true; });
      fSets.addEventListener('input', function(){
        if (!fAmtEdited) {
          var q = parseInt(this.value, 10) || 0;
          fAmount.value = (q * 600).toFixed(2);
        }
      });

      openAddBtn.addEventListener('click', openAddModal);
      closeAddBtn.addEventListener('click', closeAddModal);
      cancelBtn.addEventListener('click', closeAddModal);
      modalEl.addEventListener('click', function(e){ if (e.target === modalEl) closeAddModal(); });

      detailClose.addEventListener('click', closeDetailCard);
      detailModal.addEventListener('click', function(e){ if (e.target === detailModal) closeDetailCard(); });

      document.addEventListener('keydown', function(e){
        if (e.key === 'Escape') {
          if (detailModal.classList.contains('is-open')) closeDetailCard();
          if (modalEl.classList.contains('is-open')) closeAddModal();
        }
      });

      detailCopy.addEventListener('click', function(){
        if (!activeDetail) return;
        var o = activeDetail;
        var lines = [
          'Order Ref: ' + o.order_ref + ' (' + o.order_source + ')',
          'Status: ' + o.status,
          'Item: ' + o.item_name + ' x ' + o.sets + ' set(s)',
          'Pickup: ' + o.pickup_date + ' at ' + o.pickup_time
        ];
        if (fulfillmentEnabled && o.is_confirmed) {
          lines.push('Prepared: ' + (o.is_prepared ? 'Yes' + (o.prepared_at_display ? ' (' + o.prepared_at_display + ')' : '') : 'No'));
          lines.push('Picked Up: ' + (o.is_picked_up ? 'Yes' + (o.picked_up_at_display ? ' (' + o.picked_up_at_display + ')' : '') : 'No'));
        }
        lines.push('Guest: ' + o.customer_name + ' | ' + o.customer_phone + (o.customer_email ? ' | ' + o.customer_email : ''));
        lines.push('Amount: AED ' + o.amount + (o.promo_code ? ' (Promo: ' + o.promo_code + ')' : ''));
        lines.push('Ref: ' + (o.ngenius_ref || 'N/A'));
        lines.push('Notes: ' + (o.notes || 'None'));

        var text = lines.join('\n');
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function(){
            detailMsg.textContent = 'Copied!';
            setTimeout(function(){ detailMsg.textContent = ''; }, 3000);
          });
        } else {
          var ta = document.createElement('textarea');
          ta.value = text;
          document.body.appendChild(ta);
          ta.select();
          try { document.execCommand('copy'); detailMsg.textContent = 'Copied!'; } catch (err) {}
          document.body.removeChild(ta);
          setTimeout(function(){ detailMsg.textContent = ''; }, 3000);
        }
      });

      detailPrint.addEventListener('click', function(){
        document.body.classList.add('tcb-printing-ticket');
        var cleanup = function(){ document.body.classList.remove('tcb-printing-ticket'); };
        window.addEventListener('afterprint', cleanup, { once: true });
        window.print();
        setTimeout(cleanup, 1500);
      });

      // Delegated Click Handlers (Ignore links, buttons, checkboxes, and labels)
      tbody.addEventListener('click', function(e){
        if (e.target.closest('a, button, input, label')) return;
        var tr = e.target.closest('tr[data-ref]');
        if (tr) openDetailCard(tr.getAttribute('data-ref'));
      });

      mobileList.addEventListener('click', function(e){
        if (e.target.closest('a, button, input, label')) return;
        var card = e.target.closest('.tcb-mcard[data-ref]');
        if (card) openDetailCard(card.getAttribute('data-ref'));
      });

      function populateDateFilter() {
        var current = dateEl.value;
        var seen = {};
        var dates = [];
        allOrders.forEach(function(o){
          if (o.pickup_raw && !seen[o.pickup_raw]) {
            seen[o.pickup_raw] = true;
            dates.push({ raw: o.pickup_raw, label: o.pickup_date });
          }
        });
        dates.sort(function(a, b){ return a.raw.localeCompare(b.raw); });

        dateEl.innerHTML = '<option value="">All Pickup Dates</option>';
        dates.forEach(function(d){
          var opt = document.createElement('option');
          opt.value = d.raw;
          opt.textContent = d.label;
          dateEl.appendChild(opt);
        });
        if (current && seen[current]) dateEl.value = current;
      }

      function renderOrders() {
        syncTileHighlight();
        var q       = (searchEl.value || '').toLowerCase().trim();
        var dFilter = dateEl.value;
        var sFilter = statusEl.value;
        var sortBy  = sortEl ? sortEl.value : 'placed';

        var confirmedOrders = 0, confirmedSets = 0;
        var pendingOrders   = 0;
        var onlineOrders    = 0, onlineSets = 0;
        var posOrders       = 0, posSets = 0;
        var preparedOrders  = 0, preparedSets = 0;
        var pickedUpOrders  = 0, pickedUpSets = 0;

        allOrders.forEach(function(o){
          var sets = parseInt(o.sets, 10) || 0;
          if (o.is_confirmed) {
            confirmedOrders++;
            confirmedSets += sets;
            if (o.is_pos) {
              posOrders++;
              posSets += sets;
            } else {
              onlineOrders++;
              onlineSets += sets;
            }
            if (o.is_prepared) {
              preparedOrders++;
              preparedSets += sets;
            }
            if (o.is_picked_up) {
              pickedUpOrders++;
              pickedUpSets += sets;
            }
          } else if (o.is_pending) {
            pendingOrders++;
          }
        });

        statConf.textContent      = confirmedOrders;
        statConfSub.textContent   = confirmedSets + (confirmedSets === 1 ? ' total set' : ' total sets');
        statPend.textContent      = pendingOrders;
        statOnline.textContent    = onlineOrders;
        statOnlineSub.textContent = onlineSets + (onlineSets === 1 ? ' set · Website' : ' sets · Website');
        statPos.textContent       = posOrders;
        statPosSub.textContent    = posSets + (posSets === 1 ? ' set · Counter' : ' sets · Counter');
        statPrep.textContent      = preparedOrders;
        statPrepSub.textContent   = preparedSets + ' / ' + confirmedSets + ' sets prepared';
        statPick.textContent      = pickedUpOrders;
        statPickSub.textContent   = pickedUpSets + ' / ' + confirmedSets + ' sets picked up';

        var filtered = allOrders.filter(function(o){
          if (sFilter === 'confirmed' && !o.is_confirmed) return false;
          if (sFilter === 'pending' && !o.is_pending) return false;
          if (sFilter === 'online' && (!o.is_confirmed || o.is_pos)) return false;
          if (sFilter === 'pos' && (!o.is_confirmed || !o.is_pos)) return false;
          if (sFilter === 'prepared' && (!o.is_confirmed || !o.is_prepared)) return false;
          if (sFilter === 'not_prepared' && (!o.is_confirmed || o.is_prepared)) return false;
          if (sFilter === 'picked_up' && (!o.is_confirmed || !o.is_picked_up)) return false;
          if (sFilter === 'failed' && !o.is_failed) return false;
          if (dFilter && o.pickup_raw !== dFilter) return false;
          if (q) {
            var hay = (o.order_ref + ' ' + o.order_source + ' ' + o.customer_name + ' ' + o.customer_phone + ' ' + o.customer_email + ' ' + o.notes + ' ' + o.item_name).toLowerCase();
            if (hay.indexOf(q) === -1) return false;
          }
          return true;
        });

        // Sort: Newest Placed (default) or Chronological Pickup Schedule
        filtered.sort(function(a, b){
          if (sortBy === 'placed') {
            return String(b.order_sort || '').localeCompare(String(a.order_sort || ''));
          }
          var cmp = String(a.pickup_sort || '').localeCompare(String(b.pickup_sort || ''));
          if (cmp !== 0) return cmp;
          return String(b.order_sort || '').localeCompare(String(a.order_sort || ''));
        });

        showingEl.textContent = 'Showing ' + filtered.length + (filtered.length === 1 ? ' order' : ' orders');
        var colSpan = fulfillmentEnabled ? 7 : 6;

        if (!filtered.length) {
          tbody.innerHTML = '<tr><td colspan="' + colSpan + '" class="tcb-foh-empty">No matching orders found.</td></tr>';
          mobileList.innerHTML = '<div class="tcb-foh-empty">No matching orders found.</div>';
          return;
        }

        // Option A Optimized Desktop Table Rows
        tbody.innerHTML = filtered.map(function(o){
          var bClass     = badgeClassFor(o);
          var noteHtml   = o.notes ? '<div class="tcb-note-box" title="' + esc(o.notes) + '"><strong>Note:</strong> ' + esc(o.notes) + '</div>' : '';
          var phoneClean = String(o.customer_phone || '').replace(/[^+\d]/g, '');
          var phoneLink  = phoneClean
            ? '<a href="tel:' + esc(phoneClean) + '" style="color:#176b3b;font-weight:700;text-decoration:none;white-space:nowrap;flex-shrink:0;">' + esc(o.customer_phone) + '</a>'
            : '<span style="white-space:nowrap;flex-shrink:0;">' + esc(o.customer_phone) + '</span>';
          var emailSpan  = o.customer_email ? '<span class="tcb-t-email" title="' + esc(o.customer_email) + '">' + esc(o.customer_email) + '</span>' : '';
          var sourceTag  = o.is_pos ? '<span class="tcb-source-tag">POS</span>' : '';

          var fulfillTd = '';
          if (fulfillmentEnabled) {
            if (o.is_confirmed) {
              fulfillTd =
                '<td><div class="tcb-foh-fulfill-stack">' +
                  '<label class="tcb-foh-fulfill-lbl' + (o.is_prepared ? ' is-done' : '') + '">' +
                    '<input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="prepared"' + (o.is_prepared ? ' checked' : '') + '>' +
                    '<span>Prepared</span>' +
                  '</label>' +
                  '<label class="tcb-foh-fulfill-lbl' + (o.is_picked_up ? ' is-done' : '') + '">' +
                    '<input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="picked_up"' + (o.is_picked_up ? ' checked' : '') + '>' +
                    '<span>Picked Up</span>' +
                  '</label>' +
                '</div></td>';
            } else {
              fulfillTd = '<td style="color:#a7aaad;">&mdash;</td>';
            }
          }

          return '<tr class="tcb-foh-row" data-ref="' + esc(o.order_ref) + '" title="Click to open order card">' +
            '<td class="tcb-t-nowrap">' +
              '<span class="tcb-t-pickup-date">' + esc(o.pickup_short_date) + '</span>' +
              '<span class="tcb-t-pickup-time">' + esc(o.pickup_time) + '</span>' +
            '</td>' +
            '<td>' +
              '<div class="tcb-t-ref-line"><span class="tcb-t-ref">' + esc(o.order_ref) + '</span>' + sourceTag + '</div>' +
              '<span class="tcb-t-item" title="' + esc(o.item_name) + '">' + esc(o.item_name) + '</span>' +
              '<span class="tcb-t-placed">Placed ' + esc(o.order_date) + '</span>' +
            '</td>' +
            '<td>' +
              '<div class="tcb-t-guest" title="' + esc(o.customer_name) + '">' + esc(o.customer_name) + '</div>' +
              '<div class="tcb-t-contact">' + phoneLink + emailSpan + '</div>' +
              noteHtml +
            '</td>' +
            '<td style="text-align:center;"><span class="tcb-t-qty">' + esc(o.sets) + '</span></td>' +
            '<td class="tcb-t-nowrap">' +
              '<span class="tcb-t-price">AED ' + esc(o.amount) + '</span>' +
              (o.promo_code ? '<br><small style="color:#176b3b;font-weight:700;">' + esc(o.promo_code) + '</small>' : '') +
            '</td>' +
            fulfillTd +
            '<td class="tcb-t-nowrap">' +
              '<div class="tcb-t-status-wrap">' +
                '<span class="tcb-badge ' + bClass + '">' + esc(o.compact_status) + '</span>' +
                '<span class="tcb-t-chev" aria-hidden="true">&rsaquo;</span>' +
              '</div>' +
            '</td>' +
          '</tr>';
        }).join('');

        // Mobile Order Cards
        mobileList.innerHTML = filtered.map(function(o){
          var bClass     = badgeClassFor(o);
          var phoneClean = String(o.customer_phone || '').replace(/[^+\d]/g, '');
          var waNum      = formatWaPhone(o.customer_phone);
          var sourceTag  = o.is_pos ? ' &middot; <span class="tcb-source-tag" style="margin-left:0;">POS</span>' : '';
          var noteHtml   = o.notes ? '<div class="tcb-note-box" style="margin-bottom:10px;"><strong>Note:</strong> ' + esc(o.notes) + '</div>' : '';

          var quickBtns = '';
          if (phoneClean) {
            quickBtns += '<a class="tcb-mcard-pill-btn tcb-mcard-pill-btn--call" href="tel:' + esc(phoneClean) + '">Call ' + esc(o.customer_phone) + '</a>';
          }
          if (waNum) {
            quickBtns += '<a class="tcb-mcard-pill-btn tcb-mcard-pill-btn--wa" href="https://wa.me/' + esc(waNum) + '" target="_blank" rel="noopener noreferrer">WhatsApp</a>';
          }

          var fulfillPills = '';
          if (fulfillmentEnabled && o.is_confirmed) {
            fulfillPills =
              '<div class="tcb-mcard-fulfill">' +
                '<label class="tcb-mcard-check-pill' + (o.is_prepared ? ' is-done' : '') + '">' +
                  '<input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="prepared"' + (o.is_prepared ? ' checked' : '') + '>' +
                  '<span>Prepared</span>' +
                '</label>' +
                '<label class="tcb-mcard-check-pill' + (o.is_picked_up ? ' is-done' : '') + '">' +
                  '<input type="checkbox" class="tcb-foh-fulfill-cb" data-order-id="' + esc(o.id) + '" data-field="picked_up"' + (o.is_picked_up ? ' checked' : '') + '>' +
                  '<span>Picked Up</span>' +
                '</label>' +
              '</div>';
          }

          return '<div class="tcb-mcard" data-ref="' + esc(o.order_ref) + '">' +
            '<div class="tcb-mcard-top">' +
              '<div class="tcb-mcard-pickup"><strong>' + esc(o.pickup_short_date) + '</strong><span>' + esc(o.pickup_time) + '</span></div>' +
              '<div class="tcb-mcard-right"><span class="tcb-mcard-qty">' + esc(o.sets) + (o.sets === 1 ? ' Set' : ' Sets') + '</span><br><span class="tcb-badge ' + bClass + '">' + esc(o.compact_status) + '</span></div>' +
            '</div>' +
            '<div class="tcb-mcard-guest">' + esc(o.customer_name) + '</div>' +
            '<div class="tcb-mcard-sub"><strong>' + esc(o.order_ref) + '</strong> &middot; ' + esc(o.item_name) + sourceTag + '</div>' +
            (quickBtns ? '<div class="tcb-mcard-actions">' + quickBtns + '</div>' : '') +
            fulfillPills +
            noteHtml +
            '<div class="tcb-mcard-foot"><strong class="tcb-t-tabular">AED ' + esc(o.amount) + '</strong><span class="tcb-mcard-tap">View details &rarr;</span></div>' +
          '</div>';
        }).join('');
      }

      function fetchOrders(payload, isAuto) {
        if (!isAuto) {
          unlockBtn.textContent = 'Checking PIN...';
          unlockBtn.disabled = true;
          errEl.textContent = '';
        }

        var body = new URLSearchParams();
        body.append('action', 'tcb_foh_fetch_orders');
        if (payload.pin) body.append('pin', payload.pin);
        if (payload.token) body.append('token', payload.token);

        fetch(ajaxUrl, { method: 'POST', body: body })
          .then(function(r){ return r.json(); })
          .then(function(res){
            unlockBtn.textContent = 'Unlock Orders';
            unlockBtn.disabled = false;

            if (res.success) {
              sessionStorage.setItem(storageKey, res.data.token);
              writeNonce         = res.data.write_nonce || '';
              showChannelTiles   = (res.data.show_channel_tiles !== false);
              fulfillmentEnabled = (res.data.fulfillment_enabled === true);
              lateAccessUrl      = (res.data.late_access_enabled === true && res.data.late_access_url) ? res.data.late_access_url : '';
              allOrders          = res.data.orders || [];
              ordersByRef        = {};
              ordersById         = {};
              allOrders.forEach(function(o){
                ordersByRef[o.order_ref] = o;
                ordersById[o.id]         = o;
              });
              syncedEl.textContent = 'Last synced: ' + res.data.synced;
              lockBox.style.display = 'none';
              appBox.style.display  = 'block';
              applyPortalSettings();
              populateDateFilter();
              renderOrders();
            } else {
              sessionStorage.removeItem(storageKey);
              writeNonce = '';
              lockBox.style.display = 'block';
              appBox.style.display  = 'none';
              if (!isAuto) errEl.textContent = res.data || 'Incorrect PIN.';
            }
          })
          .catch(function(){
            unlockBtn.textContent = 'Unlock Orders';
            unlockBtn.disabled = false;
            if (!isAuto) errEl.textContent = 'Connection error. Please try again.';
          });
      }

      addForm.addEventListener('submit', function(e){
        e.preventDefault();
        if (!addForm.checkValidity()) { addForm.reportValidity(); return; }

        var tok = sessionStorage.getItem(storageKey);
        if (!tok) {
          closeAddModal();
          lockBox.style.display = 'block';
          appBox.style.display  = 'none';
          return;
        }

        saveBtn.textContent = 'Saving...';
        saveBtn.disabled = true;
        addErrEl.textContent = '';

        var fd = new FormData(addForm);
        fd.append('action', 'tcb_foh_add_order');
        fd.append('token', tok);
        fd.append('write_nonce', writeNonce);

        fetch(ajaxUrl, { method: 'POST', body: fd })
          .then(function(r){ return r.json(); })
          .then(function(res){
            saveBtn.textContent = 'Save Counter Order';
            saveBtn.disabled = false;

            if (res.success) {
              addForm.reset();
              document.getElementById('tcb-f-item').value   = 'Turkey Takeaway 2026';
              document.getElementById('tcb-f-sets').value   = '1';
              document.getElementById('tcb-f-amount').value = '600.00';
              document.getElementById('tcb-f-date').value   = '2026-12-24';
              closeAddModal();
              showToast(res.data.message || 'Counter order added.');
              fetchOrders({ token: tok }, true);
            } else {
              addErrEl.textContent = res.data || 'Could not save order.';
            }
          })
          .catch(function(){
            saveBtn.textContent = 'Save Counter Order';
            saveBtn.disabled = false;
            addErrEl.textContent = 'Connection error. Please try again.';
          });
      });

      pinForm.addEventListener('submit', function(e){
        e.preventDefault();
        var pin = (pinInput.value || '').trim();
        if (!pin) return;
        fetchOrders({ pin: pin }, false);
      });

      document.getElementById('tcb-foh-refresh').addEventListener('click', function(){
        var tok = sessionStorage.getItem(storageKey);
        if (tok) fetchOrders({ token: tok }, true);
      });

      if (copyLinkBtn) {
        copyLinkBtn.addEventListener('click', function(){
          if (!lateAccessUrl) return;
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(lateAccessUrl).then(function(){
              showToast('Customer extended booking link copied! Ready to paste into WhatsApp.');
            });
          } else {
            var ta = document.createElement('textarea');
            ta.value = lateAccessUrl;
            document.body.appendChild(ta);
            ta.select();
            try {
              document.execCommand('copy');
              showToast('Customer extended booking link copied! Ready to paste into WhatsApp.');
            } catch (err) {}
            document.body.removeChild(ta);
          }
        });
      }

      document.getElementById('tcb-foh-logout').addEventListener('click', function(){
        sessionStorage.removeItem(storageKey);
        writeNonce    = '';
        lateAccessUrl = '';
        pinInput.value = '';
        errEl.textContent = '';
        closeAddModal();
        closeDetailCard();
        appBox.style.display  = 'none';
        lockBox.style.display = 'block';
      });

      searchEl.addEventListener('input', renderOrders);
      dateEl.addEventListener('change', renderOrders);
      statusEl.addEventListener('change', renderOrders);
      if (sortEl) sortEl.addEventListener('change', renderOrders);

      var savedToken = sessionStorage.getItem(storageKey);
      if (savedToken) {
        fetchOrders({ token: savedToken }, true);
      }
    }());
    </script>
    <?php
    return ob_get_clean();
}
