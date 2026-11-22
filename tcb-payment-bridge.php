<?php
/*
Plugin Name: TCB Custom Checkout Bridge
Plugin URI: https://github.com/fareed-rifaideen-ecom/tcb-payment-bridge
Description: Custom checkout bridge with dynamic pricing, CSV exports, branded admin & customer HTML emails, dashboard management, deadline enforcement, and UI toggles.
Version: 6.1
Author: Fareed M Rifaideen
*/

if ( ! defined( 'ABSPATH' ) ) { exit; }

// ==========================================
// 1. DATABASE SETUP FOR ORDERS
// ==========================================
register_activation_hook( __FILE__, 'tcb_create_local_transaction_table' );
add_action( 'plugins_loaded', 'tcb_create_local_transaction_table' );

function tcb_create_local_transaction_table() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        order_ref varchar(50) NOT NULL,
        item_name varchar(150) DEFAULT '' NOT NULL,
        customer_name varchar(100) NOT NULL,
        customer_email varchar(100) NOT NULL,
        customer_phone varchar(50) DEFAULT '' NOT NULL,
        preferred_date varchar(50) DEFAULT '' NOT NULL,
        notes text,
        sets int(3) NOT NULL,
        promo_code varchar(50) DEFAULT '' NOT NULL,
        discount_amount decimal(10,2) DEFAULT 0 NOT NULL,
        amount decimal(10,2) NOT NULL,
        ngenius_ref varchar(100) DEFAULT '' NOT NULL,
        status varchar(50) DEFAULT 'Pending' NOT NULL,
        order_date datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql ); 
}

// ==========================================
// 2. ADMIN MENUS & DASHBOARD
// ==========================================
add_action('admin_menu', 'tcb_register_admin_menus');

function tcb_register_admin_menus() {
    add_menu_page('Catering Orders', 'Catering Orders', 'manage_options', 'tcb-turkey-orders', 'tcb_render_order_dashboard', 'dashicons-list-view', 56);
    add_submenu_page('tcb-turkey-orders', 'View Orders', 'View Orders', 'manage_options', 'tcb-turkey-orders', 'tcb_render_order_dashboard');
    add_submenu_page('tcb-turkey-orders', 'Settings', 'Settings', 'manage_options', 'tcb-settings', 'tcb_render_settings_page');
}

function tcb_render_order_dashboard() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $results = $wpdb->get_results("SELECT * FROM $table_name ORDER BY order_date DESC LIMIT 200");
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">Checkout Bridge Orders</h1>
        <a href="<?php echo esc_url(admin_url('admin.php?action=tcb_export_csv')); ?>" class="page-title-action">Export to CSV</a>
        
        <?php if (isset($_GET['deleted']) && $_GET['deleted'] == '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order permanently deleted.</p></div>
        <?php endif; ?>

        <table class="wp-list-table widefat fixed striped" style="margin-top:15px;">
            <thead>
                <tr>
                    <th style="width: 100px;">Date</th>
                    <th style="width: 150px;">Order Ref</th>
                    <th>Item</th>
                    <th>Customer</th>
                    <th>Contact Info</th>
                    <th style="width: 140px;">Pickup Schedule</th>
                    <th style="width: 50px;">Qty</th>
                    <th>Promo</th>
                    <th>Total Paid</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($results)) : ?>
                    <tr><td colspan="10">No orders found.</td></tr>
                <?php else : ?>
                    <?php foreach ($results as $row) : 
                        $status_color = (strpos($row->status, 'Paid') !== false) ? 'color: #176b3b; font-weight: bold;' : ((strpos($row->status, 'Pending') !== false) ? 'color: #b45309;' : 'color: #dc2626;');
                        $delete_url = wp_nonce_url(admin_url('admin-post.php?action=tcb_delete_order&id=' . $row->id), 'tcb_delete_order_' . $row->id);
                    ?>
                        <tr>
                            <td><?php echo esc_html(date('M d, H:i', strtotime($row->order_date))); ?></td>
                            <td>
                                <strong><?php echo esc_html($row->order_ref); ?></strong>
                                <div class="row-actions">
                                    <span class="trash"><a href="<?php echo esc_url($delete_url); ?>" style="color:#a00;" onclick="return confirm('Are you sure you want to permanently delete this order?');">Trash</a></span>
                                </div>
                            </td>
                            <td><?php echo esc_html($row->item_name); ?></td>
                            <td><?php echo esc_html($row->customer_name); ?></td>
                            <td>
                                <a href="mailto:<?php echo esc_attr($row->customer_email); ?>"><?php echo esc_html($row->customer_email); ?></a><br>
                                <small><?php echo esc_html($row->customer_phone); ?></small>
                            </td>
                            <td><strong><?php echo esc_html($row->preferred_date); ?></strong></td>
                            <td><?php echo esc_html($row->sets); ?></td>
                            <td>
                                <?php if($row->promo_code): ?>
                                    <span style="background:#edf7df; color:#176b3b; padding:3px 6px; border-radius:4px; font-size:11px; font-weight:bold;"><?php echo esc_html($row->promo_code); ?></span>
                                <?php else: ?>-<?php endif; ?>
                            </td>
                            <td><strong>AED <?php echo esc_html($row->amount); ?></strong></td>
                            <td style="<?php echo $status_color; ?>"><?php echo esc_html($row->status); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

// ==========================================
// 3. DELETE ACTION HANDLER
// ==========================================
add_action('admin_post_tcb_delete_order', 'tcb_handle_delete_order');

function tcb_handle_delete_order() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    
    $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    if (!$id || !isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tcb_delete_order_' . $id)) {
        wp_die('Security check failed.');
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $wpdb->delete($table_name, array('id' => $id), array('%d'));

    wp_redirect(admin_url('admin.php?page=tcb-turkey-orders&deleted=1'));
    exit;
}

// ==========================================
// 4. SETTINGS DASHBOARD & EXPORT
// ==========================================
function tcb_get_email_defaults() {
    return array(
        'logo_url'         => 'https://thecyclebistro.com/wp-content/uploads/2025/04/CycleBistro_Logo.png.png',
        'from_name'        => 'The Cycle Bistro',
        'from_email'       => 'foh@thecyclebistro.com',
        'reply_to'         => 'foh@thecyclebistro.com',
        'admin_emails'     => 'fareed@thecyclehub.com, marketing@thecyclehub.com',
        'admin_subject'    => 'New Order Confirmed - {order_ref} ({pickup_date} at {pickup_time})',
        'admin_body'       => "<p>A new catering order has been confirmed and paid.</p>\n{order_details_table}\n<p><strong>Customer Notes:</strong><br>{notes}</p>",
        'customer_subject' => 'Your Order is Confirmed - {item_name} ({order_ref})',
        'customer_body'    => "<p>Hi {customer_name},</p>\n<p>Thank you for ordering with The Cycle Bistro. Your payment has been received and your reservation is confirmed.</p>\n{order_details_table}\n<p><strong>Your Notes:</strong><br>{notes}</p>\n<p>If you need to adjust your pickup slot or have any questions about allergens, please reply to this email and our Front of House team will assist you.</p>\n<p>Warm regards,<br><strong>The Cycle Bistro Team</strong></p>",
    );
}

function tcb_sanitize_checkbox($val) {
    return ($val === 'yes') ? 'yes' : 'no';
}

add_action('admin_init', 'tcb_register_settings');

function tcb_register_settings() {
    register_setting('tcb_settings_group', 'tcb_enable_promo_field', array('sanitize_callback' => 'tcb_sanitize_checkbox'));
    register_setting('tcb_settings_group', 'tcb_email_logo_url', array('sanitize_callback' => 'esc_url_raw'));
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
    $defaults = tcb_get_email_defaults();

    $promo_enabled    = get_option('tcb_enable_promo_field', 'yes');
    $logo_url         = get_option('tcb_email_logo_url', $defaults['logo_url']);
    $from_name        = get_option('tcb_email_from_name', $defaults['from_name']);
    $from_email       = get_option('tcb_email_from_address', $defaults['from_email']);
    $reply_to         = get_option('tcb_email_reply_to', $defaults['reply_to']);

    $admin_emails     = get_option('tcb_notification_emails', $defaults['admin_emails']);
    $admin_subject    = get_option('tcb_admin_email_subject', $defaults['admin_subject']);
    $admin_body       = get_option('tcb_admin_email_body', $defaults['admin_body']);

    $customer_enabled = get_option('tcb_enable_customer_email', 'yes');
    $customer_subject = get_option('tcb_customer_email_subject', $defaults['customer_subject']);
    $customer_body    = get_option('tcb_customer_email_body', $defaults['customer_body']);
    ?>
    <div class="wrap">
        <h1>Bridge &amp; Email Settings</h1>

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

            <h2 class="title">General &amp; Email Sender Settings</h2>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Enable Promo Code Field</th>
                    <td>
                        <input type="checkbox" name="tcb_enable_promo_field" id="tcb_enable_promo_field" value="yes" <?php checked($promo_enabled, 'yes'); ?> />
                        <label for="tcb_enable_promo_field">Display the promo code input box on the frontend checkout form.</label>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row"><label for="tcb_email_logo_url">Email Header Logo URL</label></th>
                    <td>
                        <input type="url" name="tcb_email_logo_url" id="tcb_email_logo_url" value="<?php echo esc_attr($logo_url); ?>" class="regular-text" style="width: 100%; max-width: 600px;" />
                        <p class="description">Displayed at 180px wide on desktop and 150px wide on mobile inside HTML emails.</p>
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
                        <p class="description">Default: <code>foh@thecyclebistro.com</code>. If you use an SMTP plugin, make sure "Force From Email" does not override this address.</p>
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
                        <p class="description">Use <code>{order_details_table}</code> to insert the full formatted summary including Pickup Date and Pickup Time, or place individual tags anywhere in the message.</p>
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
    </div>
    <?php
}

add_action('admin_action_tcb_export_csv', 'tcb_export_orders_csv');

function tcb_export_orders_csv() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $results = $wpdb->get_results("SELECT * FROM $table_name ORDER BY order_date DESC", ARRAY_A);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=catering-orders-' . date('Y-m-d') . '.csv');

    $output = fopen('php://output', 'w');
    
    fputcsv($output, array(
        'Order Ref', 'Item Name', 'Customer Name', 'Email', 'Phone', 'Pickup Date', 'Pickup Time', 'Qty', 'Promo Code', 'Discount (AED)', 'Amount Paid (AED)', 'Gateway Ref', 'Status', 'Order Placed On', 'Notes'
    ));

    foreach ($results as $row) {
        $schedule = explode(' at ', $row['preferred_date']);
        $pickup_date = isset($schedule[0]) ? $schedule[0] : $row['preferred_date'];
        $pickup_time = isset($schedule[1]) ? $schedule[1] : '';

        fputcsv($output, array(
            $row['order_ref'], $row['item_name'], $row['customer_name'], $row['customer_email'], $row['customer_phone'], $pickup_date, $pickup_time, $row['sets'], $row['promo_code'], $row['discount_amount'], $row['amount'], $row['ngenius_ref'], $row['status'], $row['order_date'], $row['notes']
        ));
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
// 8. AJAX: FINAL PAYMENT PROCESSOR
// ==========================================
add_action('wp_ajax_nopriv_tcb_process_turkey', 'tcb_process_turkey_payment');
add_action('wp_ajax_tcb_process_turkey', 'tcb_process_turkey_payment');

function tcb_process_turkey_payment() {
    $item_name  = isset($_POST['cb_item_name']) ? sanitize_text_field($_POST['cb_item_name']) : 'Turkey Takeaway 2026';
    
    // Enforce Deadline Server-Side for the Turkey Campaign (Dubai Time)
    if (strpos(strtolower($item_name), 'turkey') !== false) {
        $deadline_timestamp = strtotime('2026-12-22T23:59:59+04:00');
        if (time() > $deadline_timestamp) {
            wp_send_json_error('Booking is officially closed. No new orders can be accepted.');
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

    $base_total = $sets * $base_price;
    $discount_amt = 0;
    $promos = tcb_get_valid_promos();
    
    if (!empty($promo) && isset($promos[$promo])) {
        $discount_amt = ($promos[$promo]['type'] == 'fixed') ? $promos[$promo]['value'] : ($base_total * ($promos[$promo]['value'] / 100));
    }
    
    $final_amount = max(0, $base_total - $discount_amt);
    $local_order_id = 'TCB-' . strtoupper(uniqid());
    $table_name = $wpdb->prefix . 'tcb_transactions';

    $wpdb->insert($table_name, array(
        'order_ref'      => $local_order_id,
        'item_name'      => $item_name,
        'customer_name'  => trim($first_name . ' ' . $last_name),
        'customer_email' => $email,
        'customer_phone' => $phone,
        'preferred_date' => $date,
        'notes'          => $notes,
        'sets'           => $sets,
        'promo_code'     => $promo,
        'discount_amount'=> $discount_amt,
        'amount'         => $final_amount,
        'status'         => 'Pending'
    ));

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

// Parse combined "YYYY-MM-DD at HH:MM" into formatted Pickup Date & Pickup Time
function tcb_parse_pickup_schedule($preferred_date) {
    $raw = trim((string) $preferred_date);
    $parts = explode(' at ', $raw);
    $raw_date = isset($parts[0]) ? trim($parts[0]) : '';
    $raw_time = isset($parts[1]) ? trim($parts[1]) : '';

    $formatted_date = 'Not specified';
    if (!empty($raw_date)) {
        $ts = strtotime($raw_date);
        $formatted_date = ($ts !== false) ? date('F j, Y', $ts) : $raw_date;
    }

    $formatted_time = 'Not specified';
    if (!empty($raw_time)) {
        $ts_time = strtotime($raw_time);
        $formatted_time = ($ts_time !== false) ? date('g:i A', $ts_time) : $raw_time;
    }

    return array(
        'date' => $formatted_date,
        'time' => $formatted_time,
    );
}

// Build responsive summary table for HTML emails
function tcb_build_order_details_table($order_data, $is_admin = false) {
    $schedule = tcb_parse_pickup_schedule($order_data['preferred_date']);
    $discount = floatval($order_data['discount_amount']);
    $amount   = floatval($order_data['amount']);

    $rows = array(
        'Order Reference' => esc_html($order_data['order_ref']),
        'Item'            => esc_html($order_data['item_name']),
        'Quantity (Sets)' => esc_html($order_data['sets']),
        'Pickup Date'     => '<strong>' . esc_html($schedule['date']) . '</strong>',
        'Pickup Time'     => '<strong>' . esc_html($schedule['time']) . '</strong>',
        'Customer Name'   => esc_html($order_data['customer_name']),
        'Phone / WhatsApp'=> esc_html($order_data['customer_phone']),
        'Email Address'   => esc_html($order_data['customer_email']),
    );

    if (!empty($order_data['promo_code'])) {
        $rows['Promo Code'] = esc_html($order_data['promo_code']);
    }
    if ($discount > 0) {
        $rows['Discount'] = '- AED ' . number_format($discount, 2);
    }

    $rows['Total Paid'] = '<strong style="color:#176b3b; font-size:16px;">AED ' . number_format($amount, 2) . '</strong>';

    if ($is_admin) {
        $rows['Payment Status'] = esc_html($order_data['status']);
        $rows['Gateway Ref']    = esc_html($order_data['ngenius_ref'] ?: 'N/A (100% Free VIP)');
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

// Replace merge tags safely for Subject (plain text) or Body (HTML)
function tcb_replace_email_placeholders($template, $order_data, $for_html = true, $is_admin = false) {
    $schedule = tcb_parse_pickup_schedule($order_data['preferred_date']);
    $notes_raw = !empty($order_data['notes']) ? $order_data['notes'] : 'None provided';
    $promo_raw = !empty($order_data['promo_code']) ? $order_data['promo_code'] : 'None';
    $ref_raw   = !empty($order_data['ngenius_ref']) ? $order_data['ngenius_ref'] : 'N/A (100% Free VIP)';

    $replacements = array(
        '{order_ref}'       => $for_html ? esc_html($order_data['order_ref']) : $order_data['order_ref'],
        '{item_name}'       => $for_html ? esc_html($order_data['item_name']) : $order_data['item_name'],
        '{sets}'            => $for_html ? esc_html($order_data['sets']) : $order_data['sets'],
        '{customer_name}'   => $for_html ? esc_html($order_data['customer_name']) : $order_data['customer_name'],
        '{customer_email}'  => $for_html ? esc_html($order_data['customer_email']) : $order_data['customer_email'],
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

// Wrap editable HTML body in a branded, mobile-optimized email container
function tcb_wrap_html_email($title, $inner_html) {
    $defaults = tcb_get_email_defaults();
    $logo_url = get_option('tcb_email_logo_url', $defaults['logo_url']);

    $logo_markup = '';
    if (!empty($logo_url)) {
        $logo_markup = '<img src="' . esc_url($logo_url) . '" alt="The Cycle Bistro" width="180" class="tcb-logo" style="display:block; margin:0 auto; width:180px; max-width:100%; height:auto; border:0; outline:none; text-decoration:none;">';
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
    .tcb-logo { width: 150px !important; }
  }
</style>
</head>
<body style="margin:0; padding:0; background-color:#f3f7ef; font-family:Inter, -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; color:#272329; -webkit-text-size-adjust:100%;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f7ef; width:100%; padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" class="tcb-email-container" style="width:600px; max-width:100%; background-color:#ffffff; border-radius:16px; overflow:hidden; border:1px solid #dce8d2;">
          <!-- Branded Header with Optimized Logo -->
          <tr>
            <td align="center" style="background-color:#ffffff; padding:26px 24px 20px; border-bottom:4px solid #176b3b;">
              ' . $logo_markup . '
            </td>
          </tr>
          <!-- Main Content -->
          <tr>
            <td class="tcb-email-pad" style="padding:30px 32px; font-size:15px; line-height:1.6; color:#272329;">
              <h2 style="margin:0 0 18px; font-size:22px; line-height:1.25; color:#176b3b;">' . esc_html($title) . '</h2>
              ' . $inner_html . '
            </td>
          </tr>
          <!-- Footer -->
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

// Sanitize header values to prevent header injection
function tcb_clean_header_value($str) {
    return trim(str_replace(array("\r", "\n"), '', (string) $str));
}

// Master Email Dispatcher (Sends Team Notification + Customer Confirmation)
function tcb_send_new_order_email($order_data) {
    $defaults   = tcb_get_email_defaults();
    $from_name  = tcb_clean_header_value(get_option('tcb_email_from_name', $defaults['from_name']));
    $from_email = sanitize_email(get_option('tcb_email_from_address', $defaults['from_email']));
    $reply_to   = sanitize_email(get_option('tcb_email_reply_to', $defaults['reply_to']));

    if (empty($from_email)) { $from_email = 'foh@thecyclebistro.com'; }
    if (empty($reply_to))   { $reply_to   = $from_email; }

    // 1. Send Admin / Team Notification Email
    $emails_option = get_option('tcb_notification_emails', $defaults['admin_emails']);
    $admin_to = array_filter(array_map('sanitize_email', array_map('trim', explode(',', $emails_option))));

    if (!empty($admin_to)) {
        $admin_subject_tpl = get_option('tcb_admin_email_subject', $defaults['admin_subject']);
        $admin_body_tpl    = get_option('tcb_admin_email_body', $defaults['admin_body']);

        $admin_subject = tcb_replace_email_placeholders($admin_subject_tpl, $order_data, false, true);
        $admin_body    = wpautop(tcb_replace_email_placeholders($admin_body_tpl, $order_data, true, true));
        $admin_html    = tcb_wrap_html_email('New Order Confirmed', $admin_body);

        $admin_headers = array(
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $from_name . ' <' . $from_email . '>',
        );

        if (!empty($order_data['customer_email']) && is_email($order_data['customer_email'])) {
            $cust_name_clean = tcb_clean_header_value($order_data['customer_name']);
            $admin_headers[] = 'Reply-To: ' . $cust_name_clean . ' <' . sanitize_email($order_data['customer_email']) . '>';
        }

        wp_mail($admin_to, $admin_subject, $admin_html, $admin_headers);
    }

    // 2. Send Customer Confirmation Email
    $customer_email_enabled = get_option('tcb_enable_customer_email', 'yes');
    $customer_email = isset($order_data['customer_email']) ? sanitize_email($order_data['customer_email']) : '';

    if ($customer_email_enabled === 'yes' && !empty($customer_email) && is_email($customer_email)) {
        $cust_subject_tpl = get_option('tcb_customer_email_subject', $defaults['customer_subject']);
        $cust_body_tpl    = get_option('tcb_customer_email_body', $defaults['customer_body']);

        $cust_subject = tcb_replace_email_placeholders($cust_subject_tpl, $order_data, false, false);
        $cust_body    = wpautop(tcb_replace_email_placeholders($cust_body_tpl, $order_data, true, false));
        $cust_html    = tcb_wrap_html_email('Order Confirmation', $cust_body);

        $cust_headers = array(
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $from_name . ' <' . $from_email . '>',
            'Reply-To: ' . $from_name . ' <' . $reply_to . '>',
        );

        wp_mail($customer_email, $cust_subject, $cust_html, $cust_headers);
    }
}
