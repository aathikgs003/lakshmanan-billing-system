<?php
/**
 * Plugin Name: Lakshmanan Jewel Works - Billing System
 * Description: Complete jewellery billing: Old gold receipt, Multi-advance tracking, Multi-item final billing with Stone Weight, New Direct Sale (cash -> multi-item) billing, Beautiful Success Panels with Print & WhatsApp buttons. Use shortcode [ljw_billing]
 * Version: 9.11.0
 * Author: Lakshmanan Jewel Works
 */

if (!defined('ABSPATH')) exit;

define('LJW_URL', plugin_dir_url(__FILE__));
define('LJW_PATH', plugin_dir_path(__FILE__));
define('LJW_VER', '9.17.0');

/* =========================================================
   HELPERS
========================================================= */
function ljw_num_post($key, $default = 0) { return isset($_POST[$key]) ? floatval($_POST[$key]) : $default; }
function ljw_str_post($key, $default = '') { return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : $default; }
function ljw_money($v) { return '₹' . number_format((float)$v, 2); }
function ljw_weight($v) { return number_format((float)$v, 3) . ' g'; }

function ljw_bill_url($bill_id, $type = 'full') {
    $base = home_url('/?ljw_bill=' . intval($bill_id));
    if ($type === 'receipt') $base .= '&ljw_receipt=1';
    if ($type === 'tag')     $base .= '&ljw_tag=1';
    return $base;
}
function ljw_advance_url($adv_id) {
    return home_url('/?ljw_advance=' . intval($adv_id));
}
function ljw_qr_image_url($data, $size = 200) {
    return 'https://api.qrserver.com/v1/create-qr-code/?size=' . intval($size) . 'x' . intval($size) . '&data=' . rawurlencode($data);
}
function ljw_order_statuses() {
    return [
        'received'      => ['label' => 'Old Gold Received',   'color' => '#6E7B8B', 'icon' => '📥'],
        'advance_phase' => ['label' => 'Advance Collection',  'color' => '#2E86AB', 'icon' => '💰'],
        'in_progress'   => ['label' => 'Making In Progress',  'color' => '#B8860B', 'icon' => '🛠️'],
        'quality_check' => ['label' => 'Quality Check',       'color' => '#6B4C9A', 'icon' => '🔍'],
        'ready'         => ['label' => 'Ready for Delivery',  'color' => '#1F4B3F', 'icon' => '✅'],
        'delivered'     => ['label' => 'Delivered',           'color' => '#4A0E18', 'icon' => '🎉'],
        'settled'       => ['label' => 'Delivered & Fully Settled', 'color' => '#0F5132', 'icon' => '💯'],
    ];
}
function ljw_status_meta($status) {
    $all = ljw_order_statuses();
    return $all[$status] ?? $all['received'];
}
function ljw_status_step_index($status) {
    $order = array_keys(ljw_order_statuses());
    $i = array_search($status, $order, true);
    return $i === false ? 0 : $i;
}
function ljw_num_to_words_inr($number) {
    $number = (float)$number;
    $rupees = floor($number);
    $paise  = round(($number - $rupees) * 100);

    $words = ['', 'One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten',
              'Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens  = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];

    if ($rupees == 0) return 'Zero Rupees Only';

    $convert = function($n) use (&$convert, $words, $tens) {
        if ($n == 0) return '';
        if ($n < 20) return $words[$n];
        if ($n < 100) return $tens[intval($n/10)] . ($n%10 ? ' ' . $words[$n%10] : '');
        if ($n < 1000) return $words[intval($n/100)] . ' Hundred' . ($n%100 ? ' ' . $convert($n%100) : '');
        return '';
    };

    $result = '';
    if ($rupees >= 10000000) { $result .= $convert(intval($rupees/10000000)) . ' Crore '; $rupees %= 10000000; }
    if ($rupees >= 100000)   { $result .= $convert(intval($rupees/100000))   . ' Lakh ';  $rupees %= 100000; }
    if ($rupees >= 1000)     { $result .= $convert(intval($rupees/1000))     . ' Thousand '; $rupees %= 1000; }
    if ($rupees > 0)         { $result .= $convert($rupees); }

    $result = trim($result) . ' Rupees';
    if ($paise > 0) $result .= ' and ' . $convert($paise) . ' Paise';
    return $result . ' Only';
}

/* =========================================================
   TABLES
========================================================= */
register_activation_hook(__FILE__, 'ljw_create_tables');
function ljw_create_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();

    $rates  = $wpdb->prefix . 'ljw_rates';
    $bills  = $wpdb->prefix . 'ljw_bills';
    $adv    = $wpdb->prefix . 'ljw_advances';
    $items  = $wpdb->prefix . 'ljw_bill_items';

    $sql1 = "CREATE TABLE $rates (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        metal_type VARCHAR(20) NOT NULL,
        rate DECIMAL(12,2) NOT NULL,
        area VARCHAR(100) DEFAULT 'Madurai',
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY metal_type (metal_type),
        KEY updated_at (updated_at)
    ) $charset;";

    $sql2 = "CREATE TABLE $bills (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        bill_no VARCHAR(50) NOT NULL,
        bill_phase VARCHAR(20) NOT NULL DEFAULT 'old_gold',
        customer_name VARCHAR(150) NOT NULL,
        customer_phone VARCHAR(15) DEFAULT '',
        customer_village VARCHAR(150) DEFAULT '',
        old_weight DECIMAL(12,3) DEFAULT 0,
        old_purity DECIMAL(6,2) DEFAULT 0,
        pure_weight DECIMAL(12,3) DEFAULT 0,
        weight_916 DECIMAL(12,3) DEFAULT 0,
        stone_weight DECIMAL(12,3) DEFAULT 0,
        net_916 DECIMAL(12,3) DEFAULT 0,
        items_total_weight DECIMAL(12,3) DEFAULT 0,
        items_total_stone DECIMAL(12,3) DEFAULT 0,
        items_total_wastage_weight DECIMAL(12,3) DEFAULT 0,
        items_total_final_weight DECIMAL(12,3) DEFAULT 0,
        items_total_gold_amount DECIMAL(12,2) DEFAULT 0,
        items_total_work_charge DECIMAL(12,2) DEFAULT 0,
        items_total_amount DECIMAL(12,2) DEFAULT 0,
        work_charge_mode VARCHAR(10) NOT NULL DEFAULT 'cash',
        work_charge_gold_weight DECIMAL(12,3) DEFAULT 0,
        work_charge_gold_source VARCHAR(20) NOT NULL DEFAULT 'old_advance',
        work_charge_paid_direct TINYINT(1) NOT NULL DEFAULT 0,
        work_charge_paid_direct_amount DECIMAL(12,2) DEFAULT 0,
        gold_rate_final DECIMAL(12,2) DEFAULT 0,
        grand_total DECIMAL(12,2) DEFAULT 0,
        advance_total DECIMAL(12,2) DEFAULT 0,
        advance_gold_weight DECIMAL(12,3) DEFAULT 0,
        advance_value_today DECIMAL(12,2) DEFAULT 0,
        discount_amount DECIMAL(12,2) DEFAULT 0,
        balance_amount DECIMAL(12,2) DEFAULT 0,
        excess_paid_direct TINYINT(1) NOT NULL DEFAULT 0,
        excess_paid_direct_amount DECIMAL(12,2) DEFAULT 0,
        excess_paid_direct_mode VARCHAR(10) NOT NULL DEFAULT 'cash',
        applied_credit_id BIGINT(20) UNSIGNED DEFAULT NULL,
        applied_credit_weight DECIMAL(12,3) DEFAULT 0,
        payment_mode VARCHAR(30) DEFAULT 'Cash',
        payment_ref_number VARCHAR(100) DEFAULT '',
        payment_proof_image TEXT,
        order_status VARCHAR(20) NOT NULL DEFAULT 'received',
        expected_delivery DATE DEFAULT NULL,
        bill_date DATE,
        final_bill_date DATE DEFAULT NULL,
        delivered_at DATETIME DEFAULT NULL,
        settled_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY bill_no (bill_no),
        KEY order_status (order_status),
        KEY customer_phone (customer_phone)
    ) $charset;";

    $sql3 = "CREATE TABLE $adv (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        bill_id BIGINT(20) UNSIGNED NOT NULL,
        bill_no VARCHAR(50) NOT NULL,
        receipt_no VARCHAR(50) DEFAULT '',
        adv_date DATE DEFAULT NULL,
        adv_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        adv_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        gold_bought DECIMAL(12,3) NOT NULL DEFAULT 0,
        payment_mode VARCHAR(30) DEFAULT 'Cash',
        payment_ref_number VARCHAR(100) DEFAULT '',
        payment_proof_image TEXT,
        note VARCHAR(255) DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY bill_id (bill_id),
        KEY bill_no (bill_no),
        KEY receipt_no (receipt_no)
    ) $charset;";

    $sql4 = "CREATE TABLE $items (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        bill_id BIGINT(20) UNSIGNED NOT NULL,
        bill_no VARCHAR(50) NOT NULL,
        item_name VARCHAR(100) NOT NULL,
        item_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        stone_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        net_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        wastage_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        wastage_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        final_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        gold_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        gold_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        work_charge DECIMAL(12,2) NOT NULL DEFAULT 0,
        item_total DECIMAL(12,2) NOT NULL DEFAULT 0,
        discount_pct DECIMAL(6,2) DEFAULT 0,
        item_image TEXT,
        item_test_image TEXT,
        note VARCHAR(255) DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY bill_id (bill_id),
        KEY bill_no (bill_no)
    ) $charset;";

    $item_master = $wpdb->prefix . 'ljw_item_master';
    $sql5 = "CREATE TABLE $item_master (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        item_name VARCHAR(150) NOT NULL,
        item_image TEXT,
        created_at DATETIME NOT NULL,
        updated_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY item_name (item_name)
    ) $charset;";

    $bal_pay = $wpdb->prefix . 'ljw_balance_payments';
    $sql6 = "CREATE TABLE $bal_pay (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        bill_id BIGINT(20) UNSIGNED NOT NULL,
        bill_no VARCHAR(50) NOT NULL,
        receipt_no VARCHAR(50) DEFAULT '',
        payment_date DATE DEFAULT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        payment_mode VARCHAR(30) DEFAULT 'Cash',
        payment_ref_number VARCHAR(100) DEFAULT '',
        payment_proof_image TEXT,
        note VARCHAR(255) DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY bill_id (bill_id),
        KEY bill_no (bill_no)
    ) $charset;";

    /* =====================================================
       GOLD CREDITS
       When a final bill closes with an EXCESS (customer's old
       gold + advance gold value is more than the new items
       cost -> balance_amount is negative), that excess is
       stored here as a reusable "gold credit" tied to the
       customer's phone number. One row per source bill
       (kept in sync every time that bill is re-finalised).
    ===================================================== */
    $credits = $wpdb->prefix . 'ljw_gold_credits';
    $sql7 = "CREATE TABLE $credits (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        source_bill_id BIGINT(20) UNSIGNED NOT NULL,
        source_bill_no VARCHAR(50) NOT NULL,
        customer_phone VARCHAR(15) DEFAULT '',
        customer_name VARCHAR(150) DEFAULT '',
        credit_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        credit_value DECIMAL(12,2) NOT NULL DEFAULT 0,
        rate_used DECIMAL(12,2) NOT NULL DEFAULT 0,
        used_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        returned_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        remaining_weight DECIMAL(12,3) NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        updated_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY source_bill_id (source_bill_id),
        KEY customer_phone (customer_phone),
        KEY status (status)
    ) $charset;";

    /* Ledger: every time a gold credit is applied to a new bill */
    $credit_use = $wpdb->prefix . 'ljw_gold_credit_usage';
    $sql8 = "CREATE TABLE $credit_use (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        credit_id BIGINT(20) UNSIGNED NOT NULL,
        source_bill_id BIGINT(20) UNSIGNED NOT NULL,
        used_bill_id BIGINT(20) UNSIGNED NOT NULL,
        used_bill_no VARCHAR(50) NOT NULL,
        weight_used DECIMAL(12,3) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY credit_id (credit_id),
        KEY used_bill_id (used_bill_id)
    ) $charset;";

    /* Ledger: every time a gold credit is handed back to the customer directly
       (cash or physical gold), instead of being applied to a future order. */
    $credit_returns = $wpdb->prefix . 'ljw_gold_credit_returns';
    $sql9 = "CREATE TABLE $credit_returns (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        credit_id BIGINT(20) UNSIGNED NOT NULL,
        source_bill_id BIGINT(20) UNSIGNED NOT NULL,
        weight_returned DECIMAL(12,3) NOT NULL DEFAULT 0,
        amount_returned DECIMAL(12,2) NOT NULL DEFAULT 0,
        return_mode VARCHAR(10) NOT NULL DEFAULT 'cash',
        note VARCHAR(255) DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY credit_id (credit_id),
        KEY source_bill_id (source_bill_id)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql1);
    dbDelta($sql2);
    dbDelta($sql3);
    dbDelta($sql4);
    dbDelta($sql5);
    dbDelta($sql6);
    dbDelta($sql7);
    dbDelta($sql8);
    dbDelta($sql9);

    $u = wp_upload_dir();
    if (!file_exists($u['basedir'] . '/ljw-orders')) wp_mkdir_p($u['basedir'] . '/ljw-orders');

    update_option('ljw_db_version', LJW_VER);
}

add_action('plugins_loaded', 'ljw_maybe_upgrade_db');
function ljw_maybe_upgrade_db() {
    $installed_ver = get_option('ljw_db_version', '0');
    if (version_compare($installed_ver, LJW_VER, '<')) {
        ljw_create_tables();
        ljw_drop_removed_columns();
    }
}

/* =========================================================
   REMOVE OLD/RETIRED COLUMNS
   The "Customer Order Image" upload (Tab 1) was removed —
   this drops its now-unused order_image column from existing
   sites. Safe to run repeatedly: checks the column exists first.
========================================================= */
function ljw_drop_removed_columns() {
    global $wpdb;
    $bills = $wpdb->prefix . 'ljw_bills';
    $col_exists = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'order_image'",
        DB_NAME, $bills
    ));
    if ((int)$col_exists > 0) {
        $wpdb->query("ALTER TABLE $bills DROP COLUMN order_image");
    }
}

/* =========================================================
   ASSETS
========================================================= */
add_action('wp_enqueue_scripts', function () {
    global $post;
    if (is_a($post, 'WP_Post') && has_shortcode($post->post_content ?? '', 'ljw_billing')) {
        wp_enqueue_script('jquery');
        wp_enqueue_style('ljw-fonts',
            'https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Noto+Sans+Tamil:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@500;600&family=Playfair+Display:wght@600;700;800&family=Great+Vibes&family=Cinzel:wght@600;700;800&display=swap'
        );
    }
});


/* =========================================================
   LOAD OTHER PLUGIN FILES (AJAX handlers + Frontend/Admin)
========================================================= */
require_once LJW_PATH . 'includes/ljw-ajax-handlers.php';
require_once LJW_PATH . 'includes/ljw-frontend-admin.php';
require_once LJW_PATH . 'includes/ljw-item-master.php';
require_once LJW_PATH . 'includes/ljw-poster-generator.php';
