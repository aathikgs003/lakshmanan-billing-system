<?php
/**
 * Lakshmanan Jewel Works - Billing System
 * File 4: Item Master (reusable item photos)
 *
 * Lets the shop set a photo once per item type (Chain, Kamal, Ring, etc.)
 * That photo is then auto-picked whenever the same item name is used in
 * Final Billing (Tab 3) or New Sale / Direct Billing (Tab 4), on any bill.
 *
 * Loaded automatically by the main plugin file - do not activate separately.
 */

if (!defined('ABSPATH')) exit;

/* =========================================================
   AJAX: GET ITEM MASTER LIST (name + image for every known item)
========================================================= */
add_action('wp_ajax_ljw_get_item_master', 'ljw_get_item_master');
add_action('wp_ajax_nopriv_ljw_get_item_master', 'ljw_get_item_master');
function ljw_get_item_master() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $rows = $wpdb->get_results("SELECT id, item_name, item_image FROM {$wpdb->prefix}ljw_item_master ORDER BY item_name ASC");
    wp_send_json_success(['items' => $rows]);
}

/* =========================================================
   AJAX: SAVE / UPDATE ONE ITEM MASTER ENTRY
   Called automatically the first time a photo is uploaded for an
   item name that isn't in the master list yet (or to replace an
   existing item's default photo).
========================================================= */
add_action('wp_ajax_ljw_save_item_master_item', 'ljw_save_item_master_item');
add_action('wp_ajax_nopriv_ljw_save_item_master_item', 'ljw_save_item_master_item');
function ljw_save_item_master_item() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $tbl  = $wpdb->prefix . 'ljw_item_master';
    $name = ljw_str_post('item_name');
    $img  = esc_url_raw(ljw_str_post('item_image'));

    if ($name === '') wp_send_json_error(['msg' => 'Item name required']);
    if ($img === '')  wp_send_json_error(['msg' => 'Image required']);

    $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM $tbl WHERE item_name=%s", $name));

    if ($existing) {
        $wpdb->update($tbl, [
            'item_image' => $img,
            'updated_at' => current_time('mysql'),
        ], ['id' => $existing->id]);
        wp_send_json_success(['msg' => 'Item photo updated', 'id' => (int)$existing->id, 'item_name' => $name, 'item_image' => $img]);
    }

    $ok = $wpdb->insert($tbl, [
        'item_name'  => $name,
        'item_image' => $img,
        'created_at' => current_time('mysql'),
    ]);
    if (!$ok) wp_send_json_error(['msg' => $wpdb->last_error ?: 'DB error']);

    wp_send_json_success(['msg' => 'Item photo saved for future bills', 'id' => (int)$wpdb->insert_id, 'item_name' => $name, 'item_image' => $img]);
}

/* =========================================================
   AJAX: DELETE AN ITEM MASTER ENTRY (admin only)
========================================================= */
add_action('wp_ajax_ljw_delete_item_master_item', 'ljw_delete_item_master_item');
function ljw_delete_item_master_item() {
    check_ajax_referer('ljw_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg' => 'Not allowed']);
    global $wpdb;
    $id = intval($_POST['id'] ?? 0);
    if ($id <= 0) wp_send_json_error(['msg' => 'Invalid']);
    $wpdb->delete($wpdb->prefix . 'ljw_item_master', ['id' => $id], ['%d']);
    wp_send_json_success(['msg' => 'Item removed from master list']);
}
