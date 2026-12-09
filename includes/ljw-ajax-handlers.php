<?php
/**
 * Lakshmanan Jewel Works - Billing System
 * File 2 of 3: AJAX Handlers
 * (All backend AJAX endpoints: rates, image upload, order status,
 *  QR lookup, customer lookup, search, load bill, save bill/advance/final bill)
 *
 * Loaded automatically by the main plugin file - do not activate separately.
 */

if (!defined('ABSPATH')) exit;

/* =========================================================
   AJAX: RATES
========================================================= */
add_action('wp_ajax_ljw_save_rate', 'ljw_save_rate');
add_action('wp_ajax_nopriv_ljw_save_rate', 'ljw_save_rate');
function ljw_save_rate() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $metal = ljw_str_post('metal');
    $rate  = ljw_num_post('rate');
    $area  = ljw_str_post('area', 'Madurai');
    if (!in_array($metal, ['gold','silver'], true) || $rate <= 0) wp_send_json_error(['msg'=>'Invalid rate']);
    $ok = $wpdb->insert($wpdb->prefix.'ljw_rates', ['metal_type'=>$metal,'rate'=>$rate,'area'=>$area,'updated_at'=>current_time('mysql')]);
    if (!$ok) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
    wp_send_json_success(['msg'=>ucfirst($metal).' rate saved','time'=>current_time('d M Y, h:i:s A')]);
}
add_action('wp_ajax_ljw_get_rates', 'ljw_get_rates');
add_action('wp_ajax_nopriv_ljw_get_rates', 'ljw_get_rates');
function ljw_get_rates() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $tbl = $wpdb->prefix.'ljw_rates';
    wp_send_json_success([
        'gold'   => $wpdb->get_row("SELECT * FROM $tbl WHERE metal_type='gold' ORDER BY updated_at DESC LIMIT 1"),
        'silver' => $wpdb->get_row("SELECT * FROM $tbl WHERE metal_type='silver' ORDER BY updated_at DESC LIMIT 1"),
    ]);
}

/* =========================================================
   AJAX: IMAGE UPLOAD
========================================================= */
add_action('wp_ajax_ljw_upload_image', 'ljw_upload_image');
add_action('wp_ajax_nopriv_ljw_upload_image', 'ljw_upload_image');
function ljw_upload_image() {
    check_ajax_referer('ljw_nonce', 'nonce');
    if (empty($_FILES['order_image'])) wp_send_json_error(['msg'=>'No file uploaded']);
    $file = $_FILES['order_image'];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','webp','gif'], true)) wp_send_json_error(['msg'=>'Only JPG/PNG/WEBP/GIF allowed']);
    if ($file['size'] > 5*1024*1024) wp_send_json_error(['msg'=>'Max 5MB']);
    $u = wp_upload_dir();
    $dir = $u['basedir'].'/ljw-orders';
    $url = $u['baseurl'].'/ljw-orders';
    if (!file_exists($dir)) wp_mkdir_p($dir);
    $name = 'order_'.time().'_'.wp_generate_password(6,false).'.'.$ext;
    if (move_uploaded_file($file['tmp_name'], $dir.'/'.$name)) {
        wp_send_json_success(['url'=>$url.'/'.$name,'msg'=>'Uploaded']);
    }
    wp_send_json_error(['msg'=>'Upload failed']);
}

/* =========================================================
   AJAX: ORDER STATUS
========================================================= */
add_action('wp_ajax_ljw_update_order_status', 'ljw_update_order_status');
function ljw_update_order_status() {
    check_ajax_referer('ljw_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg'=>'Not allowed']);
    global $wpdb;
    $bill_id = intval($_POST['bill_id'] ?? 0);
    $status  = ljw_str_post('status');
    if ($bill_id <= 0 || !array_key_exists($status, ljw_order_statuses())) wp_send_json_error(['msg'=>'Invalid']);
    $data = ['order_status'=>$status,'updated_at'=>current_time('mysql')];
    if ($status === 'delivered') $data['delivered_at'] = current_time('mysql');
    if ($status === 'settled') {
        $existing = $wpdb->get_row($wpdb->prepare("SELECT delivered_at, settled_at FROM {$wpdb->prefix}ljw_bills WHERE id=%d", $bill_id));
        $now = current_time('mysql');
        if (empty($existing->delivered_at)) $data['delivered_at'] = $now;
        if (empty($existing->settled_at))   $data['settled_at']   = $now;
    }
    $ok = $wpdb->update($wpdb->prefix.'ljw_bills', $data, ['id'=>$bill_id]);
    if ($ok === false) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'Failed']);
    $m = ljw_status_meta($status);
    wp_send_json_success(['msg'=>'Status: '.$m['label'],'label'=>$m['label']]);
}

/* =========================================================
   AJAX: MARK ORDER AS DELIVERED
   Used by: Delivered button on the public Bill page, and on the
   Final Billing (Tab 3) / New Sale (Tab 4) success panels.
   Sets order_status='delivered' and stamps delivered_at in DB.
========================================================= */
add_action('wp_ajax_ljw_mark_delivered', 'ljw_mark_delivered');
add_action('wp_ajax_nopriv_ljw_mark_delivered', 'ljw_mark_delivered');
function ljw_mark_delivered() {
    check_ajax_referer('ljw_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg'=>'Not allowed']);
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $bill_id  = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid bill']);

    $bill = $wpdb->get_row($wpdb->prepare("SELECT id, order_status, delivered_at, settled_at, balance_amount FROM $bill_tbl WHERE id=%d", $bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Bill not found']);

    // Already delivered or settled - just return the existing timestamps, don't overwrite them
    if (in_array($bill->order_status, ['delivered','settled'], true) && !empty($bill->delivered_at)) {
        wp_send_json_success([
            'msg'                 => 'Already marked Delivered',
            'already'             => true,
            'order_status'        => $bill->order_status,
            'delivered_at'        => $bill->delivered_at,
            'delivered_at_display'=> date_i18n('d M Y, h:i A', strtotime($bill->delivered_at)),
            'settled_at'          => $bill->settled_at,
            'settled_at_display'  => $bill->settled_at ? date_i18n('d M Y, h:i A', strtotime($bill->settled_at)) : '',
        ]);
    }

    $now = current_time('mysql');
    // If there's no balance pending at the moment of delivery, mark fully settled right away —
    // delivered_at and settled_at get the SAME timestamp in that case.
    $fully_settled_now = ((float)$bill->balance_amount <= 0.004);
    $new_status = $fully_settled_now ? 'settled' : 'delivered';
    $upd = [
        'order_status' => $new_status,
        'delivered_at' => $now,
        'updated_at'   => $now,
    ];
    if ($fully_settled_now) $upd['settled_at'] = $now;
    $ok = $wpdb->update($bill_tbl, $upd, ['id' => $bill_id]);

    if ($ok === false) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'Failed to update']);

    wp_send_json_success([
        'msg'                  => $new_status === 'settled' ? '🎉 Order Delivered & Fully Settled!' : '🎉 Order marked as Delivered!',
        'already'              => false,
        'order_status'         => $new_status,
        'delivered_at'         => $now,
        'delivered_at_display' => date_i18n('d M Y, h:i A', strtotime($now)),
        'settled_at'           => $fully_settled_now ? $now : '',
        'settled_at_display'   => $fully_settled_now ? date_i18n('d M Y, h:i A', strtotime($now)) : '',
    ]);
}

/* =========================================================
   AJAX: ADD BALANCE COLLECTION (Post-Delivery Payment)
   Used when a bill was Delivered but balance amount was still
   pending — customer pays it off across multiple dates. Each
   payment here reduces balance_amount; once it reaches 0 the
   bill flips to order_status = 'settled'.
========================================================= */
add_action('wp_ajax_ljw_add_balance_payment', 'ljw_add_balance_payment');
add_action('wp_ajax_nopriv_ljw_add_balance_payment', 'ljw_add_balance_payment');
function ljw_add_balance_payment() {
    check_ajax_referer('ljw_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg'=>'Not allowed']);
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $bp_tbl   = $wpdb->prefix.'ljw_balance_payments';

    $bill_id = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid bill']);
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d", $bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Bill not found']);

    $amt = ljw_num_post('amount');
    $disc = ljw_num_post('discountAmount');
    if ($amt <= 0 && $disc <= 0) wp_send_json_error(['msg'=>'Enter an amount received and/or a discount']);
    if ($amt < 0) $amt = 0;
    if ($disc < 0) $disc = 0;

    $cur_bal = (float)$bill->balance_amount;
    if ($cur_bal <= 0.004) wp_send_json_error(['msg'=>'This bill has no pending balance']);
    $total_reduction = $amt + $disc;
    if ($total_reduction > $cur_bal + 0.004) wp_send_json_error(['msg'=>'Amount + Discount cannot exceed pending balance of ₹'.number_format($cur_bal,2)]);

    $pay_count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $bp_tbl WHERE bill_id=%d", $bill_id));
    $rcpt_no = $bill->bill_no . '-BP' . str_pad((string)($pay_count+1), 2, '0', STR_PAD_LEFT);

    $ok = $wpdb->insert($bp_tbl, [
        'bill_id'             => $bill_id,
        'bill_no'             => $bill->bill_no,
        'receipt_no'          => $rcpt_no,
        'payment_date'        => ljw_str_post('paymentDate', current_time('Y-m-d')) ?: current_time('Y-m-d'),
        'amount'              => $amt,
        'discount_amount'     => $disc,
        'payment_mode'        => ljw_str_post('paymentMode', 'Cash'),
        'payment_ref_number'  => ljw_str_post('paymentRefNumber'),
        'payment_proof_image' => esc_url_raw(ljw_str_post('paymentProofImage')),
        'note'                => ljw_str_post('note'),
        'created_at'          => current_time('mysql'),
    ]);
    if (!$ok) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
    $pay_id = (int)$wpdb->insert_id;

    $new_bal = $cur_bal - $total_reduction;
    $now = current_time('mysql');
    $upd = ['balance_amount'=>$new_bal,'updated_at'=>$now];
    if ($disc > 0) $upd['discount_amount'] = (float)$bill->discount_amount + $disc; // keep the bill's overall discount total in sync
    $now_settled = false;
    if ($new_bal <= 0.004 && $bill->order_status === 'delivered') {
        $upd['order_status'] = 'settled';
        $upd['settled_at']   = $now; // stamped at the actual moment of full settlement, which may be later than delivered_at
        $now_settled = true;
    }
    $wpdb->update($bill_tbl, $upd, ['id'=>$bill_id]);

    $msg = '✅ Balance payment of ₹'.number_format($amt,2).' recorded!';
    if ($disc > 0) $msg = '✅ Recorded: ₹'.number_format($amt,2).' received + ₹'.number_format($disc,2).' discount!';

    wp_send_json_success([
        'msg'          => $msg,
        'payment_id'   => $pay_id,
        'receipt_no'   => $rcpt_no,
        'new_balance'  => $new_bal,
        'discount_amount' => $disc,
        'settled'      => $now_settled,
        'settled_at'         => $now_settled ? $now : '',
        'settled_at_display' => $now_settled ? date_i18n('d M Y, h:i A', strtotime($now)) : '',
    ]);
}

/* =========================================================
   AJAX: DELETE BALANCE COLLECTION (correction)
========================================================= */
add_action('wp_ajax_ljw_delete_balance_payment', 'ljw_delete_balance_payment');
add_action('wp_ajax_nopriv_ljw_delete_balance_payment', 'ljw_delete_balance_payment');
function ljw_delete_balance_payment() {
    check_ajax_referer('ljw_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg'=>'Not allowed']);
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $bp_tbl   = $wpdb->prefix.'ljw_balance_payments';

    $pay_id = intval($_POST['payment_id'] ?? 0);
    if ($pay_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $pay = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bp_tbl WHERE id=%d", $pay_id));
    if (!$pay) wp_send_json_error(['msg'=>'Payment not found']);
    $bill_id = (int)$pay->bill_id;
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d", $bill_id));

    $wpdb->delete($bp_tbl, ['id'=>$pay_id], ['%d']);

    if ($bill) {
        $pay_disc = (float)($pay->discount_amount ?? 0);
        $new_bal = (float)$bill->balance_amount + (float)$pay->amount + $pay_disc;
        $upd = ['balance_amount'=>$new_bal,'updated_at'=>current_time('mysql')];
        if ($pay_disc > 0) $upd['discount_amount'] = max(0, (float)$bill->discount_amount - $pay_disc); // undo the discount this entry had added
        if ($bill->order_status === 'settled' && $new_bal > 0.004) {
            $upd['order_status'] = 'delivered';
            $upd['settled_at']   = null;
        }
        $wpdb->update($bill_tbl, $upd, ['id'=>$bill_id]);
    }

    wp_send_json_success([
        'msg' => 'Balance payment deleted from database',
    ]);
}


add_action('wp_ajax_ljw_lookup_bill_by_id', 'ljw_lookup_bill_by_id');
function ljw_lookup_bill_by_id() {
    check_ajax_referer('ljw_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg'=>'Not allowed']);
    global $wpdb;
    $bill_id = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $bill = $wpdb->get_row($wpdb->prepare("SELECT id,bill_no,bill_phase,customer_name,customer_phone,order_status,balance_amount FROM {$wpdb->prefix}ljw_bills WHERE id=%d",$bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Not found']);
    wp_send_json_success(['bill'=>$bill]);
}

/* =========================================================
   AJAX: CUSTOMER LOOKUP
========================================================= */
add_action('wp_ajax_ljw_lookup_customer', 'ljw_lookup_customer');
add_action('wp_ajax_nopriv_ljw_lookup_customer', 'ljw_lookup_customer');
function ljw_lookup_customer() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $phone = ljw_str_post('phone');
    if (strlen($phone) !== 10) wp_send_json_error(['msg'=>'Invalid phone']);
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $tv = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $bill_tbl WHERE customer_phone=%s",$phone));
    $gold_credits = ljw_get_active_gold_credits($phone);
    if ($tv === 0) { wp_send_json_success(['found'=>false,'gold_credits'=>$gold_credits]); return; }
    $pt = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(balance_amount),0) FROM $bill_tbl WHERE customer_phone=%s AND balance_amount>0",$phone));
    $recent = $wpdb->get_results($wpdb->prepare("SELECT id,bill_no,bill_phase,bill_date,customer_name,customer_village,grand_total,balance_amount,order_status FROM $bill_tbl WHERE customer_phone=%s ORDER BY created_at DESC LIMIT 5",$phone));
    wp_send_json_success(['found'=>true,'total_visits'=>$tv,'pending_total'=>$pt,'recent'=>$recent,'gold_credits'=>$gold_credits]);
}

/* =========================================================
   GOLD CREDIT HELPERS
   A "gold credit" is created whenever a final bill closes
   with an excess (customer's old-gold + advance gold value
   is more than the new items cost). It can be applied, in
   full or in part, to a future order for the same phone
   number - reducing the customer's amount to collect / gold
   to give on that future order, and reducing the remaining
   credit on the original bill accordingly.
========================================================= */

/**
 * Active (usable) gold credits for a phone number, oldest first.
 */
function ljw_get_active_gold_credits($phone) {
    global $wpdb;
    $phone = trim((string)$phone);
    if ($phone === '') return [];
    $credits_tbl = $wpdb->prefix.'ljw_gold_credits';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, source_bill_id, source_bill_no, credit_weight, rate_used, remaining_weight, created_at
         FROM $credits_tbl
         WHERE customer_phone=%s AND status='active' AND remaining_weight > 0.0009
         ORDER BY created_at ASC",
        $phone
    ));
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'                => (int)$r->id,
            'source_bill_id'    => (int)$r->source_bill_id,
            'source_bill_no'    => $r->source_bill_no,
            'remaining_weight'  => (float)$r->remaining_weight,
            'rate_used'         => (float)$r->rate_used,
            'estimated_value'   => (float)$r->remaining_weight * (float)$r->rate_used,
            'created_at'        => $r->created_at,
        ];
    }
    return $out;
}

/**
 * Keep a bill's gold-credit row in sync with its current
 * balance_amount. Called every time a final bill is (re)saved.
 * One credit row per source bill (UNIQUE source_bill_id) so
 * re-finalising the same bill safely adjusts the existing
 * credit instead of creating duplicates, without losing track
 * of any portion of it that has already been used elsewhere.
 */
function ljw_sync_gold_credit_for_bill($bill_id, $bill_no, $phone, $name, $balance_amount, $gold_rate) {
    global $wpdb;
    $credits_tbl = $wpdb->prefix.'ljw_gold_credits';
    $now = current_time('mysql');

    $excess_value  = ((float)$balance_amount < 0) ? abs((float)$balance_amount) : 0.0;
    $excess_weight = ($gold_rate > 0 && $excess_value > 0) ? round($excess_value / $gold_rate, 3) : 0.0;

    $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM $credits_tbl WHERE source_bill_id=%d", $bill_id));

    if (!$existing) {
        if ($excess_weight <= 0) return; // nothing to record
        $wpdb->insert($credits_tbl, [
            'source_bill_id'   => $bill_id,
            'source_bill_no'   => $bill_no,
            'customer_phone'   => $phone,
            'customer_name'    => $name,
            'credit_weight'    => $excess_weight,
            'credit_value'     => $excess_value,
            'rate_used'        => $gold_rate,
            'used_weight'      => 0,
            'remaining_weight' => $excess_weight,
            'status'           => 'active',
            'created_at'       => $now,
        ]);
        return;
    }

    // Already-used portion is tracked explicitly, so it's preserved
    // no matter how many times this final bill gets re-saved.
    $used_weight     = (float)$existing->used_weight;
    $new_remaining   = max(0, round($excess_weight - $used_weight, 3));
    $status          = $new_remaining > 0.0009 ? 'active' : ($used_weight > 0 ? 'used' : 'cancelled');

    $wpdb->update($credits_tbl, [
        'customer_phone'   => $phone,
        'customer_name'    => $name,
        'credit_weight'    => $excess_weight,
        'credit_value'     => $excess_value,
        'rate_used'        => $gold_rate,
        'remaining_weight' => $new_remaining,
        'status'           => $status,
        'updated_at'       => $now,
    ], ['id' => $existing->id]);
}

/**
 * Apply (consume) a gold credit onto a newly created bill.
 * Returns the actual weight applied (may be less than requested
 * if the credit doesn't have enough remaining), or 0 if nothing
 * could be applied.
 */
function ljw_apply_gold_credit($credit_id, $phone, $requested_weight, $used_bill_id, $used_bill_no) {
    global $wpdb;
    $credit_id = (int)$credit_id;
    $requested_weight = (float)$requested_weight;
    if ($credit_id <= 0 || $requested_weight <= 0) return 0.0;

    $credits_tbl = $wpdb->prefix.'ljw_gold_credits';
    $usage_tbl   = $wpdb->prefix.'ljw_gold_credit_usage';

    // Lock the row within the caller's transaction to prevent double-spend.
    $credit = $wpdb->get_row($wpdb->prepare("SELECT * FROM $credits_tbl WHERE id=%d AND customer_phone=%s FOR UPDATE", $credit_id, $phone));
    if (!$credit || $credit->status !== 'active') return 0.0;

    $actual = min($requested_weight, (float)$credit->remaining_weight);
    $actual = round($actual, 3);
    if ($actual <= 0) return 0.0;

    $new_used      = round((float)$credit->used_weight + $actual, 3);
    $new_remaining = max(0, round((float)$credit->remaining_weight - $actual, 3));
    $new_status    = $new_remaining > 0.0009 ? 'active' : 'used';

    $wpdb->update($credits_tbl, [
        'used_weight'      => $new_used,
        'remaining_weight' => $new_remaining,
        'status'           => $new_status,
        'updated_at'       => current_time('mysql'),
    ], ['id' => $credit->id]);

    $wpdb->insert($usage_tbl, [
        'credit_id'      => $credit->id,
        'source_bill_id' => $credit->source_bill_id,
        'used_bill_id'   => $used_bill_id,
        'used_bill_no'   => $used_bill_no,
        'weight_used'    => $actual,
        'created_at'     => current_time('mysql'),
    ]);

    return $actual;
}

/* =========================================================
   AJAX: RETURN GOLD CREDIT DIRECTLY TO CUSTOMER
   Staff-only. Used when the customer's excess (gold credit) is
   handed back to them directly — as cash or as physical gold —
   instead of being carried forward to their next order. Works
   from the View Bill page AND from the Gold Credit history page.
   Supports partial returns (weight can be less than remaining).
========================================================= */
add_action('wp_ajax_ljw_return_gold_credit', 'ljw_return_gold_credit');
function ljw_return_gold_credit() {
    check_ajax_referer('ljw_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error(['msg' => 'Not allowed']);
    global $wpdb;

    $credit_id = intval($_POST['credit_id'] ?? 0);
    $weight    = ljw_num_post('weight');
    $mode      = ljw_str_post('mode', 'cash');
    $mode      = in_array($mode, ['cash', 'gold'], true) ? $mode : 'cash';
    $note      = ljw_str_post('note');

    if ($credit_id <= 0 || $weight <= 0) wp_send_json_error(['msg' => 'Valid weight venum']);

    $credits_tbl = $wpdb->prefix . 'ljw_gold_credits';
    $returns_tbl = $wpdb->prefix . 'ljw_gold_credit_returns';

    $credit = $wpdb->get_row($wpdb->prepare("SELECT * FROM $credits_tbl WHERE id=%d FOR UPDATE", $credit_id));
    if (!$credit) wp_send_json_error(['msg' => 'Gold credit not found']);
    if ((float)$credit->remaining_weight <= 0.0009) wp_send_json_error(['msg' => 'Indha credit-la remaining balance illa']);

    $actual = min($weight, (float)$credit->remaining_weight);
    $actual = round($actual, 3);
    if ($actual <= 0) wp_send_json_error(['msg' => 'Invalid weight']);

    $amount = round($actual * (float)$credit->rate_used, 2);

    $new_returned  = round((float)$credit->returned_weight + $actual, 3);
    $new_remaining = max(0, round((float)$credit->remaining_weight - $actual, 3));
    $new_status    = $new_remaining > 0.0009 ? $credit->status : 'returned';

    $wpdb->update($credits_tbl, [
        'returned_weight'  => $new_returned,
        'remaining_weight' => $new_remaining,
        'status'           => $new_status,
        'updated_at'       => current_time('mysql'),
    ], ['id' => $credit->id]);

    $wpdb->insert($returns_tbl, [
        'credit_id'       => $credit->id,
        'source_bill_id'  => $credit->source_bill_id,
        'weight_returned' => $actual,
        'amount_returned' => $amount,
        'return_mode'     => $mode,
        'note'            => $note,
        'created_at'      => current_time('mysql'),
    ]);

    wp_send_json_success([
        'weight_returned'  => $actual,
        'amount_returned'  => $amount,
        'remaining_weight' => $new_remaining,
        'status'           => $new_status,
    ]);
}

/* =========================================================
   AJAX: CUSTOMER FULL PROFILE (Name + Phone -> everything)
   Used by the "Customer Detail" tab: shows every bill for the
   customer, every item bought in each bill (name/weight/amount)
   and the total outstanding balance across all their bills.
========================================================= */
add_action('wp_ajax_ljw_customer_full_profile', 'ljw_customer_full_profile');
add_action('wp_ajax_nopriv_ljw_customer_full_profile', 'ljw_customer_full_profile');
function ljw_customer_full_profile() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;

    $phone = ljw_str_post('phone');
    $name  = ljw_str_post('name');
    if ($phone === '' && $name === '') {
        wp_send_json_error(['msg' => 'Customer name or phone number podunga']);
    }

    $bill_tbl = $wpdb->prefix . 'ljw_bills';
    $item_tbl = $wpdb->prefix . 'ljw_bill_items';
    $adv_tbl  = $wpdb->prefix . 'ljw_advances';

    $where  = [];
    $params = [];
    if ($phone !== '') { $where[] = 'customer_phone = %s';   $params[] = $phone; }
    if ($name  !== '') { $where[] = 'customer_name LIKE %s'; $params[] = '%' . $wpdb->esc_like($name) . '%'; }

    $sql = "SELECT * FROM $bill_tbl WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $bills = $wpdb->get_results($wpdb->prepare($sql, $params));

    if (!$bills) {
        wp_send_json_success(['found' => false]);
    }

    $out_bills   = [];
    $grand_sum   = 0.0;
    $advance_sum = 0.0;
    $balance_sum = 0.0;
    $item_count  = 0;
    $weight_sum  = 0.0;

    foreach ($bills as $b) {
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT item_name, item_weight, stone_weight, net_weight, wastage_weight, final_weight, gold_amount, work_charge, item_total, item_image
             FROM $item_tbl WHERE bill_id = %d ORDER BY id ASC",
            $b->id
        ));
        $advances = $wpdb->get_results($wpdb->prepare(
            "SELECT adv_date, adv_amount, gold_bought, payment_mode FROM $adv_tbl WHERE bill_id = %d ORDER BY id ASC",
            $b->id
        ));

        $out_bills[] = [
            'id'                 => (int)$b->id,
            'bill_no'            => $b->bill_no,
            'bill_phase'         => $b->bill_phase,
            'bill_date'          => $b->bill_date,
            'final_bill_date'    => $b->final_bill_date,
            'order_status'       => $b->order_status,
            'customer_village'   => $b->customer_village,
            'old_weight'         => $b->old_weight,
            'net_916'            => $b->net_916,
            'items_total_final_weight' => $b->items_total_final_weight,
            'grand_total'        => $b->grand_total,
            'advance_total'      => $b->advance_total,
            'balance_amount'     => $b->balance_amount,
            'items'              => $items,
            'advances'           => $advances,
            'view_url'           => ljw_bill_url($b->id),
        ];

        $grand_sum   += (float)$b->grand_total;
        $advance_sum += (float)$b->advance_total;
        $balance_sum += (float)$b->balance_amount;
        $item_count  += count($items);
        foreach ($items as $it) { $weight_sum += (float)$it->final_weight; }
    }

    // Gold Credit history for this customer: every credit ever created from
    // one of their bills' excess, plus the full usage ledger (which bill it
    // was applied to and exactly when) — so Tab 5 shows staff/customer
    // precisely where an "excess amount" ended up being used.
    $credits_tbl = $wpdb->prefix . 'ljw_gold_credits';
    $usage_tbl   = $wpdb->prefix . 'ljw_gold_credit_usage';
    $out_credits = [];
    $cust_phone_for_credits = $bills[0]->customer_phone;
    if ($cust_phone_for_credits) {
        $credits = $wpdb->get_results($wpdb->prepare(
            "SELECT id, source_bill_id, source_bill_no, credit_weight, credit_value, used_weight, remaining_weight, status, created_at
             FROM $credits_tbl WHERE customer_phone=%s ORDER BY created_at DESC",
            $cust_phone_for_credits
        ));
        foreach ($credits as $c) {
            $usage = $wpdb->get_results($wpdb->prepare(
                "SELECT used_bill_id, used_bill_no, weight_used, created_at FROM $usage_tbl WHERE credit_id=%d ORDER BY created_at ASC",
                (int)$c->id
            ));
            $out_usage = [];
            foreach ($usage as $u) {
                $out_usage[] = [
                    'used_bill_id' => (int)$u->used_bill_id,
                    'used_bill_no' => $u->used_bill_no,
                    'weight_used'  => (float)$u->weight_used,
                    'used_at'      => $u->created_at,
                    'view_url'     => ljw_bill_url((int)$u->used_bill_id),
                ];
            }
            $out_credits[] = [
                'id'               => (int)$c->id,
                'source_bill_id'   => (int)$c->source_bill_id,
                'source_bill_no'   => $c->source_bill_no,
                'source_view_url'  => ljw_bill_url((int)$c->source_bill_id),
                'credit_weight'    => (float)$c->credit_weight,
                'credit_value'     => (float)$c->credit_value,
                'used_weight'      => (float)$c->used_weight,
                'remaining_weight' => (float)$c->remaining_weight,
                'status'           => $c->status,
                'created_at'       => $c->created_at,
                'usage'            => $out_usage,
            ];
        }
    }

    wp_send_json_success([
        'found'            => true,
        'customer_name'    => $bills[0]->customer_name,
        'customer_phone'   => $bills[0]->customer_phone,
        'customer_village' => $bills[0]->customer_village,
        'total_bills'      => count($bills),
        'total_items'      => $item_count,
        'total_weight'     => $weight_sum,
        'grand_total_sum'  => $grand_sum,
        'advance_sum'      => $advance_sum,
        'balance_sum'      => $balance_sum,
        'bills'            => $out_bills,
        'gold_credits'     => $out_credits,
    ]);
}

/* =========================================================
   AJAX: GET ALL CUSTOMERS (Tab 5 - "All Customers" button)
   Returns one row per unique phone number - name/village taken
   from that customer's most recent bill - so Tab 5 can show a
   clickable list. Clicking a row fills Name+Phone and searches.
========================================================= */
add_action('wp_ajax_ljw_get_all_customers', 'ljw_get_all_customers');
add_action('wp_ajax_nopriv_ljw_get_all_customers', 'ljw_get_all_customers');
function ljw_get_all_customers() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl = $wpdb->prefix . 'ljw_bills';

    $rows = $wpdb->get_results(
        "SELECT b.customer_phone, b.customer_name, b.customer_village,
                t.bill_count, b.created_at AS last_bill_at
         FROM $bill_tbl b
         INNER JOIN (
             SELECT customer_phone, MAX(id) AS max_id, COUNT(*) AS bill_count
             FROM $bill_tbl
             WHERE customer_phone <> ''
             GROUP BY customer_phone
         ) t ON b.id = t.max_id
         ORDER BY b.customer_name ASC"
    );

    wp_send_json_success(['customers' => $rows]);
}

/* =========================================================
   AJAX: SEARCH BILLS
========================================================= */
add_action('wp_ajax_ljw_search_bills', 'ljw_search_bills');
add_action('wp_ajax_nopriv_ljw_search_bills', 'ljw_search_bills');
function ljw_search_bills() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $q = ljw_str_post('query');
    if (strlen($q) < 2) wp_send_json_error(['msg'=>'Type at least 2 chars']);
    $like = '%'.$wpdb->esc_like($q).'%';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id,bill_no,bill_phase,customer_name,customer_phone,customer_village,old_weight,net_916,gold_rate_final,grand_total,advance_total,balance_amount,order_status,bill_date,applied_credit_id,applied_credit_weight FROM {$wpdb->prefix}ljw_bills WHERE (customer_name LIKE %s OR customer_phone LIKE %s OR bill_no LIKE %s) AND order_status NOT IN ('delivered','settled') AND bill_phase != 'direct' ORDER BY created_at DESC LIMIT 10",
        $like, $like, $like
    ));
    wp_send_json_success(['bills'=>$rows]);
}

/* =========================================================
   AJAX: LOAD BILL
========================================================= */
add_action('wp_ajax_ljw_load_bill', 'ljw_load_bill');
add_action('wp_ajax_nopriv_ljw_load_bill', 'ljw_load_bill');
function ljw_load_bill() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_id = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_bills WHERE id=%d",$bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Not found']);
    $advances = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_advances WHERE bill_id=%d ORDER BY id ASC",$bill_id));
    $items    = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_bill_items WHERE bill_id=%d ORDER BY id ASC",$bill_id));
    wp_send_json_success(['bill'=>$bill,'advances'=>$advances,'items'=>$items]);
}

/* =========================================================
   AJAX: SAVE NEW BILL (Phase 1: Old Gold Receipt)
========================================================= */
add_action('wp_ajax_ljw_save_new_bill', 'ljw_save_new_bill');
add_action('wp_ajax_nopriv_ljw_save_new_bill', 'ljw_save_new_bill');
function ljw_save_new_bill() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $adv_tbl  = $wpdb->prefix.'ljw_advances';

    $cn = ljw_str_post('custName');
    if ($cn === '') wp_send_json_error(['msg'=>'Customer name required']);

    do {
        $bill_no = 'LJW'.date('Ymd').rand(1000,9999);
        $ex = $wpdb->get_var($wpdb->prepare("SELECT id FROM $bill_tbl WHERE bill_no=%s",$bill_no));
    } while ($ex);

    $ow = ljw_num_post('oldWeight');
    $op = ljw_num_post('oldPurity');
    $pw = $ow * ($op/100);
    $w9 = $pw > 0 ? $pw/0.916 : 0;
    $sw = ljw_num_post('stoneWeight');
    $n9 = $w9 - $sw;

    $wpdb->query('START TRANSACTION');
    $ins = $wpdb->insert($bill_tbl, [
        'bill_no'          => $bill_no,
        'bill_phase'       => 'old_gold',
        'customer_name'    => $cn,
        'customer_phone'   => ljw_str_post('custPhone'),
        'customer_village' => ljw_str_post('custVillage'),
        'old_weight'       => $ow,
        'old_purity'       => $op,
        'pure_weight'      => $pw,
        'weight_916'       => $w9,
        'stone_weight'     => $sw,
        'net_916'          => $n9,
        'order_status'     => 'received',
        'expected_delivery'=> (($ed=ljw_str_post('expectedDelivery'))!=='')?$ed:null,
        'bill_date'        => ljw_str_post('billDate', current_time('Y-m-d')),
        'created_at'       => current_time('mysql'),
    ]);

    if (!$ins) {
        $wpdb->query('ROLLBACK');
        wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
    }

    $bill_id = (int)$wpdb->insert_id;

    // Initial advances
    $advances = [];
    if (!empty($_POST['advances'])) {
        $advances = json_decode(stripslashes($_POST['advances']), true);
        if (!is_array($advances)) $advances = [];
    }

    $adv_tot = 0; $adv_gold = 0;
    $first_adv_id = 0;
    $advCount = 1;
    foreach ($advances as $a) {
        $amt = floatval($a['amount'] ?? 0);
        if ($amt <= 0) continue;
        $rate = floatval($a['rate'] ?? 0);
        $gb   = $rate > 0 ? $amt/$rate : 0;
        $adv_tot += $amt; $adv_gold += $gb;

        // String conversion logic safe for PHP 7+
        $rcpt_no = $bill_no . '-A' . str_pad((string)$advCount, 2, '0', STR_PAD_LEFT);
        $advCount++;

        $ok = $wpdb->insert($adv_tbl, [
            'bill_id'             => $bill_id,
            'bill_no'             => $bill_no,
            'receipt_no'          => $rcpt_no,
            'adv_date'            => sanitize_text_field($a['date'] ?? '') ?: null,
            'adv_amount'          => $amt,
            'adv_rate'            => $rate,
            'gold_bought'         => $gb,
            'payment_mode'        => sanitize_text_field($a['payment_mode'] ?? 'Cash'),
            'payment_ref_number'  => sanitize_text_field($a['payment_ref_number'] ?? ''),
            'payment_proof_image' => esc_url_raw($a['payment_proof_image'] ?? ''),
            'note'                => sanitize_text_field($a['note'] ?? ''),
            'created_at'          => current_time('mysql'),
        ]);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
        }
        if (!$first_adv_id) $first_adv_id = (int)$wpdb->insert_id;
    }

    $wpdb->update($bill_tbl, [
        'advance_total'       => $adv_tot,
        'advance_gold_weight' => $adv_gold,
        'order_status'        => $adv_tot > 0 ? 'advance_phase' : 'received',
    ], ['id'=>$bill_id]);

    // Apply a previously-earned gold credit (excess from an earlier
    // bill for the same customer), if the staff chose to use one.
    $applied_credit_weight = 0.0;
    $apply_credit_id = intval($_POST['applyCreditId'] ?? 0);
    $apply_credit_weight = ljw_num_post('applyCreditWeight');
    $cust_phone = ljw_str_post('custPhone');
    if ($apply_credit_id > 0 && $apply_credit_weight > 0 && $cust_phone !== '') {
        $applied_credit_weight = ljw_apply_gold_credit($apply_credit_id, $cust_phone, $apply_credit_weight, $bill_id, $bill_no);
        if ($applied_credit_weight > 0) {
            $wpdb->update($bill_tbl, [
                'applied_credit_id'     => $apply_credit_id,
                'applied_credit_weight' => $applied_credit_weight,
            ], ['id'=>$bill_id]);
        }
    }

    $wpdb->query('COMMIT');

    wp_send_json_success([
        'msg'          => 'Bill created!',
        'bill_id'      => $bill_id,
        'bill_no'      => $bill_no,
        'applied_credit_weight' => $applied_credit_weight,
        'receipt_url'  => ljw_bill_url($bill_id, 'receipt'),
        'view_url'     => ljw_bill_url($bill_id),
        'first_adv_id' => $first_adv_id,
        'first_adv_url'=> $first_adv_id ? ljw_advance_url($first_adv_id) : '',
    ]);
}

/* =========================================================
   AJAX: ADD ADVANCE (Phase 2)
========================================================= */
add_action('wp_ajax_ljw_add_advance', 'ljw_add_advance');
add_action('wp_ajax_nopriv_ljw_add_advance', 'ljw_add_advance');
function ljw_add_advance() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $adv_tbl  = $wpdb->prefix.'ljw_advances';
    $bill_id = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d",$bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Bill not found']);

    $amt = ljw_num_post('advAmount');
    if ($amt <= 0) wp_send_json_error(['msg'=>'Amount must be > 0']);
    $rate = ljw_num_post('advRate');
    $gb   = $rate > 0 ? $amt/$rate : 0;

    $adv_count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $adv_tbl WHERE bill_id=%d", $bill_id));
    $rcpt_no = $bill->bill_no . '-A' . str_pad((string)($adv_count+1), 2, '0', STR_PAD_LEFT);

    $ok = $wpdb->insert($adv_tbl, [
        'bill_id'             => $bill_id,
        'bill_no'             => $bill->bill_no,
        'receipt_no'          => $rcpt_no,
        'adv_date'            => ljw_str_post('advDate', current_time('Y-m-d')) ?: null,
        'adv_amount'          => $amt,
        'adv_rate'            => $rate,
        'gold_bought'         => $gb,
        'payment_mode'        => ljw_str_post('paymentMode', 'Cash'),
        'payment_ref_number'  => ljw_str_post('paymentRefNumber'),
        'payment_proof_image' => esc_url_raw(ljw_str_post('paymentProofImage')),
        'note'                => ljw_str_post('advNote'),
        'created_at'          => current_time('mysql'),
    ]);
    if (!$ok) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
    $adv_id = (int)$wpdb->insert_id;

    $t = $wpdb->get_row($wpdb->prepare("SELECT SUM(adv_amount) as ta, SUM(gold_bought) as tg FROM $adv_tbl WHERE bill_id=%d",$bill_id));
    $new_at = (float)$t->ta; $new_ag = (float)$t->tg;

    $upd = ['advance_total'=>$new_at,'advance_gold_weight'=>$new_ag,'updated_at'=>current_time('mysql')];
    if ($bill->bill_phase === 'final' && $bill->gold_rate_final > 0) {
        $ag = $new_ag + (float)$bill->net_916 + (float)$bill->applied_credit_weight;
        $av = $ag * $bill->gold_rate_final;
        $upd['advance_value_today'] = $av;
        $upd['balance_amount']      = $bill->grand_total - $av - (float)$bill->discount_amount;
    }
    if ($bill->order_status === 'received') $upd['order_status'] = 'advance_phase';

    $wpdb->update($bill_tbl, $upd, ['id'=>$bill_id]);
    if (isset($upd['balance_amount'])) {
        ljw_sync_gold_credit_for_bill($bill_id, $bill->bill_no, $bill->customer_phone, $bill->customer_name, $upd['balance_amount'], $bill->gold_rate_final);
    }

    wp_send_json_success([
        'msg'         => 'Advance ₹'.number_format($amt,2).' added!',
        'adv_id'      => $adv_id,
        'receipt_no'  => $rcpt_no,
        'receipt_url' => ljw_advance_url($adv_id),
        'view_url'    => ljw_bill_url($bill_id),
        'adv_total'   => $new_at,
        'adv_gold'    => $new_ag,
        'gold_bought' => $gb,
        'payment_ref_number'  => ljw_str_post('paymentRefNumber'),
        'payment_proof_image' => esc_url_raw(ljw_str_post('paymentProofImage')),
    ]);
}

/* =========================================================
   AJAX: UPDATE ADVANCE (edit a previously saved advance entry)
========================================================= */
add_action('wp_ajax_ljw_update_advance', 'ljw_update_advance');
add_action('wp_ajax_nopriv_ljw_update_advance', 'ljw_update_advance');
function ljw_update_advance() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $adv_tbl  = $wpdb->prefix.'ljw_advances';

    $adv_id = intval($_POST['adv_id'] ?? 0);
    if ($adv_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $adv = $wpdb->get_row($wpdb->prepare("SELECT * FROM $adv_tbl WHERE id=%d",$adv_id));
    if (!$adv) wp_send_json_error(['msg'=>'Advance not found']);
    $bill_id = (int)$adv->bill_id;
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d",$bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Bill not found']);

    $amt = ljw_num_post('advAmount');
    if ($amt <= 0) wp_send_json_error(['msg'=>'Amount must be > 0']);
    $rate = ljw_num_post('advRate');
    $gb   = $rate > 0 ? $amt/$rate : 0;

    $ok = $wpdb->update($adv_tbl, [
        'adv_date'            => ljw_str_post('advDate', current_time('Y-m-d')) ?: null,
        'adv_amount'          => $amt,
        'adv_rate'            => $rate,
        'gold_bought'         => $gb,
        'payment_mode'        => ljw_str_post('paymentMode', 'Cash'),
        'payment_ref_number'  => ljw_str_post('paymentRefNumber'),
        'payment_proof_image' => esc_url_raw(ljw_str_post('paymentProofImage')),
        'note'                => ljw_str_post('advNote'),
    ], ['id'=>$adv_id]);
    if ($ok === false) wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);

    $t = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(adv_amount),0) as ta, COALESCE(SUM(gold_bought),0) as tg FROM $adv_tbl WHERE bill_id=%d",$bill_id));
    $new_at = (float)$t->ta; $new_ag = (float)$t->tg;

    $upd = ['advance_total'=>$new_at,'advance_gold_weight'=>$new_ag,'updated_at'=>current_time('mysql')];
    if ($bill->bill_phase === 'final' && $bill->gold_rate_final > 0) {
        $ag = $new_ag + (float)$bill->net_916 + (float)$bill->applied_credit_weight;
        $av = $ag * $bill->gold_rate_final;
        $upd['advance_value_today'] = $av;
        $upd['balance_amount']      = $bill->grand_total - $av - (float)$bill->discount_amount;
    }
    $wpdb->update($bill_tbl, $upd, ['id'=>$bill_id]);
    if (isset($upd['balance_amount'])) {
        ljw_sync_gold_credit_for_bill($bill_id, $bill->bill_no, $bill->customer_phone, $bill->customer_name, $upd['balance_amount'], $bill->gold_rate_final);
    }

    wp_send_json_success([
        'msg'         => 'Advance updated in database!',
        'adv_id'      => $adv_id,
        'receipt_no'  => $adv->receipt_no,
        'receipt_url' => ljw_advance_url($adv_id),
        'view_url'    => ljw_bill_url($bill_id),
        'adv_total'   => $new_at,
        'adv_gold'    => $new_ag,
        'gold_bought' => $gb,
    ]);
}

/* =========================================================
   AJAX: DELETE ADVANCE (remove a previously saved advance entry)
========================================================= */
add_action('wp_ajax_ljw_delete_advance', 'ljw_delete_advance');
add_action('wp_ajax_nopriv_ljw_delete_advance', 'ljw_delete_advance');
function ljw_delete_advance() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl = $wpdb->prefix.'ljw_bills';
    $adv_tbl  = $wpdb->prefix.'ljw_advances';

    $adv_id = intval($_POST['adv_id'] ?? 0);
    if ($adv_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $adv = $wpdb->get_row($wpdb->prepare("SELECT * FROM $adv_tbl WHERE id=%d",$adv_id));
    if (!$adv) wp_send_json_error(['msg'=>'Advance not found']);
    $bill_id = (int)$adv->bill_id;
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d",$bill_id));

    $wpdb->delete($adv_tbl, ['id'=>$adv_id], ['%d']);

    $t = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(adv_amount),0) as ta, COALESCE(SUM(gold_bought),0) as tg FROM $adv_tbl WHERE bill_id=%d",$bill_id));
    $new_at = (float)$t->ta; $new_ag = (float)$t->tg;

    if ($bill) {
        $upd = ['advance_total'=>$new_at,'advance_gold_weight'=>$new_ag,'updated_at'=>current_time('mysql')];
        if ($bill->bill_phase === 'final' && $bill->gold_rate_final > 0) {
            $ag = $new_ag + (float)$bill->net_916 + (float)$bill->applied_credit_weight;
            $av = $ag * $bill->gold_rate_final;
            $upd['advance_value_today'] = $av;
            $upd['balance_amount']      = $bill->grand_total - $av - (float)$bill->discount_amount;
        }
        if ($new_at <= 0 && $bill->order_status === 'advance_phase') $upd['order_status'] = 'received';
        $wpdb->update($bill_tbl, $upd, ['id'=>$bill_id]);
        if (isset($upd['balance_amount'])) {
            ljw_sync_gold_credit_for_bill($bill_id, $bill->bill_no, $bill->customer_phone, $bill->customer_name, $upd['balance_amount'], $bill->gold_rate_final);
        }
    }

    wp_send_json_success([
        'msg'       => 'Advance deleted from database',
        'adv_total' => $new_at,
        'adv_gold'  => $new_ag,
    ]);
}

/* =========================================================
   AJAX: SAVE DIRECT SALE BILL (New Tab: Customer gives cash,
   buys new gold jewellery directly - multiple items or one item,
   no old-gold exchange involved)
========================================================= */
add_action('wp_ajax_ljw_save_direct_bill', 'ljw_save_direct_bill');
add_action('wp_ajax_nopriv_ljw_save_direct_bill', 'ljw_save_direct_bill');
function ljw_save_direct_bill() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl  = $wpdb->prefix.'ljw_bills';
    $items_tbl = $wpdb->prefix.'ljw_bill_items';

    $cn = ljw_str_post('custName');
    if ($cn === '') wp_send_json_error(['msg'=>'Customer name required']);

    $gr = ljw_num_post('goldRate');
    if ($gr <= 0) wp_send_json_error(['msg'=>'Gold rate required']);

    $amt_received = ljw_num_post('amountReceived');
    $discount_amount = ljw_num_post('discountAmount');

    // Work Charge Mode: 'cash' (default, added to the bill total same as before)
    // or 'gold' (making charge is recovered as gold weight instead of cash —
    // only meaningful here when an Extra Gold Credit is being applied, since a
    // Direct Sale has no other gold of the customer's to deduct it from).
    $wc_mode = ljw_str_post('workChargeMode', 'cash');
    if (!in_array($wc_mode, ['cash','gold'], true)) $wc_mode = 'cash';

    // When Work Charge Mode = 'gold', staff picks WHERE that gold weight is
    // deducted from: 'old_advance' (default — the existing behaviour, taken
    // off any Extra Gold Credit applied to this sale) or 'item_gold' (taken
    // off the finished items' own gold weight/amount instead — works even
    // when no gold credit is being applied at all).
    $wc_gold_source = ljw_str_post('workChargeGoldSource', 'old_advance');
    if (!in_array($wc_gold_source, ['old_advance','item_gold'], true)) $wc_gold_source = 'old_advance';

    // "Work Charge Paid Direct": making charge (cash/UPI mode) already
    // collected from the customer directly right now — keep it out of
    // Balance to Pay. Only meaningful when Work Charge Mode = 'cash'.
    $wc_paid_direct = intval($_POST['workChargePaidDirect'] ?? 0) === 1;

    $items = [];
    if (!empty($_POST['items'])) {
        $items = json_decode(stripslashes($_POST['items']), true);
        if (!is_array($items)) $items = [];
    }
    if (empty($items)) wp_send_json_error(['msg'=>'At least one item required']);

    // Gold mode: 'item_gold' source works on its own (deducts from the items'
    // own gold), while the default 'old_advance' source still needs an actual
    // gold credit applied on this direct-sale bill to deduct from — a cash
    // sale otherwise has no other gold of the customer's to take it out of.
    $apply_credit_id     = intval($_POST['applyCreditId'] ?? 0);
    $apply_credit_weight = ljw_num_post('applyCreditWeight');
    $effective_wc_mode   = 'cash';
    if ($wc_mode === 'gold') {
        if ($wc_gold_source === 'item_gold') {
            $effective_wc_mode = 'gold';
        } elseif ($apply_credit_id > 0 && $apply_credit_weight > 0) {
            $effective_wc_mode = 'gold';
        }
    }

    // "Excess Paid Direct" option: staff selects this when an excess amount
    // (customer overpaid / gold value exceeds the bill) has ALREADY been
    // handed back to the customer directly right now — either as cash/UPI,
    // or by physically returning the equivalent gold — instead of being
    // converted into a reusable Gold Credit for a future visit.
    $excess_paid_direct = intval($_POST['excessPaidDirect'] ?? 0) === 1;
    $excess_paid_mode    = ljw_str_post('excessPaidDirectMode', 'cash');
    if (!in_array($excess_paid_mode, ['cash','gold'], true)) $excess_paid_mode = 'cash';

    do {
        $bill_no = 'LJW'.date('Ymd').rand(1000,9999);
        $ex = $wpdb->get_var($wpdb->prepare("SELECT id FROM $bill_tbl WHERE bill_no=%s",$bill_no));
    } while ($ex);

    $wpdb->query('START TRANSACTION');

    $ins = $wpdb->insert($bill_tbl, [
        'bill_no'             => $bill_no,
        'bill_phase'          => 'direct',
        'customer_name'       => $cn,
        'customer_phone'      => ljw_str_post('custPhone'),
        'customer_village'    => ljw_str_post('custVillage'),
        'order_status'        => 'in_progress',
        'bill_date'           => ljw_str_post('billDate', current_time('Y-m-d')),
        'final_bill_date'     => current_time('Y-m-d'),
        'gold_rate_final'     => $gr,
        'payment_mode'        => ljw_str_post('paymentMode', 'Cash'),
        'payment_ref_number'  => ljw_str_post('paymentRefNumber'),
        'payment_proof_image' => esc_url_raw(ljw_str_post('paymentProofImage')),
        'created_at'          => current_time('mysql'),
        'updated_at'          => current_time('mysql'),
    ]);
    if (!$ins) {
        $wpdb->query('ROLLBACK');
        wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
    }
    $bill_id = (int)$wpdb->insert_id;

    $tw=0;$ts=0;$tww=0;$tfw=0;$tga=0;$twc=0;$tia=0;
    $saved_count = 0;

    foreach ($items as $item) {
        $nm  = sanitize_text_field($item['name'] ?? 'Item');
        $iw  = floatval($item['weight'] ?? 0);
        $isw = floatval($item['stone_weight'] ?? 0);
        $wpc = floatval($item['wastage_pct'] ?? 0);
        $dp  = floatval($item['discount_pct'] ?? 0);
        $wc  = floatval($item['work_charge'] ?? 0);
        $nt  = sanitize_text_field($item['note'] ?? '');
        $img = esc_url_raw($item['image_url'] ?? '');
        $timg = esc_url_raw($item['test_image_url'] ?? '');
        if ($iw <= 0) continue;

        // Same calculation engine as Final Billing (stone deducted before wastage)
        $net = $iw - $isw;
        $ww  = $net * ($wpc/100);
        $bd  = $net + $ww;
        $fw  = $bd * (1 - $dp/100);
        $ga  = $fw * $gr;
        // Cash mode: work charge is added on top like before.
        // Gold mode: work charge is NOT added here — it gets recovered by
        // reducing the gold-credit weight further down, so the item total
        // shown to the customer is just the gold amount.
        $it  = ($effective_wc_mode === 'gold') ? $ga : ($ga + $wc);

        $tw+=$iw;$ts+=$isw;$tww+=$ww;$tfw+=$fw;$tga+=$ga;$twc+=$wc;$tia+=$it;

        $ok = $wpdb->insert($items_tbl, [
            'bill_id'        => $bill_id,
            'bill_no'        => $bill_no,
            'item_name'      => $nm,
            'item_weight'    => $iw,
            'stone_weight'   => $isw,
            'net_weight'     => $net,
            'wastage_pct'    => $wpc,
            'wastage_weight' => $ww,
            'final_weight'   => $fw,
            'gold_rate'      => $gr,
            'gold_amount'    => $ga,
            'work_charge'    => $wc,
            'item_total'     => $it,
            'discount_pct'   => $dp,
            'item_image'     => $img,
            'item_test_image'=> $timg,
            'note'           => $nt,
            'created_at'     => current_time('mysql'),
        ]);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
        }
        $saved_count++;
    }

    if ($saved_count === 0) {
        $wpdb->query('ROLLBACK');
        wp_send_json_error(['msg'=>'At least one valid item required']);
    }

    // Apply a previously-earned gold credit (excess from an earlier
    // bill for the same customer), if the staff chose to use one.
    $applied_credit_weight = 0.0;
    $applied_credit_value  = 0.0;
    $cust_phone = ljw_str_post('custPhone');
    if ($apply_credit_id > 0 && $apply_credit_weight > 0 && $cust_phone !== '') {
        $applied_credit_weight = ljw_apply_gold_credit($apply_credit_id, $cust_phone, $apply_credit_weight, $bill_id, $bill_no);
        $applied_credit_value  = $applied_credit_weight * $gr; // valued at today's sale rate
    }

    // Work charge recovered as gold: convert the total making charge (₹) into
    // an equivalent gold weight at today's rate, and take it out of the gold
    // credit value the customer is getting — instead of charging it as cash.
    $wc_gold_weight = 0.0;
    if ($effective_wc_mode === 'gold' && $gr > 0 && $twc > 0) {
        if ($wc_gold_source === 'item_gold') {
            $available_item_wt = $gr > 0 ? ($tga / $gr) : 0;
            $wc_gold_weight = min($twc / $gr, $available_item_wt);
            $tia -= $wc_gold_weight * $gr;
        } elseif ($applied_credit_weight > 0) {
            $wc_gold_weight = min($twc / $gr, $applied_credit_weight);
            $applied_credit_value -= $wc_gold_weight * $gr;
        }
    }

    // Work Charge Paid Direct: making charge already collected in cash/UPI
    // right now — keep it out of Balance to Pay. Only applies in cash mode.
    $wc_paid_direct_amt = ($effective_wc_mode === 'cash' && $wc_paid_direct && $twc > 0) ? $twc : 0.0;

    $bal = $tia - $amt_received - $applied_credit_value - $discount_amount - $wc_paid_direct_amt;

    // If staff confirmed the excess was already handed to the customer
    // directly (cash/UPI, right now) — settle the balance to 0 instead of
    // carrying it forward, and do NOT create/keep a Gold Credit for it.
    $excess_paid_amt = 0.0;
    $final_bal = $bal;
    if ($excess_paid_direct && $bal < 0) {
        $excess_paid_amt = abs($bal);
        $final_bal = 0.0;
    }
    // Gold-equivalent weight of the excess, for display purposes only
    // (only meaningful when the staff picked the "gold" hand-over mode).
    $excess_paid_gold_weight = ($excess_paid_amt > 0 && $excess_paid_mode === 'gold' && $gr > 0)
        ? round($excess_paid_amt / $gr, 3) : 0.0;

    $wpdb->update($bill_tbl, [
        'items_total_weight'         => $tw,
        'items_total_stone'          => $ts,
        'items_total_wastage_weight' => $tww,
        'items_total_final_weight'   => $tfw,
        'items_total_gold_amount'    => $tga,
        'items_total_work_charge'    => $twc,
        'items_total_amount'         => $tia,
        'work_charge_mode'           => $effective_wc_mode,
        'work_charge_gold_weight'    => $wc_gold_weight,
        'work_charge_gold_source'    => $wc_gold_source,
        'work_charge_paid_direct'        => $wc_paid_direct_amt > 0 ? 1 : 0,
        'work_charge_paid_direct_amount' => $wc_paid_direct_amt,
        'grand_total'                => $tia,
        'advance_total'              => $amt_received,
        'advance_gold_weight'        => $gr > 0 ? $amt_received / $gr : 0,
        'advance_value_today'        => $amt_received + $applied_credit_value,
        'applied_credit_id'          => $apply_credit_id > 0 ? $apply_credit_id : null,
        'applied_credit_weight'      => $applied_credit_weight,
        'discount_amount'            => $discount_amount,
        'balance_amount'             => $final_bal,
        'excess_paid_direct'         => $excess_paid_amt > 0 ? 1 : 0,
        'excess_paid_direct_amount'  => $excess_paid_amt,
        'excess_paid_direct_mode'    => $excess_paid_amt > 0 ? $excess_paid_mode : 'cash',
        'order_status'               => $final_bal <= 0 ? 'ready' : 'in_progress',
        'updated_at'                 => current_time('mysql'),
    ], ['id'=>$bill_id]);

    // A direct sale can itself end up in excess too (credit gold
    // covers more than the bill) - keep that tracked the same way,
    // UNLESS the excess was already paid directly (then clear/skip it).
    ljw_sync_gold_credit_for_bill($bill_id, $bill_no, $cust_phone, $cn, $excess_paid_amt > 0 ? 0 : $bal, $gr);

    $wpdb->query('COMMIT');

    wp_send_json_success([
        'msg'              => 'Sale bill saved! '.$saved_count.' item(s).',
        'bill_id'          => $bill_id,
        'bill_no'          => $bill_no,
        'grand_total'      => $tia,
        'amount_received'  => $amt_received,
        'discount_amount'  => $discount_amount,
        'applied_credit_weight' => $applied_credit_weight,
        'work_charge_mode'      => $effective_wc_mode,
        'work_charge_gold_weight' => $wc_gold_weight,
        'work_charge_gold_source' => $wc_gold_source,
        'work_charge_paid_direct'        => $wc_paid_direct_amt > 0,
        'work_charge_paid_direct_amount' => $wc_paid_direct_amt,
        'balance'          => $final_bal,
        'excess_paid_direct'        => $excess_paid_amt > 0,
        'excess_paid_direct_amount' => $excess_paid_amt,
        'excess_paid_direct_mode'   => $excess_paid_amt > 0 ? $excess_paid_mode : '',
        'excess_paid_direct_gold_weight' => $excess_paid_gold_weight,
        'view_url'         => ljw_bill_url($bill_id),
        'tag_url'          => ljw_bill_url($bill_id, 'tag'),
    ]);
}

/* =========================================================
   AJAX: SAVE FINAL BILL (Phase 3: Multi-Item with Stone)
========================================================= */
add_action('wp_ajax_ljw_save_final_bill', 'ljw_save_final_bill');
add_action('wp_ajax_nopriv_ljw_save_final_bill', 'ljw_save_final_bill');
function ljw_save_final_bill() {
    check_ajax_referer('ljw_nonce', 'nonce');
    global $wpdb;
    $bill_tbl  = $wpdb->prefix.'ljw_bills';
    $items_tbl = $wpdb->prefix.'ljw_bill_items';
    $adv_tbl   = $wpdb->prefix.'ljw_advances';

    $bill_id = intval($_POST['bill_id'] ?? 0);
    if ($bill_id <= 0) wp_send_json_error(['msg'=>'Invalid']);
    $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM $bill_tbl WHERE id=%d",$bill_id));
    if (!$bill) wp_send_json_error(['msg'=>'Bill not found']);

    $gr = ljw_num_post('goldRateFinal');
    if ($gr <= 0) wp_send_json_error(['msg'=>'Gold rate required']);
    $discount_amount = ljw_num_post('discountAmount');

    // Work Charge Mode: 'cash' (default — making charge added to the bill total,
    // customer pays it in cash/UPI same as before) or 'gold' (making charge is
    // recovered by deducting an equivalent gold weight from the customer's old
    // gold + advance gold, instead of charging cash for it).
    $wc_mode = ljw_str_post('workChargeMode', 'cash');
    if (!in_array($wc_mode, ['cash','gold'], true)) $wc_mode = 'cash';

    // When Work Charge Mode = 'gold', staff picks WHERE that gold weight is
    // deducted from: 'old_advance' (default, existing behaviour — taken off
    // the customer's Old Gold + Advance Gold weight) or 'item_gold' (taken
    // off the finished items' own gold weight/amount instead, so the item
    // gold total itself — and therefore the grand total — is reduced).
    $wc_gold_source = ljw_str_post('workChargeGoldSource', 'old_advance');
    if (!in_array($wc_gold_source, ['old_advance','item_gold'], true)) $wc_gold_source = 'old_advance';

    // "Work Charge Paid Direct": staff checks this when the making charge
    // (cash/UPI mode) has ALREADY been collected from the customer directly,
    // right now — so it should NOT be added again into Balance to Pay.
    // Only meaningful when Work Charge Mode = 'cash'.
    $wc_paid_direct = intval($_POST['workChargePaidDirect'] ?? 0) === 1;

    // "Excess Paid Direct" option: staff selects this when an excess amount
    // (old gold + advance gold value exceeds the finished-items bill) has
    // ALREADY been handed back to the customer directly right now — either
    // as cash/UPI, or by physically returning the equivalent gold — instead
    // of being converted into a reusable Gold Credit.
    $excess_paid_direct = intval($_POST['excessPaidDirect'] ?? 0) === 1;
    $excess_paid_mode    = ljw_str_post('excessPaidDirectMode', 'cash');
    if (!in_array($excess_paid_mode, ['cash','gold'], true)) $excess_paid_mode = 'cash';

    $items = [];
    if (!empty($_POST['items'])) {
        $items = json_decode(stripslashes($_POST['items']), true);
        if (!is_array($items)) $items = [];
    }
    if (empty($items)) wp_send_json_error(['msg'=>'At least one item required']);

    $wpdb->query('START TRANSACTION');
    $wpdb->delete($items_tbl, ['bill_id'=>$bill_id], ['%d']);

    $tw=0;$ts=0;$tww=0;$tfw=0;$tga=0;$twc=0;$tia=0;

    foreach ($items as $item) {
        $nm  = sanitize_text_field($item['name'] ?? 'Item');
        $iw  = floatval($item['weight'] ?? 0);
        $isw = floatval($item['stone_weight'] ?? 0);
        $wp  = floatval($item['wastage_pct'] ?? 0);
        $dp  = floatval($item['discount_pct'] ?? 0);
        $wc  = floatval($item['work_charge'] ?? 0);
        $nt  = sanitize_text_field($item['note'] ?? '');
        $img = esc_url_raw($item['image_url'] ?? '');
        $timg = esc_url_raw($item['test_image_url'] ?? '');
        if ($iw <= 0) continue;

        // Stone weight deducted from item weight before wastage
        $net = $iw - $isw;
        $ww  = $net * ($wp/100);
        $bd  = $net + $ww;
        $fw  = $bd * (1 - $dp/100);
        $ga  = $fw * $gr;
        // Cash mode: work charge added on top like before.
        // Gold mode: work charge is recovered as gold weight from the
        // customer's old gold + advance gold (further down), so it is
        // NOT added here — item total is just the gold amount.
        $it  = ($wc_mode === 'gold') ? $ga : ($ga + $wc);

        $tw+=$iw;$ts+=$isw;$tww+=$ww;$tfw+=$fw;$tga+=$ga;$twc+=$wc;$tia+=$it;

        $ok = $wpdb->insert($items_tbl, [
            'bill_id'        => $bill_id,
            'bill_no'        => $bill->bill_no,
            'item_name'      => $nm,
            'item_weight'    => $iw,
            'stone_weight'   => $isw,
            'net_weight'     => $net,
            'wastage_pct'    => $wp,
            'wastage_weight' => $ww,
            'final_weight'   => $fw,
            'gold_rate'      => $gr,
            'gold_amount'    => $ga,
            'work_charge'    => $wc,
            'item_total'     => $it,
            'discount_pct'   => $dp,
            'item_image'     => $img,
            'item_test_image'=> $timg,
            'note'           => $nt,
            'created_at'     => current_time('mysql'),
        ]);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            wp_send_json_error(['msg'=>$wpdb->last_error ?: 'DB error']);
        }
    }

    $cash_adv_gold   = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(gold_bought),0) FROM $adv_tbl WHERE bill_id=%d",$bill_id));
    $old_gold_net    = (float)$bill->net_916;
    $credit_gold     = (float)$bill->applied_credit_weight; // gold credit carried over from an earlier bill, if applied at order creation
    $ag  = $cash_adv_gold + $old_gold_net + $credit_gold; // old gold + cash-advance gold + carried-over credit gold, all valued at today's final rate

    // Work charge recovered as gold: convert the total making charge (₹) into
    // an equivalent gold weight at today's rate, and take that weight out of
    // the old gold / advance gold before it gets valued — this is the shop's
    // making-charge "cut" taken in gold instead of being billed as cash.
    // Capped at the gold actually available, so it can never go negative.
    $wc_gold_weight = 0.0;
    if ($wc_mode === 'gold' && $gr > 0 && $twc > 0) {
        if ($wc_gold_source === 'item_gold') {
            // Take the making-charge weight off the finished items' own gold
            // instead — reduces items_total_amount (grand total) directly,
            // and leaves the customer's Old Gold + Advance Gold untouched.
            $available_item_wt = $gr > 0 ? ($tga / $gr) : 0;
            $wc_gold_weight = min($twc / $gr, $available_item_wt);
            $tia -= $wc_gold_weight * $gr;
        } else {
            $wc_gold_weight = min($twc / $gr, $ag);
            $ag -= $wc_gold_weight;
        }
    }

    $av  = $ag * $gr;

    // Work Charge Paid Direct: making charge already collected in cash/UPI
    // right now — keep it out of Balance to Pay. Only applies in cash mode.
    $wc_paid_direct_amt = ($wc_mode === 'cash' && $wc_paid_direct && $twc > 0) ? $twc : 0.0;

    $bal = $tia - $av - $discount_amount - $wc_paid_direct_amt;

    // If staff confirmed the excess was already handed to the customer
    // directly (cash/UPI, right now) — settle the balance to 0 instead of
    // carrying it forward, and do NOT create/keep a Gold Credit for it.
    $excess_paid_amt = 0.0;
    $final_bal = $bal;
    if ($excess_paid_direct && $bal < 0) {
        $excess_paid_amt = abs($bal);
        $final_bal = 0.0;
    }
    // Gold-equivalent weight of the excess, for display purposes only
    // (only meaningful when the staff picked the "gold" hand-over mode).
    $excess_paid_gold_weight = ($excess_paid_amt > 0 && $excess_paid_mode === 'gold' && $gr > 0)
        ? round($excess_paid_amt / $gr, 3) : 0.0;

    $wpdb->update($bill_tbl, [
        'bill_phase'                 => 'final',
        'items_total_weight'         => $tw,
        'items_total_stone'          => $ts,
        'items_total_wastage_weight' => $tww,
        'items_total_final_weight'   => $tfw,
        'items_total_gold_amount'    => $tga,
        'items_total_work_charge'    => $twc,
        'items_total_amount'         => $tia,
        'work_charge_mode'           => $wc_mode,
        'work_charge_gold_weight'    => $wc_gold_weight,
        'work_charge_gold_source'    => $wc_gold_source,
        'work_charge_paid_direct'        => $wc_paid_direct_amt > 0 ? 1 : 0,
        'work_charge_paid_direct_amount' => $wc_paid_direct_amt,
        'gold_rate_final'            => $gr,
        'grand_total'                => $tia,
        'advance_value_today'        => $av,
        'discount_amount'            => $discount_amount,
        'balance_amount'             => $final_bal,
        'excess_paid_direct'         => $excess_paid_amt > 0 ? 1 : 0,
        'excess_paid_direct_amount'  => $excess_paid_amt,
        'excess_paid_direct_mode'    => $excess_paid_amt > 0 ? $excess_paid_mode : 'cash',
        'final_bill_date'            => current_time('Y-m-d'),
        'order_status'               => 'ready',
        'updated_at'                 => current_time('mysql'),
    ], ['id'=>$bill_id]);

    // Keep this bill's gold-credit record in sync: if it now closes
    // with an excess (bal < 0) AND that excess was NOT already paid
    // directly, it becomes/updates a reusable credit for this customer's
    // next order. Otherwise (settled, no excess, or paid direct) any
    // not-yet-used portion of a previous credit for this bill is cleared.
    ljw_sync_gold_credit_for_bill($bill_id, $bill->bill_no, $bill->customer_phone, $bill->customer_name, $excess_paid_amt > 0 ? 0 : $bal, $gr);

    $wpdb->query('COMMIT');

    wp_send_json_success([
        'msg'                => 'Final bill saved! '.count($items).' items.',
        'bill_id'            => $bill_id,
        'bill_no'            => $bill->bill_no,
        'grand_total'        => $tia,
        'discount_amount'    => $discount_amount,
        'work_charge_mode'      => $wc_mode,
        'work_charge_gold_weight' => $wc_gold_weight,
        'work_charge_gold_source' => $wc_gold_source,
        'work_charge_paid_direct'        => $wc_paid_direct_amt > 0,
        'work_charge_paid_direct_amount' => $wc_paid_direct_amt,
        'balance'            => $final_bal,
        'credit_gold_applied'=> $credit_gold,
        'excess_paid_direct'        => $excess_paid_amt > 0,
        'excess_paid_direct_amount' => $excess_paid_amt,
        'excess_paid_direct_mode'   => $excess_paid_amt > 0 ? $excess_paid_mode : '',
        'excess_paid_direct_gold_weight' => $excess_paid_gold_weight,
        'excess_gold_saved'  => $excess_paid_amt <= 0 && $bal < 0 && $gr > 0 ? round(abs($bal)/$gr, 3) : 0,
        'view_url'           => ljw_bill_url($bill_id),
    ]);
}

