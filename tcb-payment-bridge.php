<?php
/*
Plugin Name: TCB Custom Checkout Bridge
Plugin URI: https://github.com/fareed-rifaideen-ecom/tcb-payment-bridge
Description: Custom checkout bridge with dynamic pricing, CSV exports, Trash/Restore, Media Library logo uploader, branded HTML emails with test sender, PIN-protected FOH frontend portal, and deadline enforcement.
Version: 6.3
Author: Fareed M Rifaideen
*/

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'TCB_BRIDGE_DB_VERSION', '6.2' );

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
        is_trashed tinyint(1) DEFAULT 0 NOT NULL,
        order_date datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql ); 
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

function tcb_render_order_dashboard() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';

    $view = ( isset($_GET['view']) && $_GET['view'] === 'trash' ) ? 'trash' : 'all';
    $is_trashed_flag = ($view === 'trash') ? 1 : 0;

    $active_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table_name WHERE is_trashed = 0");
    $trash_count  = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table_name WHERE is_trashed = 1");

    $results = $wpdb->get_results(
        $wpdb->prepare("SELECT * FROM $table_name WHERE is_trashed = %d ORDER BY order_date DESC LIMIT 250", $is_trashed_flag)
    );
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">Checkout Bridge Orders</h1>
        <a href="<?php echo esc_url(admin_url('admin.php?action=tcb_export_csv')); ?>" class="page-title-action">Export Active to CSV</a>
        <hr class="wp-header-end">

        <?php if (isset($_GET['trashed']) && $_GET['trashed'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order moved to Trash.</p></div>
        <?php elseif (isset($_GET['restored']) && $_GET['restored'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order restored from Trash.</p></div>
        <?php elseif (isset($_GET['deleted']) && $_GET['deleted'] === '1') : ?>
            <div class="notice notice-success is-dismissible"><p>Order permanently deleted.</p></div>
        <?php endif; ?>

        <ul class="subsubsub">
            <li class="all">
                <a href="<?php echo esc_url(admin_url('admin.php?page=tcb-turkey-orders')); ?>" class="<?php echo ($view === 'all') ? 'current' : ''; ?>">
                    All <span class="count">(<?php echo esc_html($active_count); ?>)</span>
                </a> |
            </li>
            <li class="trash">
                <a href="<?php echo esc_url(admin_url('admin.php?page=tcb-turkey-orders&view=trash')); ?>" class="<?php echo ($view === 'trash') ? 'current' : ''; ?>">
                    Trash <span class="count">(<?php echo esc_html($trash_count); ?>)</span>
                </a>
            </li>
        </ul>

        <table class="wp-list-table widefat fixed striped" style="margin-top:10px;">
            <thead>
                <tr>
                    <th style="width: 105px;">Order Date</th>
                    <th style="width: 165px;">Order Ref</th>
                    <th>Item</th>
                    <th>Customer</th>
                    <th>Contact Info</th>
                    <th style="width: 155px;">Pickup Schedule</th>
                    <th style="width: 48px;">Qty</th>
                    <th style="width: 85px;">Promo</th>
                    <th style="width: 95px;">Total Paid</th>
                    <th style="width: 125px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($results)) : ?>
                    <tr><td colspan="10"><?php echo ($view === 'trash') ? 'Trash is empty.' : 'No orders found.'; ?></td></tr>
                <?php else : ?>
                    <?php foreach ($results as $row) : 
                        $status_color = (strpos($row->status, 'Paid') !== false) ? 'color: #176b3b; font-weight: bold;' : ((strpos($row->status, 'Pending') !== false) ? 'color: #b45309;' : 'color: #dc2626;');
                        $schedule = tcb_parse_pickup_schedule($row->preferred_date);
                    ?>
                        <tr>
                            <td><?php echo esc_html(date('M d, H:i', strtotime($row->order_date))); ?></td>
                            <td>
                                <strong><?php echo esc_html($row->order_ref); ?></strong>
                                <div class="row-actions">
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
                            <td><?php echo esc_html($row->item_name); ?></td>
                            <td>
                                <?php echo esc_html($row->customer_name); ?>
                                <?php if (!empty($row->notes)) : ?>
                                    <br><small style="color:#666;">Note: <?php echo esc_html(wp_trim_words($row->notes, 12)); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="mailto:<?php echo esc_attr($row->customer_email); ?>"><?php echo esc_html($row->customer_email); ?></a><br>
                                <small><?php echo esc_html($row->customer_phone); ?></small>
                            </td>
                            <td>
                                <strong><?php echo esc_html($schedule['date']); ?></strong><br>
                                <small><?php echo esc_html($schedule['time']); ?></small>
                            </td>
                            <td><?php echo esc_html($row->sets); ?></td>
                            <td>
                                <?php if($row->promo_code): ?>
                                    <span style="background:#edf7df; color:#176b3b; padding:3px 6px; border-radius:4px; font-size:11px; font-weight:bold;"><?php echo esc_html($row->promo_code); ?></span>
                                <?php else: ?>-<?php endif; ?>
                            </td>
                            <td><strong>AED <?php echo esc_html(number_format((float)$row->amount, 2)); ?></strong></td>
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
// 3. TRASH, RESTORE & PERMANENT DELETE HANDLERS
// ==========================================
add_action('admin_post_tcb_trash_order', 'tcb_handle_trash_order');
add_action('admin_post_tcb_restore_order', 'tcb_handle_restore_order');
add_action('admin_post_tcb_delete_order_permanent', 'tcb_handle_delete_order_permanent');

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
        'logo_url'         => '',
        'logo_width'       => 160,
        'from_name'        => 'The Cycle Bistro',
        'from_email'       => 'foh@thecyclebistro.com',
        'reply_to'         => 'foh@thecyclebistro.com',
        'admin_emails'     => 'fareed@thecyclehub.com, marketing@thecyclehub.com',
        'admin_subject'    => 'New Order Confirmed - {order_ref} ({pickup_date} at {pickup_time})',
        'admin_body'       => "<p>A new catering order has been confirmed and paid.</p>\n{order_details_table}\n<p><strong>Customer Notes:</strong><br>{notes}</p>",
        'customer_subject' => 'Your Order is Confirmed - {item_name} ({order_ref})',
        'customer_body'    => "<p>Hi {customer_name},</p>\n<p>Thank you for ordering with The Cycle Bistro. Your payment has been received and your reservation is confirmed.</p>\n{order_details_table}\n<p><strong>Your Notes:</strong><br>{notes}</p>\n<p>If you need to adjust your pickup slot or have any questions about allergens, please reply to this email and our Front of House team will assist you.</p>\n<p>Warm regards,<br><strong>The Cycle Bistro Team</strong></p>",
        'foh_pin'          => '2026',
    );
}

function tcb_sanitize_checkbox($val) {
    return ($val === 'yes') ? 'yes' : 'no';
}

function tcb_sanitize_pin($val) {
    $clean = preg_replace('/[^a-zA-Z0-9]/', '', (string) $val);
    return !empty($clean) ? $clean : '2026';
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

    $promo_enabled    = get_option('tcb_enable_promo_field', 'yes');
    $foh_pin          = get_option('tcb_foh_portal_pin', $defaults['foh_pin']);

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

    // Read one-time test email diagnostic report if present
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
                        <label for="tcb_enable_promo_field">Display the promo code input box on the frontend checkout form.</label>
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

    $to_email = isset($_POST['tcb_test_email_to']) ? sanitize_email($_POST['tcb_test_email_to']) : '';
    $type     = isset($_POST['tcb_test_email_type']) ? sanitize_text_field($_POST['tcb_test_email_type']) : 'both';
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
        usleep(400000); // Short 0.4s pause so SMTP relays do not throttle back-to-back test sends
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

add_action('admin_action_tcb_export_csv', 'tcb_export_orders_csv');

function tcb_export_orders_csv() {
    if (!current_user_can('manage_options')) { wp_die('Unauthorized'); }
    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $results = $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 0 ORDER BY order_date DESC", ARRAY_A);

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
        'status'         => 'Pending',
        'is_trashed'     => 0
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
        'raw_date' => $raw_date,
        'date'     => $formatted_date,
        'time'     => $formatted_time,
    );
}

// Build responsive summary table for HTML emails
function tcb_build_order_details_table($order_data, $is_admin = false) {
    $schedule = tcb_parse_pickup_schedule($order_data['preferred_date']);
    $discount = floatval($order_data['discount_amount']);
    $amount   = floatval($order_data['amount']);

    $rows = array(
        'Order Reference'  => esc_html($order_data['order_ref']),
        'Item'             => esc_html($order_data['item_name']),
        'Quantity (Sets)'  => esc_html($order_data['sets']),
        'Pickup Date'      => '<strong>' . esc_html($schedule['date']) . '</strong>',
        'Pickup Time'      => '<strong>' . esc_html($schedule['time']) . '</strong>',
        'Customer Name'    => esc_html($order_data['customer_name']),
        'Phone / WhatsApp' => esc_html($order_data['customer_phone']),
        'Email Address'    => esc_html($order_data['customer_email']),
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
    $schedule  = tcb_parse_pickup_schedule($order_data['preferred_date']);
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
    $defaults   = tcb_get_email_defaults();
    $logo_url   = get_option('tcb_email_logo_url', $defaults['logo_url']);
    $logo_width = tcb_sanitize_logo_width(get_option('tcb_email_logo_width', $defaults['logo_width']));
    $mobile_w   = min($logo_width, 145);

    $header_markup = '';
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

    // Only set Reply-To to customer if not a test and customer email is not in the team recipient list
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
// 10. FRONTEND FOH ORDERS PORTAL (PIN PROTECTED)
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

add_action('wp_ajax_nopriv_tcb_foh_fetch_orders', 'tcb_ajax_foh_fetch_orders');
add_action('wp_ajax_tcb_foh_fetch_orders', 'tcb_ajax_foh_fetch_orders');

function tcb_ajax_foh_fetch_orders() {
    nocache_headers();

    $defaults   = tcb_get_email_defaults();
    $stored_pin = (string) get_option('tcb_foh_portal_pin', $defaults['foh_pin']);
    $valid_tok  = tcb_foh_make_token($stored_pin);

    $submitted_pin   = isset($_POST['pin']) ? trim(sanitize_text_field($_POST['pin'])) : '';
    $submitted_token = isset($_POST['token']) ? trim(sanitize_text_field($_POST['token'])) : '';

    // Rate-limit failed PIN attempts per IP (10 tries per 15 minutes)
    $ip_key   = 'tcb_foh_fails_' . md5(tcb_foh_get_client_ip());
    $failures = (int) get_transient($ip_key);
    if ($failures >= 10) {
        wp_send_json_error('Too many failed PIN attempts. Please wait 15 minutes and try again.');
    }

    $authorized = false;
    if (!empty($submitted_token) && hash_equals($valid_tok, $submitted_token)) {
        $authorized = true;
    } elseif (!empty($submitted_pin) && hash_equals($stored_pin, $submitted_pin)) {
        $authorized = true;
        delete_transient($ip_key);
    }

    if (!$authorized) {
        set_transient($ip_key, $failures + 1, 15 * MINUTE_IN_SECONDS);
        wp_send_json_error('Invalid PIN code. Please try again.');
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'tcb_transactions';
    $rows = $wpdb->get_results("SELECT * FROM $table_name WHERE is_trashed = 0 ORDER BY order_date DESC LIMIT 300", ARRAY_A);

    $orders = array();
    foreach ($rows as $row) {
        $schedule = tcb_parse_pickup_schedule($row['preferred_date']);
        $is_paid  = (stripos($row['status'], 'Paid') !== false);

        $orders[] = array(
            'order_ref'      => $row['order_ref'],
            'item_name'      => $row['item_name'],
            'customer_name'  => $row['customer_name'],
            'customer_email' => $row['customer_email'],
            'customer_phone' => $row['customer_phone'],
            'pickup_raw'     => $schedule['raw_date'],
            'pickup_date'    => $schedule['date'],
            'pickup_time'    => $schedule['time'],
            'sets'           => (int) $row['sets'],
            'promo_code'     => $row['promo_code'],
            'amount'         => number_format((float) $row['amount'], 2),
            'status'         => $row['status'],
            'is_paid'        => $is_paid,
            'notes'          => $row['notes'],
            'order_date'     => date('M j, Y · g:i A', strtotime($row['order_date'])),
        );
    }

    wp_send_json_success(array(
        'token'  => $valid_tok,
        'orders' => $orders,
        'synced' => current_time('M j, Y · g:i A'),
    ));
}

add_shortcode('tcb_foh_orders', 'tcb_render_foh_portal');

function tcb_render_foh_portal() {
    $defaults = tcb_get_email_defaults();
    $logo_url = get_option('tcb_email_logo_url', $defaults['logo_url']);

    ob_start();
    ?>
    <style>
      .tcb-foh { --g:#176b3b; --g2:#0d4d2b; --a:#76c84b; --bg:#edf7df; --ink:#272329; --mut:#5d655d; --line:rgba(39,35,41,.14); font-family:Inter,system-ui,-apple-system,sans-serif; color:var(--ink); max-width:1180px; margin:24px auto; padding:0 14px; }
      .tcb-foh * { box-sizing:border-box; }
      .tcb-foh-card { background:#fff; border:1px solid var(--line); border-radius:20px; padding:32px 26px; box-shadow:0 18px 48px rgba(23,107,59,.10); }
      .tcb-foh-lock { max-width:420px; margin:30px auto; text-align:center; }
      .tcb-foh-lock img { width:160px; max-width:100%; height:auto; margin:0 auto 18px; display:block; }
      .tcb-foh-lock h2 { margin:0 0 8px; font-size:24px; color:var(--g); }
      .tcb-foh-lock p { margin:0 0 22px; color:var(--mut); font-size:14px; }
      .tcb-foh-pin-input { width:100%; padding:14px 16px; border:2px solid var(--line); border-radius:12px; font-size:20px; font-weight:700; text-align:center; letter-spacing:.25em; margin-bottom:14px; }
      .tcb-foh-pin-input:focus { border-color:var(--g); outline:none; }
      .tcb-foh-btn { display:inline-flex; align-items:center; justify-content:center; padding:12px 20px; border-radius:999px; border:1px solid transparent; font-size:14px; font-weight:700; cursor:pointer; transition:.2s ease; }
      .tcb-foh-btn--primary { background:var(--g); color:#fff; width:100%; }
      .tcb-foh-btn--primary:hover { background:var(--g2); }
      .tcb-foh-btn--ghost { background:#fff; color:var(--ink); border-color:var(--line); padding:9px 15px; font-size:13px; }
      .tcb-foh-btn--ghost:hover { border-color:var(--g); color:var(--g); }
      .tcb-foh-err { color:#b32d2e; font-size:13px; font-weight:700; margin-top:12px; min-height:20px; }

      .tcb-foh-top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:16px; padding-bottom:18px; border-bottom:1px solid var(--line); margin-bottom:20px; }
      .tcb-foh-brand { display:flex; align-items:center; gap:14px; }
      .tcb-foh-brand img { width:120px; height:auto; display:block; }
      .tcb-foh-brand h2 { margin:0; font-size:22px; color:var(--g); }
      .tcb-foh-brand small { display:block; color:var(--mut); font-size:12px; }
      .tcb-foh-top-actions { display:flex; flex-wrap:wrap; gap:8px; }

      .tcb-foh-stats { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:20px; }
      .tcb-foh-stat { background:var(--bg); border:1px solid rgba(23,107,59,.16); border-radius:14px; padding:16px 18px; }
      .tcb-foh-stat span { display:block; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.08em; color:var(--g); }
      .tcb-foh-stat strong { display:block; font-size:28px; margin-top:4px; color:var(--ink); line-height:1.1; }

      .tcb-foh-controls { display:grid; grid-template-columns:1.4fr 1fr 1fr; gap:10px; margin-bottom:18px; }
      .tcb-foh-field { width:100%; padding:11px 14px; border:1px solid var(--line); border-radius:10px; font:inherit; font-size:14px; background:#fff; }

      .tcb-foh-table-wrap { overflow-x:auto; border:1px solid var(--line); border-radius:14px; }
      .tcb-foh-table { width:100%; border-collapse:collapse; font-size:14px; min-width:780px; }
      .tcb-foh-table th { background:#f7faf4; color:var(--g); text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.06em; padding:12px 14px; border-bottom:1px solid var(--line); }
      .tcb-foh-table td { padding:13px 14px; border-bottom:1px solid #eef2ec; vertical-align:top; }
      .tcb-foh-table tr:last-child td { border-bottom:0; }
      .tcb-badge { display:inline-block; padding:4px 9px; border-radius:999px; font-size:11px; font-weight:800; }
      .tcb-badge--paid { background:#e6f6ea; color:#176b3b; }
      .tcb-badge--pending { background:#fef3c7; color:#92400e; }
      .tcb-badge--failed { background:#fee2e2; color:#991b1b; }
      .tcb-note-box { margin-top:6px; padding:7px 10px; background:#fffbeb; border-left:3px solid #d97706; border-radius:6px; font-size:12px; color:#78350f; }
      .tcb-foh-empty { text-align:center; padding:32px 16px; color:var(--mut); }

      @media(max-width:760px) {
        .tcb-foh-card { padding:20px 16px; }
        .tcb-foh-stats, .tcb-foh-controls { grid-template-columns:1fr; }
      }
      @media print {
        .tcb-foh-top-actions, .tcb-foh-controls { display:none !important; }
        .tcb-foh-card { border:0; box-shadow:none; padding:0; }
      }
    </style>

    <div class="tcb-foh" id="tcb-foh-root">
      <!-- PIN Lock View -->
      <div class="tcb-foh-card tcb-foh-lock" id="tcb-foh-lock">
        <?php if (!empty($logo_url)) : ?>
          <img src="<?php echo esc_url($logo_url); ?>" alt="The Cycle Bistro">
        <?php endif; ?>
        <h2>FOH Orders Portal</h2>
        <p>Enter the staff PIN code to view active catering reservations and pickup times.</p>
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
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-refresh">Refresh</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" onclick="window.print()">Print List</button>
            <button type="button" class="tcb-foh-btn tcb-foh-btn--ghost" id="tcb-foh-logout">Lock</button>
          </div>
        </div>

        <div class="tcb-foh-stats">
          <div class="tcb-foh-stat"><span>Confirmed Paid Orders</span><strong id="tcb-stat-orders">0</strong></div>
          <div class="tcb-foh-stat"><span>Confirmed Total Sets</span><strong id="tcb-stat-sets">0</strong></div>
          <div class="tcb-foh-stat"><span>Showing in List</span><strong id="tcb-stat-visible">0</strong></div>
        </div>

        <div class="tcb-foh-controls">
          <input type="search" id="tcb-foh-search" class="tcb-foh-field" placeholder="Search name, phone, order ref, or notes...">
          <select id="tcb-foh-date-filter" class="tcb-foh-field">
            <option value="">All Pickup Dates</option>
          </select>
          <select id="tcb-foh-status-filter" class="tcb-foh-field">
            <option value="paid">Paid / Confirmed Only</option>
            <option value="all">All Statuses (Incl. Pending)</option>
          </select>
        </div>

        <div class="tcb-foh-table-wrap">
          <table class="tcb-foh-table">
            <thead>
              <tr>
                <th>Pickup Date &amp; Time</th>
                <th>Order Ref &amp; Item</th>
                <th>Customer &amp; Contact</th>
                <th>Qty</th>
                <th>Total</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="tcb-foh-tbody"></tbody>
          </table>
        </div>
      </div>
    </div>

    <script>
    (function(){
      'use strict';
      var ajaxUrl   = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
      var storageKey = 'tcb_foh_token_v1';

      var lockBox   = document.getElementById('tcb-foh-lock');
      var appBox    = document.getElementById('tcb-foh-app');
      var pinForm   = document.getElementById('tcb-foh-pin-form');
      var pinInput  = document.getElementById('tcb-foh-pin-input');
      var unlockBtn = document.getElementById('tcb-foh-unlock-btn');
      var errEl     = document.getElementById('tcb-foh-err');

      var tbody     = document.getElementById('tcb-foh-tbody');
      var searchEl  = document.getElementById('tcb-foh-search');
      var dateEl    = document.getElementById('tcb-foh-date-filter');
      var statusEl  = document.getElementById('tcb-foh-status-filter');
      var syncedEl  = document.getElementById('tcb-foh-synced');

      var statOrders  = document.getElementById('tcb-stat-orders');
      var statSets    = document.getElementById('tcb-stat-sets');
      var statVisible = document.getElementById('tcb-stat-visible');

      var allOrders = [];

      function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function(m) {
          return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
        });
      }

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
        dates.sort(function(a,b){ return a.raw.localeCompare(b.raw); });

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
        var q = (searchEl.value || '').toLowerCase().trim();
        var dFilter = dateEl.value;
        var sFilter = statusEl.value;

        var paidOrders = 0;
        var paidSets = 0;
        allOrders.forEach(function(o){
          if (o.is_paid) {
            paidOrders++;
            paidSets += parseInt(o.sets, 10) || 0;
          }
        });
        statOrders.textContent = paidOrders;
        statSets.textContent = paidSets;

        var filtered = allOrders.filter(function(o){
          if (sFilter === 'paid' && !o.is_paid) return false;
          if (dFilter && o.pickup_raw !== dFilter) return false;
          if (q) {
            var hay = (o.order_ref + ' ' + o.customer_name + ' ' + o.customer_phone + ' ' + o.customer_email + ' ' + o.notes + ' ' + o.item_name).toLowerCase();
            if (hay.indexOf(q) === -1) return false;
          }
          return true;
        });

        statVisible.textContent = filtered.length;

        if (!filtered.length) {
          tbody.innerHTML = '<tr><td colspan="6" class="tcb-foh-empty">No matching orders found.</td></tr>';
          return;
        }

        tbody.innerHTML = filtered.map(function(o){
          var badgeClass = o.is_paid ? 'tcb-badge--paid' : (o.status.indexOf('Pending') !== -1 ? 'tcb-badge--pending' : 'tcb-badge--failed');
          var noteHtml = o.notes ? '<div class="tcb-note-box"><strong>Note:</strong> ' + esc(o.notes) + '</div>' : '';
          var phoneClean = o.customer_phone.replace(/[^+\d]/g, '');
          var phoneLink = phoneClean ? '<a href="tel:' + esc(phoneClean) + '" style="color:#176b3b;font-weight:700;text-decoration:none;">' + esc(o.customer_phone) + '</a>' : esc(o.customer_phone);

          return '<tr>' +
            '<td><strong style="color:#176b3b;font-size:15px;">' + esc(o.pickup_date) + '</strong><br><span style="font-weight:700;">' + esc(o.pickup_time) + '</span></td>' +
            '<td><strong>' + esc(o.order_ref) + '</strong><br><span style="color:#5d655d;">' + esc(o.item_name) + '</span><br><small style="color:#888;">Placed: ' + esc(o.order_date) + '</small></td>' +
            '<td><strong>' + esc(o.customer_name) + '</strong><br>' + phoneLink + '<br><small style="color:#5d655d;">' + esc(o.customer_email) + '</small>' + noteHtml + '</td>' +
            '<td><strong style="font-size:17px;">' + esc(o.sets) + '</strong></td>' +
            '<td><strong>AED ' + esc(o.amount) + '</strong>' + (o.promo_code ? '<br><small style="color:#176b3b;">Code: ' + esc(o.promo_code) + '</small>' : '') + '</td>' +
            '<td><span class="tcb-badge ' + badgeClass + '">' + esc(o.status) + '</span></td>' +
          '</tr>';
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
              allOrders = res.data.orders || [];
              syncedEl.textContent = 'Last synced: ' + res.data.synced;
              lockBox.style.display = 'none';
              appBox.style.display = 'block';
              populateDateFilter();
              renderOrders();
            } else {
              sessionStorage.removeItem(storageKey);
              lockBox.style.display = 'block';
              appBox.style.display = 'none';
              if (!isAuto) errEl.textContent = res.data || 'Incorrect PIN.';
            }
          })
          .catch(function(){
            unlockBtn.textContent = 'Unlock Orders';
            unlockBtn.disabled = false;
            if (!isAuto) errEl.textContent = 'Connection error. Please try again.';
          });
      }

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

      document.getElementById('tcb-foh-logout').addEventListener('click', function(){
        sessionStorage.removeItem(storageKey);
        pinInput.value = '';
        errEl.textContent = '';
        appBox.style.display = 'none';
        lockBox.style.display = 'block';
      });

      searchEl.addEventListener('input', renderOrders);
      dateEl.addEventListener('change', renderOrders);
      statusEl.addEventListener('change', renderOrders);

      var savedToken = sessionStorage.getItem(storageKey);
      if (savedToken) {
        fetchOrders({ token: savedToken }, true);
      }
    }());
    </script>
    <?php
    return ob_get_clean();
}
