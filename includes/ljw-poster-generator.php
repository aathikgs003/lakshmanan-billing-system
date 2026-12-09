<?php
/**
 * Lakshmanan Jewel Works - Billing System
 * File 5: Poster Generator (Daily Gold/Silver Rate Poster)
 *
 * Lets the shop pick items from the Item Master (Tab: Poster), and generates
 * a premium ornate poster (client side, HTML5 canvas) with today's rate,
 * date, shop name, address & WhatsApp number — a fresh look every day.
 *
 * Only two tiny settings (shop details + last used poster items) are stored
 * server side, in wp_options — everything else reuses tables/endpoints that
 * already exist in this plugin (ljw_rates, ljw_item_master, ljw_upload_image).
 *
 * Loaded automatically by the main plugin file - do not activate separately.
 */

if (!defined('ABSPATH')) exit;

define('LJW_POSTER_OPT', 'ljw_poster_settings');

/* =========================================================
   AJAX: GET POSTER SETTINGS (shop name / address / phone)
========================================================= */
add_action('wp_ajax_ljw_get_poster_settings', 'ljw_get_poster_settings');
add_action('wp_ajax_nopriv_ljw_get_poster_settings', 'ljw_get_poster_settings');
function ljw_get_poster_settings() {
    check_ajax_referer('ljw_nonce', 'nonce');
    $defaults = [
        'shop_name_ta' => 'லெட்சுமணன் ஜுவல் ஒர்க்ஸ்',
        'shop_name_en' => 'LAKSHMANAN JEWEL WORKS',
        'address'      => 'Chithambara Nadar Street, Avudayanoor.',
        'phone'        => '9486337947',
    ];
    $saved = get_option(LJW_POSTER_OPT, []);
    if (!is_array($saved)) $saved = [];
    wp_send_json_success(array_merge($defaults, $saved));
}

/* =========================================================
   AJAX: SAVE POSTER SETTINGS
========================================================= */
add_action('wp_ajax_ljw_save_poster_settings', 'ljw_save_poster_settings');
add_action('wp_ajax_nopriv_ljw_save_poster_settings', 'ljw_save_poster_settings');
function ljw_save_poster_settings() {
    check_ajax_referer('ljw_nonce', 'nonce');
    $data = [
        'shop_name_ta' => ljw_str_post('shop_name_ta'),
        'shop_name_en' => ljw_str_post('shop_name_en'),
        'address'      => ljw_str_post('address'),
        'phone'        => preg_replace('/[^0-9]/', '', ljw_str_post('phone')),
    ];
    update_option(LJW_POSTER_OPT, $data, false);
    wp_send_json_success(['msg' => 'Poster details saved', 'settings' => $data]);
}
