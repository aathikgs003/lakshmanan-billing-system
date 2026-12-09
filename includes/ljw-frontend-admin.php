<?php
/**
 * Lakshmanan Jewel Works - Billing System
 * File 3 of 3: Frontend Views, Receipts, Shortcode & Admin Menu
 * (View routing, receipt/tag HTML templates, [ljw_billing] shortcode form,
 *  and the wp-admin "Bill Management" page)
 *
 * Loaded automatically by the main plugin file - do not activate separately.
 */

if (!defined('ABSPATH')) exit;

/* =========================================================
   VIEW HANDLERS - Route different receipt types
========================================================= */
add_action('init', 'ljw_view_handler');
function ljw_view_handler() {
    if (!empty($_GET['ljw_advance'])) {
        $adv_id = intval($_GET['ljw_advance']);
        if ($adv_id <= 0) wp_die('Invalid');
        global $wpdb;
        $adv = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_advances WHERE id=%d",$adv_id));
        if (!$adv) wp_die('Advance not found');
        $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_bills WHERE id=%d",$adv->bill_id));
        if (!$bill) wp_die('Bill not found');
        ljw_render_advance_receipt($bill, $adv);
        exit;
    }
    if (!empty($_GET['ljw_gold_credits'])) { ljw_render_gold_credits_page(); exit; }
    if (!empty($_GET['ljw_bill'])) {
        $bill_id = intval($_GET['ljw_bill']);
        if ($bill_id <= 0) wp_die('Invalid');
        global $wpdb;
        $bill = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_bills WHERE id=%d",$bill_id));
        if (!$bill) wp_die('Bill not found');
        $advances = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_advances WHERE bill_id=%d ORDER BY id ASC",$bill_id));
        $items    = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ljw_bill_items WHERE bill_id=%d ORDER BY id ASC",$bill_id));

        if (!empty($_GET['ljw_tag']))     { ljw_render_order_tag($bill); exit; }
        if (!empty($_GET['ljw_receipt'])) { ljw_render_old_gold_receipt($bill, $advances); exit; }
        ljw_render_bill_page($bill, $advances, $items);
        exit;
    }
}

/* =========================================================
   STANDALONE PAGE: ?ljw_gold_credits=1
   Simple list of every customer's extra gold credit.
========================================================= */
function ljw_render_gold_credits_page() {
    global $wpdb;
    $credits_tbl = $wpdb->prefix.'ljw_gold_credits';
    $usage_tbl   = $wpdb->prefix.'ljw_gold_credit_usage';
    $bills_tbl   = $wpdb->prefix.'ljw_bills';
    $is_staff    = current_user_can('manage_options');
    $ajax_url    = admin_url('admin-ajax.php');
    $nonce       = wp_create_nonce('ljw_nonce');

    $phone_filter = isset($_GET['phone']) ? preg_replace('/[^0-9]/','',$_GET['phone']) : '';

    // Every gold credit ever created (one row per source bill).
    $credit_where = $phone_filter !== '' ? $wpdb->prepare("WHERE customer_phone=%s", $phone_filter) : '';
    $credits = $wpdb->get_results("SELECT * FROM $credits_tbl $credit_where ORDER BY created_at DESC");

    // Every time a credit was applied/used on a later bill.
    $usage_where = $phone_filter !== '' ? $wpdb->prepare("WHERE c.customer_phone=%s", $phone_filter) : '';
    $usages = $wpdb->get_results("SELECT u.*, c.customer_phone, c.customer_name, c.source_bill_no
        FROM $usage_tbl u JOIN $credits_tbl c ON c.id=u.credit_id $usage_where ORDER BY u.created_at DESC");

    // Every bill where an excess was handed to the customer directly
    // (cash/UPI, in hand) instead of becoming a Gold Credit.
    $direct_where = $phone_filter !== '' ? $wpdb->prepare("AND customer_phone=%s", $phone_filter) : '';
    $direct_paid = $wpdb->get_results("SELECT id,bill_no,customer_name,customer_phone,excess_paid_direct_amount,excess_paid_direct_mode,final_bill_date,bill_date,updated_at
        FROM $bills_tbl WHERE excess_paid_direct=1 AND excess_paid_direct_amount>0.004 $direct_where ORDER BY updated_at DESC");

    // Merge everything into one timeline per customer phone number.
    $customers = []; // phone => ['name'=>, 'events'=>[], 'active_remaining_g'=>]
    $touch = function($phone, $name) use (&$customers) {
        $phone = trim((string)$phone);
        if ($phone === '') $phone = '(no phone)';
        if (!isset($customers[$phone])) $customers[$phone] = ['name'=>$name, 'events'=>[], 'active_remaining_g'=>0.0];
        if ($name) $customers[$phone]['name'] = $name;
        return $phone;
    };
    foreach ($credits as $r) {
        $p = $touch($r->customer_phone, $r->customer_name);
        $customers[$p]['events'][] = [
            'date'  => $r->created_at,
            'type'  => 'credit_earned',
            'label' => '✨ Extra Gold Credit earned',
            'detail'=> 'From Bill '.$r->source_bill_no.' — '.number_format((float)$r->credit_weight,3).' g (₹'.number_format((float)$r->credit_value,2).' @ ₹'.number_format((float)$r->rate_used,2).'/g)',
            'bill_id' => $r->source_bill_id, 'bill_no' => $r->source_bill_no,
            'status' => $r->status,
            'credit_id' => $r->id, 'remaining' => (float)$r->remaining_weight,
        ];
        if ($r->status === 'active') $customers[$p]['active_remaining_g'] += (float)$r->remaining_weight;
    }
    foreach ($usages as $r) {
        $p = $touch($r->customer_phone, $r->customer_name);
        $customers[$p]['events'][] = [
            'date'  => $r->created_at,
            'type'  => 'credit_used',
            'label' => '🪙 Gold Credit used',
            'detail'=> number_format((float)$r->weight_used,3).' g used on Bill '.$r->used_bill_no.' (originally from Bill '.$r->source_bill_no.')',
            'bill_id' => $r->used_bill_id, 'bill_no' => $r->used_bill_no,
            'status' => '',
        ];
    }
    foreach ($direct_paid as $r) {
        $p = $touch($r->customer_phone, $r->customer_name);
        $d = $r->updated_at ?: ($r->final_bill_date ?: $r->bill_date);
        $ex_mode = $r->excess_paid_direct_mode ?: 'cash';
        $customers[$p]['events'][] = [
            'date'  => $d,
            'type'  => 'paid_direct',
            'label' => $ex_mode === 'gold' ? '🪙 Excess paid direct (Gold, in hand)' : '🤝 Excess paid direct (Cash/UPI, in hand)',
            'detail'=> 'Bill '.$r->bill_no.' — ₹'.number_format((float)$r->excess_paid_direct_amount,2).' given directly to customer as '.($ex_mode === 'gold' ? 'gold' : 'cash/UPI').', no Gold Credit saved',
            'bill_id' => $r->id, 'bill_no' => $r->bill_no,
            'status' => '',
        ];
    }
    foreach ($customers as $p => &$c) {
        usort($c['events'], function($a,$b){ return strtotime($b['date']) <=> strtotime($a['date']); });
    }
    unset($c);
    uasort($customers, function($a,$b){
        $da = $a['events'][0]['date'] ?? '';
        $db = $b['events'][0]['date'] ?? '';
        return strtotime($db) <=> strtotime($da);
    });

    ?><!DOCTYPE html><html><head><meta charset="utf-8"><title>Gold Credit History</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
      *{box-sizing:border-box}
      body{font-family:'Segoe UI',Arial,sans-serif;background:#faf6ee;padding:18px;color:#3a2c1a;max-width:980px;margin:0 auto}
      h1{color:#6E1423;font-size:22px;margin-bottom:4px}
      .sub{color:#8a7a5f;font-size:13px;margin-bottom:18px}
      .search-box{display:flex;gap:8px;margin-bottom:20px}
      .search-box input{flex:1;padding:10px 12px;border:1px solid #E4C567;border-radius:8px;font-size:14px}
      .search-box button,.search-box a{padding:10px 16px;border-radius:8px;border:none;background:#1F4B3F;color:#fff;font-weight:600;font-size:14px;text-decoration:none;cursor:pointer}
      .cust-card{background:#fff;border:1px solid #E4C567;border-radius:12px;margin-bottom:16px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.06)}
      .cust-head{background:linear-gradient(135deg,#6E1423,#4A0E18);color:#FFE9A8;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px}
      .cust-head .name{font-weight:700;font-size:15px}
      .cust-head .phone{font-size:12px;opacity:.85}
      .cust-head .remaining{background:rgba(228,197,103,.2);border:1px solid rgba(228,197,103,.5);border-radius:20px;padding:4px 12px;font-size:13px;font-weight:700}
      .events{padding:6px 16px}
      .ev{display:flex;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid #f1e9d2;font-size:13px}
      .ev:last-child{border-bottom:none}
      .ev .lbl{font-weight:700}
      .ev .det{color:#6b5a3e;margin-top:2px}
      .ev .date{white-space:nowrap;color:#8a7a5f;font-size:12px;text-align:right}
      .ev a{color:#1F4B3F;text-decoration:none;font-weight:600}
      .credit_earned .lbl{color:#B8860B}
      .credit_used .lbl{color:#2E86AB}
      .paid_direct .lbl{color:#1F4B3F}
      .empty{padding:40px;text-align:center;color:#8a7a5f}
    </style></head><body>
    <h1>✨ Gold Credit &amp; Excess-Paid History</h1>
    <div class="sub">Every customer's extra gold credit, how/when it was used, and excess amounts already paid directly — date-wise, full detail.</div>
    <form class="search-box" method="get">
      <input type="hidden" name="ljw_gold_credits" value="1">
      <input type="text" name="phone" placeholder="Search by phone number..." value="<?php echo esc_attr($phone_filter); ?>">
      <button type="submit">Search</button>
      <?php if ($phone_filter !== '') : ?><a href="?ljw_gold_credits=1">Clear</a><?php endif; ?>
    </form>

    <?php if (empty($customers)) : ?>
      <div class="empty">No gold credit history found<?php echo $phone_filter !== '' ? ' for '.esc_html($phone_filter) : ''; ?>.</div>
    <?php else : foreach ($customers as $phone => $c) : ?>
      <div class="cust-card">
        <div class="cust-head">
          <div>
            <div class="name"><?php echo esc_html($c['name'] ?: 'Unknown Customer'); ?></div>
            <div class="phone">📞 <?php echo esc_html($phone); ?></div>
          </div>
          <?php if ($c['active_remaining_g'] > 0.0009) : ?>
            <div class="remaining">🪙 <?php echo number_format($c['active_remaining_g'],3); ?> g still available</div>
          <?php endif; ?>
        </div>
        <div class="events">
          <?php foreach ($c['events'] as $ev) : ?>
            <div class="ev <?php echo esc_attr($ev['type']); ?>">
              <div>
                <div class="lbl"><?php echo esc_html($ev['label']); ?></div>
                <div class="det"><a href="?ljw_bill=<?php echo (int)$ev['bill_id']; ?>" target="_blank"><?php echo esc_html($ev['detail']); ?></a></div>
                <?php if ($is_staff && $ev['type'] === 'credit_earned' && $ev['status'] === 'active' && ($ev['remaining'] ?? 0) > 0.0009) : ?>
                  <div class="gc-return-inline" data-credit-id="<?php echo (int)$ev['credit_id']; ?>" data-max="<?php echo esc_attr($ev['remaining']); ?>" style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <input type="number" step="0.001" min="0" max="<?php echo esc_attr($ev['remaining']); ?>" placeholder="Weight (g)" class="gcw" style="width:110px;padding:5px 8px;border:1px solid #E4C567;border-radius:6px;font-size:12px">
                    <select class="gcm" style="padding:5px 8px;border:1px solid #E4C567;border-radius:6px;font-size:12px">
                      <option value="cash">💵 Cash</option>
                      <option value="gold">🪙 Gold</option>
                    </select>
                    <button type="button" class="gc-return-btn" style="padding:5px 12px;border:none;border-radius:6px;background:#1F4B3F;color:#fff;font-weight:600;font-size:12px;cursor:pointer">↩️ Return to Customer</button>
                  </div>
                <?php endif; ?>
              </div>
              <div class="date"><?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($ev['date']))); ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; endif; ?>
    <?php if ($is_staff) : ?>
    <script>
    const LJW_AJAX = <?php echo wp_json_encode($ajax_url); ?>;
    const LJW_NONCE = <?php echo wp_json_encode($nonce); ?>;
    document.querySelectorAll('.gc-return-btn').forEach(function(btn){
      btn.addEventListener('click', function(){
        const wrap = btn.closest('.gc-return-inline');
        const w = parseFloat(wrap.querySelector('.gcw').value) || 0;
        const mode = wrap.querySelector('.gcm').value;
        const max = parseFloat(wrap.getAttribute('data-max')) || 0;
        if (w <= 0 || w > max + 0.0009) { alert('Valid weight போடுங்க (max ' + max.toFixed(3) + 'g) / Enter a valid weight'); return; }
        if (!confirm(w.toFixed(3) + 'g (' + (mode==='gold' ? 'Physical Gold' : 'Cash Equivalent') + ') customer-கிட்ட return பண்ணிட்டீங்கனு confirm பண்ணுங்க?')) return;
        btn.disabled = true; btn.textContent = 'Saving...';
        const params = new URLSearchParams();
        params.append('action', 'ljw_return_gold_credit');
        params.append('nonce', LJW_NONCE);
        params.append('credit_id', wrap.getAttribute('data-credit-id'));
        params.append('weight', w);
        params.append('mode', mode);
        fetch(LJW_AJAX, { method: 'POST', body: params })
          .then(r => r.json())
          .then(res => {
            if (res.success) {
              location.reload();
            } else {
              alert('Error: ' + (res.data?.msg || 'Failed to save'));
              btn.disabled = false; btn.textContent = '↩️ Return to Customer';
            }
          })
          .catch(() => {
            alert('Network error. Please try again.');
            btn.disabled = false; btn.textContent = '↩️ Return to Customer';
          });
      });
    });
    </script>
    <?php endif; ?>
    </body></html><?php
}

/* =========================================================
   SHARED HTML / CSS FOR RECEIPTS
========================================================= */
function ljw_receipt_header_html() {
    $logo_left  = LJW_URL . 'logo-left.png';
    $logo_right = LJW_URL . 'logo-right.png';
    ob_start(); ?>
    <div class="rcpt-header">
      <div class="rcpt-header-inner">
        <div class="rcpt-logo-wrap">
          <img src="<?php echo esc_url($logo_left); ?>" class="rcpt-logo" alt="Logo" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
          <div class="rcpt-logo-fallback">LJW</div>
        </div>
        <div class="rcpt-brand">
          <div class="rcpt-om">உ</div>
          <div class="rcpt-om-txt">ஓம் சக்தி</div>
          <div class="rcpt-brand-name">லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</div>
          <div class="rcpt-brand-sub">Lakshmanan Jewel Works</div>
          <div class="rcpt-addr">மெயின்ரோடு, ஆவுடையானூர் - 627 808 · தென்காசி மாவட்டம்</div>
          <div class="rcpt-owner">
            <span>உரிமையாளர்:</span>
            <span class="rcpt-owner-name">T.L. சூரியநாதன்</span>
            <span class="rcpt-phone">☎ 94863 37947</span>
          </div>
          <div class="rcpt-hallmark">916 ஹால்மார்க் 22 ct நகைகள் செய்து தரப்படும்</div>
        </div>
        <div class="rcpt-logo-wrap">
          <img src="<?php echo esc_url($logo_right); ?>" class="rcpt-logo" alt="Logo" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
          <div class="rcpt-logo-fallback">916</div>
        </div>
      </div>
    </div>
    <?php
    return ob_get_clean();
}

function ljw_receipt_shared_css() {
    ob_start(); ?>
<style>
*{box-sizing:border-box}
body{margin:0;padding:14px;background:linear-gradient(135deg,#f4efe2,#ede4ca);color:#2B2018;font-family:'Poppins',sans-serif;min-height:100vh}
.rcpt-wrap{max-width:820px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 20px 50px rgba(74,14,24,.15);border:2px solid #E4C567}
.rcpt-header{background:linear-gradient(135deg,#6E1423 0%,#4A0E18 100%);color:#f8f1de;padding:22px 18px;position:relative;overflow:hidden}
.rcpt-header::before{content:"";position:absolute;inset:0;background-image:repeating-linear-gradient(45deg,rgba(228,197,103,.06) 0 2px,transparent 2px 14px);pointer-events:none}
.rcpt-header::after{content:"";position:absolute;bottom:0;left:0;right:0;height:5px;background:linear-gradient(90deg,#E4C567 0%,#B8860B 50%,#E4C567 100%)}
.rcpt-header-inner{position:relative;display:grid;grid-template-columns:90px 1fr 90px;gap:14px;align-items:center}
.rcpt-logo-wrap{width:90px;height:90px;position:relative}
.rcpt-logo{width:90px;height:90px;object-fit:contain;background:#fff;border-radius:12px;padding:5px;border:2px solid #E4C567;box-shadow:0 4px 12px rgba(0,0,0,.25);position:absolute;inset:0}
.rcpt-logo-fallback{width:90px;height:90px;border-radius:12px;background:radial-gradient(circle at 32% 28%,#fffdf7,#E4C567 75%);border:2px solid #E4C567;box-shadow:0 4px 12px rgba(0,0,0,.25);display:none;align-items:center;justify-content:center;font-family:'Cormorant Garamond',serif;font-weight:800;font-size:22px;color:#6E1423;letter-spacing:.5px}
.rcpt-brand{text-align:center;font-family:'Noto Sans Tamil','Poppins',sans-serif}
.rcpt-om{font-size:14px;color:#E4C567;font-weight:600}
.rcpt-om-txt{font-size:15px;color:#E4C567;font-weight:700;margin:2px 0 6px}
.rcpt-brand-name{font-size:28px;font-weight:800;color:#E4C567;line-height:1.1;text-shadow:0 2px 8px rgba(0,0,0,.4);letter-spacing:.5px}
.rcpt-brand-sub{font-size:13px;color:#FFE9A8;margin-top:3px;font-family:'Cormorant Garamond',serif;font-weight:600;letter-spacing:1.5px}
.rcpt-addr{font-size:12px;color:#FFE9A8;margin-top:6px;opacity:.95}
.rcpt-owner{font-size:12px;color:#FFE9A8;margin-top:5px;display:flex;align-items:center;justify-content:center;gap:8px;flex-wrap:wrap}
.rcpt-owner-name{font-weight:700;color:#E4C567}
.rcpt-phone{background:rgba(228,197,103,.15);color:#E4C567;padding:2px 10px;border-radius:16px;border:1px solid rgba(228,197,103,.4);font-weight:600}
.rcpt-hallmark{background:rgba(0,0,0,.4);color:#E4C567;padding:6px 14px;margin-top:8px;font-size:12.5px;font-weight:600;border-radius:6px;border:1px solid rgba(228,197,103,.4);display:inline-block}

.rcpt-title-bar{background:linear-gradient(90deg,#E4C567,#B8860B);color:#4A0E18;padding:12px 20px;font-weight:800;font-size:16px;letter-spacing:1px;text-transform:uppercase;text-align:center;font-family:'Cormorant Garamond',serif;border-bottom:2px solid #4A0E18}
.rcpt-meta{background:#fbf3d9;padding:12px 20px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;border-bottom:1px solid #E4C567;font-size:13px;color:#4A0E18}
.rcpt-meta-item strong{color:#6E1423}

.rcpt-body{padding:18px 20px}
.rcpt-cust-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:16px}
.rcpt-cust-box{background:linear-gradient(135deg,#fbf3d9,#f8f1de);border:1px solid #E4C567;border-left:4px solid #6E1423;border-radius:10px;padding:10px 14px}
.rcpt-cust-box small{display:block;font-size:11px;color:#8a7a5f;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px;font-weight:600}
.rcpt-cust-box strong{font-size:14px;color:#4A0E18}

.rcpt-section-title{background:linear-gradient(90deg,#6E1423,#4A0E18 60%,transparent);color:#E4C567;padding:9px 14px;font-size:14px;font-weight:700;border-radius:8px;font-family:'Noto Sans Tamil',sans-serif;margin:16px 0 10px;box-shadow:0 3px 10px rgba(110,20,35,.2)}

.rcpt-table{width:100%;border-collapse:collapse;margin-top:8px;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.05)}
.rcpt-table th{background:linear-gradient(90deg,#6E1423,#4A0E18);color:#E4C567;padding:9px 10px;text-align:left;font-size:11.5px;text-transform:uppercase;letter-spacing:.5px}
.rcpt-table td{padding:9px 10px;border-bottom:1px solid #f0e6c8;font-size:13px;color:#2B2018}
.rcpt-table tr:nth-child(even) td{background:#fbf8ef}
.rcpt-table tr:last-child td{border-bottom:none}
.rcpt-table .money{text-align:right;font-family:'Roboto Mono',monospace;font-weight:600}
.rcpt-table tr.total-row td{background:linear-gradient(90deg,rgba(228,197,103,.35),rgba(228,197,103,.15))!important;font-weight:800;color:#4A0E18;border-top:2px solid #B8860B}

.rcpt-item-thumb{width:46px;height:46px;object-fit:cover;border-radius:7px;border:1px solid #E4C567;vertical-align:middle;margin:2px 4px 2px 0;cursor:zoom-in;box-shadow:0 2px 6px rgba(0,0,0,.18);display:inline-block;background:#fff}

.rcpt-amount-box{background:linear-gradient(135deg,#4A0E18,#6E1423);color:#f8f1de;border-radius:12px;padding:18px 20px;margin-top:16px;position:relative;overflow:hidden}
.rcpt-amount-box::before{content:"";position:absolute;top:-30px;right:-30px;width:120px;height:120px;background:radial-gradient(circle,rgba(228,197,103,.15),transparent);border-radius:50%}
.rcpt-amount-row{display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px dashed rgba(228,197,103,.25);position:relative;z-index:1}
.rcpt-amount-row:last-child{border-bottom:none}
.rcpt-amount-row span:last-child{font-family:'Roboto Mono',monospace;font-weight:700}
.rcpt-amount-row.grand{font-size:20px;color:#E4C567;padding-top:12px;font-weight:800;margin-top:6px;border-top:2px solid rgba(228,197,103,.35)}
.rcpt-amount-row.balance{background:rgba(228,197,103,.15);border-radius:8px;padding:12px 14px;margin-top:10px;font-size:18px;border:1px solid rgba(228,197,103,.3);border-bottom:none}
.rcpt-amount-row.balance span:last-child{color:#FFE9A8;font-size:22px}

.rcpt-amount-words{background:#fbf3d9;color:#4A0E18;padding:10px 16px;margin-top:12px;border-radius:8px;border-left:4px solid #B8860B;font-size:12.5px;font-style:italic;line-height:1.5}
.rcpt-amount-words strong{font-style:normal;text-transform:uppercase;font-weight:700;letter-spacing:.5px;color:#6E1423}

.rcpt-qr-section{background:linear-gradient(135deg,#fbf3d9,#f8f1de);border:2px solid #E4C567;border-radius:12px;padding:16px;text-align:center;margin-top:18px}
.rcpt-qr-section img{width:130px;height:130px;border-radius:8px;background:#fff;padding:6px;border:1px solid #E4C567}
.rcpt-qr-section .qr-title{font-size:12px;font-weight:700;color:#4A0E18;margin-bottom:8px}
.rcpt-qr-section .qr-hint{font-size:11px;color:#8a7a5f;margin-top:6px;font-style:italic}
.rcpt-qr-section .qr-billno{font-size:14px;font-weight:800;color:#6E1423;margin-top:6px;letter-spacing:1px}

.rcpt-order-track{background:#fff;border:1px solid #E4C567;border-radius:12px;padding:14px 10px 8px;margin-top:14px}
.rcpt-ot-title{font-size:12px;font-weight:700;color:#4A0E18;margin-bottom:12px;text-align:center;text-transform:uppercase;letter-spacing:1px}
.rcpt-ot-steps{display:flex;justify-content:space-between;position:relative}
.rcpt-ot-steps::before{content:"";position:absolute;top:15px;left:6%;right:6%;height:3px;background:#e4c567;z-index:0}
.rcpt-ot-step{flex:1;text-align:center;position:relative;z-index:1}
.rcpt-ot-step .dot{width:30px;height:30px;border-radius:50%;background:#fff;border:3px solid #d8c48a;color:#b6a06a;display:flex;align-items:center;justify-content:center;margin:0 auto;font-size:13px}
.rcpt-ot-step.done .dot{background:#1F4B3F;border-color:#1F4B3F;color:#fff}
.rcpt-ot-step.current .dot{background:#B8860B;border-color:#B8860B;color:#fff;box-shadow:0 0 0 4px rgba(184,134,11,.25)}
.rcpt-ot-step .lbl{font-size:9px;margin-top:5px;color:#6E1423;font-weight:600}
.rcpt-ot-step.done .lbl,.rcpt-ot-step.current .lbl{color:#4A0E18}


.rcpt-notes{background:linear-gradient(135deg,#fbf3d9,#fff5d6);border:1px dashed #B8860B;border-radius:10px;padding:12px 16px;margin-top:16px;font-size:12px;color:#6E1423}
.rcpt-notes strong{color:#4A0E18;display:block;margin-bottom:4px}
.rcpt-notes ul{margin:5px 0 0 20px;padding:0;line-height:1.7}

.rcpt-sign{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-top:24px;padding-top:20px;border-top:2px dashed #B8860B}
.rcpt-sign-box{text-align:center;padding-top:38px;border-top:1.5px solid #6E1423;font-size:11px;color:#6E1423;font-weight:700;text-transform:uppercase;letter-spacing:1px}
.rcpt-footer{background:linear-gradient(90deg,#fbf3d9,#f8f1de,#fbf3d9);color:#6E1423;text-align:center;padding:14px 16px;font-size:12px;font-weight:700;font-family:'Noto Sans Tamil',sans-serif;border-top:2px solid #E4C567;position:relative}
.rcpt-footer::before{content:"❋ ❋ ❋";display:block;color:#B8860B;font-size:10px;margin-bottom:4px;letter-spacing:8px}

.rcpt-lightbox{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.92);z-index:99999;justify-content:center;align-items:center;padding:20px;cursor:zoom-out}
.rcpt-lightbox.show{display:flex}
.rcpt-lightbox img{max-width:95%;max-height:95%;border-radius:8px}
.rcpt-lightbox-close{position:absolute;top:20px;right:30px;background:rgba(255,255,255,.15);color:#fff;border:2px solid #fff;width:50px;height:50px;border-radius:50%;font-size:24px;cursor:pointer;display:flex;align-items:center;justify-content:center}

.rcpt-btns{position:fixed;right:16px;bottom:16px;display:flex;gap:10px;z-index:99;flex-wrap:wrap;max-width:calc(100vw - 32px);justify-content:flex-end}
.rcpt-btn{border:none;border-radius:999px;padding:12px 20px;color:#fff;font-weight:700;font-size:13px;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;align-items:center;gap:6px;transition:transform .15s}
.rcpt-btn:hover{transform:translateY(-2px)}
.rcpt-btn.print{background:#6E1423}
.rcpt-btn.wa{background:#25D366}
.rcpt-btn.tag{background:#B8860B}
.rcpt-btn.delivered{background:#1F4B3F}
.rcpt-btn.delivered:disabled{opacity:.65;cursor:not-allowed;transform:none}
.rcpt-delivered-badge{background:#1F4B3F;color:#F8F1DE;font-weight:700;font-size:13px;padding:12px 20px;border-radius:999px;box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;align-items:center;gap:6px}
.rcpt-delivered-badge.multi{flex-direction:column;align-items:flex-start;gap:3px;border-radius:14px;line-height:1.4;padding:10px 18px}

@media(max-width:760px){
  .rcpt-header-inner{grid-template-columns:1fr;text-align:center;gap:10px}
  .rcpt-logo-wrap{width:70px;height:70px;margin:0 auto}
  .rcpt-logo,.rcpt-logo-fallback{width:70px;height:70px;margin:0 auto;font-size:17px}
  .rcpt-brand-name{font-size:22px}
  .rcpt-cust-grid{grid-template-columns:1fr}
  .rcpt-sign{grid-template-columns:1fr;gap:14px}
  .rcpt-btns{left:16px;right:16px;justify-content:center}
  .rcpt-btn{padding:11px 15px;font-size:12px}
  .rcpt-table{font-size:11px}
  .rcpt-table th,.rcpt-table td{padding:7px 6px}
}
@media print{
  body{background:#fff;padding:0}
  .rcpt-btns,.rcpt-lightbox,#bpFormWrap,.bp-del-btn{display:none!important}
  .rcpt-wrap{box-shadow:none;border:1px solid #6E1423;border-radius:0;max-width:100%}
  .rcpt-header,.rcpt-title-bar,.rcpt-section-title,.rcpt-amount-box,.rcpt-table th,.rcpt-table tr.total-row td,.rcpt-footer{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style>
    <?php
    return ob_get_clean();
}

/* =========================================================
   RECEIPT 1: OLD GOLD RECEIPT
========================================================= */
function ljw_render_old_gold_receipt($bill, $advances = []) {
    $receipt_url = ljw_bill_url((int)$bill->id, 'receipt');
    $qr = ljw_qr_image_url($receipt_url, 260);
    $adv_sum = 0; $adv_gold_sum = 0; $any_lb_image = false;
    foreach ($advances as $a) { $adv_sum += (float)$a->adv_amount; $adv_gold_sum += (float)$a->gold_bought; if (!empty($a->payment_proof_image)) $any_lb_image = true; }
    ?><!DOCTYPE html>
<html lang="ta"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Old Gold Receipt - <?php echo esc_html($bill->bill_no); ?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Noto+Sans+Tamil:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@500;600&display=swap" rel="stylesheet">
<?php echo ljw_receipt_shared_css(); ?>
</head><body>
<div class="rcpt-wrap">
  <?php echo ljw_receipt_header_html(); ?>
  <div class="rcpt-title-bar">📥 Old Gold Deposit Receipt / பழைய தங்கம் ரசீது</div>
  <div class="rcpt-meta">
    <div class="rcpt-meta-item"><strong>Bill No:</strong> <?php echo esc_html($bill->bill_no); ?></div>
    <div class="rcpt-meta-item"><strong>Date:</strong> <?php echo esc_html($bill->bill_date); ?></div>
    <?php if (!empty($bill->expected_delivery)) : ?>
      <div class="rcpt-meta-item"><strong>Expected Delivery:</strong> <?php echo esc_html($bill->expected_delivery); ?></div>
    <?php endif; ?>
  </div>

  <div class="rcpt-body">
    <div class="rcpt-cust-grid">
      <div class="rcpt-cust-box"><small>👤 Customer Name / பெயர்</small><strong><?php echo esc_html($bill->customer_name); ?></strong></div>
      <div class="rcpt-cust-box"><small>📱 Phone / தொலைபேசி</small><strong><?php echo esc_html($bill->customer_phone ?: '—'); ?></strong></div>
      <div class="rcpt-cust-box"><small>🏡 Village / ஊர்</small><strong><?php echo esc_html($bill->customer_village ?: '—'); ?></strong></div>
      <div class="rcpt-cust-box"><small>📋 Status</small><strong><?php $s=ljw_status_meta($bill->order_status); echo esc_html($s['icon'].' '.$s['label']); ?></strong></div>
    </div>

    <?php
      $statuses = ljw_order_statuses();
      $cur_index = ljw_status_step_index($bill->order_status ?: 'received');
      $step_i = 0;
    ?>
    <div class="rcpt-order-track">
      <div class="rcpt-ot-title">Order Progress Tracker</div>
      <div class="rcpt-ot-steps">
        <?php foreach ($statuses as $key => $meta) :
          $cls = $step_i < $cur_index ? 'done' : ($step_i === $cur_index ? 'current' : '');
        ?>
          <div class="rcpt-ot-step <?php echo esc_attr($cls); ?>">
            <div class="dot"><?php echo $cls==='done'?'✓':esc_html($meta['icon']); ?></div>
            <div class="lbl"><?php echo esc_html($meta['label']); ?></div>
          </div>
        <?php $step_i++; endforeach; ?>
      </div>
    </div>

    <div class="rcpt-section-title">🪙 Old Gold Details / பழைய தங்கம்</div>
    <table class="rcpt-table">
      <thead><tr><th>Description</th><th class="money">Value</th></tr></thead>
      <tbody>
        <tr><td>Old Gold Weight Received / பெற்ற எடை</td><td class="money"><?php echo ljw_weight($bill->old_weight); ?></td></tr>
        <tr><td>Tested Purity / சுத்தம்</td><td class="money"><?php echo number_format((float)$bill->old_purity,2); ?>%</td></tr>
        <tr><td>Pure Gold Weight / சுத்தமான எடை</td><td class="money"><?php echo ljw_weight($bill->pure_weight); ?></td></tr>
        <tr><td>Converted to 916 Weight</td><td class="money"><?php echo ljw_weight($bill->weight_916); ?></td></tr>
        <tr><td>Stone Weight Deducted / கல் எடை</td><td class="money"><?php echo ljw_weight($bill->stone_weight); ?></td></tr>
        <tr class="total-row"><td>NET 916 GOLD WEIGHT / மொத்த 916 எடை</td><td class="money"><?php echo ljw_weight($bill->net_916); ?></td></tr>
      </tbody>
    </table>

    <?php if (!empty($advances)) : ?>
      <div class="rcpt-section-title">💰 Initial Advance Payments / முதல் முன்பணம்</div>
      <table class="rcpt-table">
        <thead>
          <tr><th>#</th><th>Date</th><th>Amount</th><th>Rate</th><th>Gold Bought</th><th>Mode</th><th>Ref / Proof</th></tr>
        </thead>
        <tbody>
          <?php $i=1; $has_any_proof=false; foreach ($advances as $a) :
            if (!empty($a->payment_proof_image)) $has_any_proof = true;
          ?>
            <tr>
              <td><?php echo $i++; ?></td>
              <td><?php echo esc_html($a->adv_date ?: '—'); ?></td>
              <td class="money"><?php echo ljw_money($a->adv_amount); ?></td>
              <td class="money"><?php echo ljw_money($a->adv_rate); ?>/g</td>
              <td class="money"><?php echo ljw_weight($a->gold_bought); ?></td>
              <td><?php echo esc_html($a->payment_mode ?: 'Cash'); ?></td>
              <td style="font-size:11px">
                <?php echo !empty($a->payment_ref_number) ? esc_html($a->payment_ref_number) : ''; ?>
                <?php if (!empty($a->payment_proof_image)) : ?>
                  <img src="<?php echo esc_url($a->payment_proof_image); ?>" class="rcpt-item-thumb" onclick="lbOpen(this.src)">
                <?php endif; ?>
                <?php if (empty($a->payment_ref_number) && empty($a->payment_proof_image)) echo '—'; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr class="total-row">
            <td colspan="2"><strong>TOTAL ADVANCE</strong></td>
            <td class="money"><strong><?php echo ljw_money($adv_sum); ?></strong></td>
            <td></td>
            <td class="money"><strong><?php echo ljw_weight($adv_gold_sum); ?></strong></td>
            <td></td>
            <td></td>
          </tr>
        </tbody>
      </table>

      <div class="rcpt-amount-box">
        <div class="rcpt-amount-row"><span>💰 Total Advance Received</span><span><?php echo ljw_money($adv_sum); ?></span></div>
        <div class="rcpt-amount-row"><span>🪙 Advance Gold Weight</span><span><?php echo ljw_weight($adv_gold_sum); ?></span></div>
      </div>
      <div class="rcpt-amount-words">
        <strong>Amount in Words:</strong> <?php echo esc_html(ljw_num_to_words_inr($adv_sum)); ?>
      </div>
    <?php else : ?>
      <div class="rcpt-amount-box">
        <div class="rcpt-amount-row"><span>💰 Advance Received</span><span>—</span></div>
        <div class="rcpt-amount-row"><span style="font-style:italic;font-size:13px;opacity:.85">Final amount will be calculated after making completes.</span><span></span></div>
      </div>
    <?php endif; ?>

    <div class="rcpt-qr-section">
      <div class="qr-title">🔍 Scan to Track Your Order Anytime</div>
      <img src="<?php echo esc_url($qr); ?>">
      <div class="qr-billno"><?php echo esc_html($bill->bill_no); ?></div>
      <div class="qr-hint">Save this receipt or scan the QR code to check your order status</div>
    </div>

    <div class="rcpt-notes">
      <strong>📝 Important Notes / முக்கிய குறிப்புகள்:</strong>
      <ul>
        <li>Old gold has been received in good condition and stored safely / பழைய தங்கம் பாதுகாப்பாக வாங்கப்பட்டது</li>
        <li>Please bring this receipt on delivery day / விநியோக நாளில் இந்த ரசீது கொண்டுவரவும்</li>
        <li>Making completes in ~<?php echo $bill->expected_delivery ? '15 days' : 'agreed time'; ?>, we'll notify you / செய்து முடிந்ததும் தெரிவிக்கப்படும்</li>
        <li>Final billing will be based on gold rate on delivery day / விநியோக நாள் தங்க விலையில் இறுதி பில்</li>
      </ul>
    </div>

    <div class="rcpt-sign">
      <div class="rcpt-sign-box">Customer Signature<br><small>வாடிக்கையாளர்</small></div>
      <div class="rcpt-sign-box">For Lakshmanan Jewel Works<br><small>உரிமையாளர்</small></div>
    </div>
  </div>

  <div class="rcpt-footer">🙏 நன்றி வணக்கம் · Thank You for Trusting Us 🙏</div>
</div>

<?php if ($any_lb_image) : ?>
<div class="rcpt-lightbox" id="lb" onclick="if(event.target.id==='lb')this.classList.remove('show')">
  <button class="rcpt-lightbox-close" onclick="document.getElementById('lb').classList.remove('show')">✕</button>
  <img id="lbImg" src="">
</div>
<?php endif; ?>

<div class="rcpt-btns">
  <button class="rcpt-btn print" onclick="window.print()">🖨️ Print / Save PDF</button>
  <button class="rcpt-btn wa" onclick="shareWA()">📱 Send WhatsApp</button>
  <a class="rcpt-btn tag" href="<?php echo esc_url(ljw_bill_url((int)$bill->id, 'tag')); ?>" target="_blank">🏷️ Print Tag</a>
</div>

<script>
function lbOpen(s){const el=document.getElementById('lbImg');if(!el)return;el.src=s;document.getElementById('lb').classList.add('show')}
document.addEventListener('keydown',function(e){if(e.key==='Escape'){var b=document.getElementById('lb');if(b)b.classList.remove('show')}});

function shareWA(){
  const ph='<?php echo esc_js($bill->customer_phone); ?>';
  if(!ph||ph.length!==10){alert('Valid phone required');return}
  const url=<?php echo wp_json_encode($receipt_url); ?>;
  const msg=`🙏 வணக்கம் <?php echo esc_js($bill->customer_name); ?>!

*Lakshmanan Jewel Works*
📥 *Old Gold Receipt*

Bill No: <?php echo esc_js($bill->bill_no); ?>
Date: <?php echo esc_js($bill->bill_date); ?>

🪙 *Old Gold Details:*
Old Weight: <?php echo esc_js(number_format((float)$bill->old_weight,3)); ?> g
Purity: <?php echo esc_js(number_format((float)$bill->old_purity,2)); ?>%
Net 916 Weight: <?php echo esc_js(number_format((float)$bill->net_916,3)); ?> g

<?php if ($adv_sum > 0) : ?>
💰 *Advance Paid: ₹<?php echo esc_js(number_format($adv_sum,2)); ?>*
Gold Bought: <?php echo esc_js(number_format($adv_gold_sum,3)); ?> g
<?php endif; ?>

🔍 Track your order:
${url}

Thank you! 🙏`;
  window.open('https://wa.me/91'+ph+'?text='+encodeURIComponent(msg),'_blank');
}
</script>
</body></html>
    <?php
}

/* =========================================================
   RECEIPT 2: INDIVIDUAL ADVANCE RECEIPT
========================================================= */
function ljw_render_advance_receipt($bill, $adv) {
    $rcpt_url = ljw_advance_url((int)$adv->id);
    $qr = ljw_qr_image_url($rcpt_url, 260);
    ?><!DOCTYPE html>
<html lang="ta"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Advance Receipt - <?php echo esc_html($adv->receipt_no ?: $bill->bill_no); ?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Noto+Sans+Tamil:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@500;600&display=swap" rel="stylesheet">
<?php echo ljw_receipt_shared_css(); ?>
<style>
.big-amount{background:linear-gradient(135deg,#1F4B3F,#12332A);color:#E4C567;text-align:center;padding:22px 20px;border-radius:14px;margin:16px 0;position:relative;overflow:hidden;border:2px solid #E4C567}
.big-amount::before{content:"";position:absolute;top:-40px;right:-40px;width:150px;height:150px;background:radial-gradient(circle,rgba(228,197,103,.2),transparent);border-radius:50%}
.big-amount .lbl{font-size:12px;letter-spacing:2px;text-transform:uppercase;opacity:.9;margin-bottom:8px;position:relative;z-index:1}
.big-amount .val{font-size:38px;font-weight:800;font-family:'Roboto Mono',monospace;line-height:1;position:relative;z-index:1;text-shadow:0 2px 10px rgba(0,0,0,.35)}
.big-amount .gold-eq{margin-top:10px;font-size:14px;font-weight:600;color:#FFE9A8;position:relative;z-index:1}
.pay-badge{display:inline-block;background:#B8860B;color:#fff;padding:4px 12px;border-radius:16px;font-size:11px;font-weight:700;text-transform:uppercase;margin-top:8px;letter-spacing:1px}
</style>
</head><body>
<div class="rcpt-wrap">
  <?php echo ljw_receipt_header_html(); ?>
  <div class="rcpt-title-bar">💰 Advance Payment Receipt / முன்பணம் ரசீது</div>
  <div class="rcpt-meta">
    <div class="rcpt-meta-item"><strong>Receipt No:</strong> <?php echo esc_html($adv->receipt_no ?: '#'.$adv->id); ?></div>
    <div class="rcpt-meta-item"><strong>Bill No:</strong> <?php echo esc_html($bill->bill_no); ?></div>
    <div class="rcpt-meta-item"><strong>Date:</strong> <?php echo esc_html($adv->adv_date ?: $bill->bill_date); ?></div>
  </div>

  <div class="rcpt-body">
    <div class="rcpt-cust-grid">
      <div class="rcpt-cust-box"><small>👤 Received From / பெற்றது</small><strong><?php echo esc_html($bill->customer_name); ?></strong></div>
      <div class="rcpt-cust-box"><small>📱 Phone / தொலைபேசி</small><strong><?php echo esc_html($bill->customer_phone ?: '—'); ?></strong></div>
      <div class="rcpt-cust-box"><small>🏡 Village / ஊர்</small><strong><?php echo esc_html($bill->customer_village ?: '—'); ?></strong></div>
      <div class="rcpt-cust-box"><small>💳 Payment Mode</small><strong><?php echo esc_html($adv->payment_mode ?: 'Cash'); ?></strong></div>
    </div>

    <div class="big-amount">
      <div class="lbl">Amount Received</div>
      <div class="val">₹ <?php echo number_format((float)$adv->adv_amount, 2); ?></div>
      <div class="gold-eq">🪙 Gold Equivalent: <?php echo ljw_weight($adv->gold_bought); ?> @ <?php echo ljw_money($adv->adv_rate); ?>/g</div>
      <div class="pay-badge">✓ Payment Received</div>
    </div>

    <div class="rcpt-amount-words">
      <strong>Amount in Words:</strong> <?php echo esc_html(ljw_num_to_words_inr($adv->adv_amount)); ?>
    </div>

    <div class="rcpt-section-title">📊 Payment Summary / பணப்பரிமாற்ற விவரம்</div>
    <table class="rcpt-table">
      <tbody>
        <tr><td>Advance Amount / முன்பணம்</td><td class="money"><?php echo ljw_money($adv->adv_amount); ?></td></tr>
        <tr><td>Gold Rate That Day / அந்த நாள் விலை</td><td class="money"><?php echo ljw_money($adv->adv_rate); ?> / gram</td></tr>
        <tr><td>Gold Bought / வாங்கிய தங்கம்</td><td class="money"><?php echo ljw_weight($adv->gold_bought); ?></td></tr>
        <?php if (!empty($adv->payment_ref_number)) : ?>
          <tr><td>Payment Ref / UPI No.</td><td class="money" style="text-align:left;font-family:'Roboto Mono',monospace"><?php echo esc_html($adv->payment_ref_number); ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($adv->note)) : ?>
          <tr><td>Note / குறிப்பு</td><td class="money" style="text-align:left;font-family:'Poppins',sans-serif;font-weight:500"><?php echo esc_html($adv->note); ?></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php if (!empty($adv->payment_proof_image)) : ?>
      <div class="rcpt-pay-proof">📎 Payment Proof: <img src="<?php echo esc_url($adv->payment_proof_image); ?>" onclick="lbOpenGlobal(this.src)"></div>
    <?php endif; ?>

    <?php
      global $wpdb;
      $all_adv_sum = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(adv_amount),0) FROM {$wpdb->prefix}ljw_advances WHERE bill_id=%d",(int)$bill->id));
      $all_adv_gold = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(gold_bought),0) FROM {$wpdb->prefix}ljw_advances WHERE bill_id=%d",(int)$bill->id));
    ?>
    <div class="rcpt-section-title">📋 Bill Overall Status / பில் நிலை</div>
    <div class="rcpt-amount-box">
      <div class="rcpt-amount-row"><span>Bill Number</span><span><?php echo esc_html($bill->bill_no); ?></span></div>
      <div class="rcpt-amount-row"><span>Old Gold (Net 916)</span><span><?php echo ljw_weight($bill->net_916); ?></span></div>
      <div class="rcpt-amount-row"><span>Total Advances So Far</span><span><?php echo ljw_money($all_adv_sum); ?></span></div>
      <div class="rcpt-amount-row"><span>Total Gold Bought</span><span><?php echo ljw_weight($all_adv_gold); ?></span></div>
      <?php if ($bill->bill_phase === 'final') :
        $adv_wc_paid_direct = (float)($bill->work_charge_paid_direct_amount ?? 0) > 0;
        $adv_grand_total_display = (float)$bill->grand_total - ($adv_wc_paid_direct ? (float)$bill->work_charge_paid_direct_amount : 0);
      ?>
        <div class="rcpt-amount-row grand"><span>Grand Total<?php echo $adv_wc_paid_direct ? ' (Work Charge already paid)' : ''; ?></span><span><?php echo ljw_money($adv_grand_total_display); ?></span></div>
        <?php if ((float)($bill->discount_amount ?? 0) > 0) : ?>
          <div class="rcpt-amount-row"><span>🏷️ Discount Given</span><span>- <?php echo ljw_money($bill->discount_amount); ?></span></div>
        <?php endif; ?>
        <div class="rcpt-amount-row balance">
          <span><?php echo ((float)$bill->balance_amount>=0)?'Balance to Pay':'Excess Advance'; ?></span>
          <span><?php echo ljw_money(abs((float)$bill->balance_amount)); ?></span>
        </div>
      <?php else : ?>
        <div class="rcpt-amount-row" style="opacity:.8"><span style="font-style:italic">Final billing pending</span><span></span></div>
      <?php endif; ?>
    </div>

    <div class="rcpt-qr-section">
      <div class="qr-title">🔍 Scan for This Receipt Anytime</div>
      <img src="<?php echo esc_url($qr); ?>">
      <div class="qr-billno"><?php echo esc_html($adv->receipt_no ?: $bill->bill_no); ?></div>
      <div class="qr-hint">Keep this receipt safe for future reference</div>
    </div>

    <div class="rcpt-sign">
      <div class="rcpt-sign-box">Customer Signature<br><small>வாடிக்கையாளர்</small></div>
      <div class="rcpt-sign-box">Authorized Signatory<br><small>உரிமையாளர்</small></div>
    </div>
  </div>

  <div class="rcpt-footer">🙏 நன்றி · Thank You for the Payment 🙏</div>
</div>

<?php if (!empty($adv->payment_proof_image)) : ?>
<div class="rcpt-lightbox" id="lbGlobal" onclick="if(event.target.id==='lbGlobal')this.classList.remove('show')">
  <button class="rcpt-lightbox-close" onclick="document.getElementById('lbGlobal').classList.remove('show')">✕</button>
  <img id="lbGlobalImg" src="">
</div>
<?php endif; ?>

<div class="rcpt-btns">
  <button class="rcpt-btn print" onclick="window.print()">🖨️ Print / Save PDF</button>
  <button class="rcpt-btn wa" onclick="shareWA()">📱 Send WhatsApp</button>
  <a class="rcpt-btn tag" href="<?php echo esc_url(ljw_bill_url((int)$bill->id)); ?>" target="_blank">📋 View Full Bill</a>
</div>

<script>
function lbOpenGlobal(s){const el=document.getElementById('lbGlobalImg');if(!el)return;el.src=s;document.getElementById('lbGlobal').classList.add('show')}
function shareWA(){
  const ph='<?php echo esc_js($bill->customer_phone); ?>';
  if(!ph||ph.length!==10){alert('Valid phone required');return}
  const url=<?php echo wp_json_encode($rcpt_url); ?>;
  const msg=`🙏 வணக்கம் <?php echo esc_js($bill->customer_name); ?>!

*Lakshmanan Jewel Works*
💰 *Advance Payment Receipt*

Receipt No: <?php echo esc_js($adv->receipt_no ?: '#'.$adv->id); ?>
Bill No: <?php echo esc_js($bill->bill_no); ?>
Date: <?php echo esc_js($adv->adv_date ?: $bill->bill_date); ?>

*✓ Amount Received: ₹<?php echo esc_js(number_format((float)$adv->adv_amount,2)); ?>*
Payment Mode: <?php echo esc_js($adv->payment_mode ?: 'Cash'); ?>
Gold Bought: <?php echo esc_js(number_format((float)$adv->gold_bought,3)); ?> g

📊 *Overall Bill Status:*
Total Advances So Far: ₹<?php echo esc_js(number_format($all_adv_sum,2)); ?>
Total Gold: <?php echo esc_js(number_format($all_adv_gold,3)); ?> g

🔍 View this receipt:
${url}

Contact: 94863 37947`;
  window.open('https://wa.me/91'+ph+'?text='+encodeURIComponent(msg),'_blank');
}
</script>
</body></html>
    <?php
}

/* =========================================================
   ORDER TAG
========================================================= */
function ljw_render_order_tag($bill) {
    $bill_url = ljw_bill_url((int)$bill->id);
    $qr = ljw_qr_image_url($bill_url, 260);
    $status = ljw_status_meta($bill->order_status ?: 'received');
    ?><!DOCTYPE html>
<html><head><meta charset="UTF-8"><title>Tag - <?php echo esc_html($bill->bill_no); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;padding:16px;background:#eee;font-family:'Poppins',Arial,sans-serif;display:flex;justify-content:center}
.tag{width:320px;background:#fff;border:2px dashed #6E1423;border-radius:14px;padding:18px;text-align:center}
.tag h2{margin:0 0 2px;font-size:16px;color:#6E1423}
.tag .sub{font-size:11px;color:#8a7a5f;margin-bottom:10px}
.tag img.qr{width:180px;height:180px;margin:8px auto;display:block}
.tag .billno{font-size:18px;font-weight:800;color:#4A0E18;letter-spacing:1px;margin-top:6px}
.tag .row{font-size:13px;margin-top:6px;color:#2B2018}
.tag .row b{color:#6E1423}
.tag .status{display:inline-block;margin-top:10px;padding:5px 14px;border-radius:20px;color:#fff;font-size:12px;font-weight:700}
.btn{margin-top:16px;border:none;background:#6E1423;color:#fff;padding:10px 20px;border-radius:999px;font-weight:700;cursor:pointer}
@media print{body{background:#fff}.btn{display:none}}
</style></head><body>
<div class="tag">
  <h2>லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</h2>
  <div class="sub">Lakshmanan Jewel Works — Order Tag</div>
  <img class="qr" src="<?php echo esc_url($qr); ?>">
  <div class="billno"><?php echo esc_html($bill->bill_no); ?></div>
  <div class="row"><b>Customer:</b> <?php echo esc_html($bill->customer_name); ?></div>
  <?php if ($bill->bill_phase === 'direct') : ?>
    <div class="row"><b>Items:</b> <?php echo number_format((float)$bill->items_total_weight,3); ?> g total</div>
    <div class="row"><b>Grand Total:</b> <?php echo ljw_money($bill->grand_total); ?></div>
  <?php else : ?>
    <div class="row"><b>Old Gold:</b> <?php echo ljw_weight($bill->old_weight); ?> @ <?php echo number_format((float)$bill->old_purity,2); ?>%</div>
    <div class="row"><b>Net 916:</b> <?php echo ljw_weight($bill->net_916); ?></div>
  <?php endif; ?>
  <?php if (!empty($bill->expected_delivery)) : ?>
    <div class="row"><b>Expected:</b> <?php echo esc_html($bill->expected_delivery); ?></div>
  <?php endif; ?>
  <div class="status" style="background:<?php echo esc_attr($status['color']); ?>"><?php echo esc_html($status['icon'].' '.$status['label']); ?></div>
</div>
<script>window.onload=function(){setTimeout(function(){window.print()},300)}</script>
<button class="btn" onclick="window.print()" style="position:fixed;bottom:20px">🖨️ Print</button>
</body></html>
    <?php
}

/* =========================================================
   RECEIPT 3: FULL FINAL STATEMENT
========================================================= */
function ljw_render_bill_page($bill, $advances = [], $items = []) {
    global $wpdb;
    $is_staff = current_user_can('manage_options');
    $bill_url = ljw_bill_url((int)$bill->id);
    $qr = ljw_qr_image_url($bill_url, 260);
    $is_final  = $bill->bill_phase === 'final';
    $is_direct = $bill->bill_phase === 'direct';
    $has_items = $is_final || $is_direct;
    $ajax_url  = admin_url('admin-ajax.php');
    $nonce     = wp_create_nonce('ljw_nonce');
    $any_lb_image = !empty($bill->payment_proof_image);
    foreach ($advances as $a) { if (!empty($a->payment_proof_image)) $any_lb_image = true; }
    foreach ($items as $it) { if (!empty($it->item_image) || !empty($it->item_test_image)) $any_lb_image = true; }

    // If this bill used an "Extra Gold Credit" earned from an earlier bill,
    // fetch that earlier bill's number + date so we can show the customer
    // exactly where it came from (not just the weight/amount).
    $ljw_credit_origin = null;
    if ((float)($bill->applied_credit_weight ?? 0) > 0 && !empty($bill->applied_credit_id)) {
        $ljw_credit_origin = $wpdb->get_row($wpdb->prepare(
            "SELECT gc.created_at AS credit_created_at, b.bill_no AS origin_bill_no, b.id AS origin_bill_id, b.final_bill_date, b.bill_date
             FROM {$wpdb->prefix}ljw_gold_credits gc
             JOIN {$wpdb->prefix}ljw_bills b ON b.id = gc.source_bill_id
             WHERE gc.id=%d",
            (int)$bill->applied_credit_id
        ));
    }
    ?><!DOCTYPE html>
<html lang="ta"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?php echo esc_html($bill->bill_no); ?> - Statement</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Noto+Sans+Tamil:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@500;600&display=swap" rel="stylesheet">
<?php echo ljw_receipt_shared_css(); ?>
<style>
.item-tbl{font-size:10.5px}
.item-tbl th,.item-tbl td{padding:5px 4px}
.item-tbl .iname{font-weight:700;color:#6E1423;white-space:normal}
.item-tbl td:nth-child(2),.item-tbl td:nth-child(3){text-align:center}
.item-tbl .rcpt-item-thumb{width:36px;height:36px;margin:0}
.item-tbl-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch;border-radius:10px}
.item-tbl-hint{font-size:10.5px;color:#8a7a5f;text-align:right;margin:4px 2px 0;display:none}
@media(max-width:900px){.item-tbl-hint{display:block}}
@media print{
  .item-tbl-scroll{overflow:visible}
  .item-tbl-hint{display:none!important}
  .item-tbl{font-size:8.5px}
  .item-tbl th,.item-tbl td{padding:3px 2px}
  .item-tbl .rcpt-item-thumb{width:24px;height:24px}
}
</style>
</head><body>
<div class="rcpt-wrap">
  <?php echo ljw_receipt_header_html(); ?>
  <div class="rcpt-title-bar"><?php
    if ($is_direct) echo '💎 New Sale Bill / புதிய நகை பில்';
    elseif ($is_final) echo '📋 Final Bill Statement / இறுதி பில்';
    else echo '📥 Order Statement';
  ?></div>
  <div class="rcpt-meta">
    <div class="rcpt-meta-item"><strong>Bill No:</strong> <?php echo esc_html($bill->bill_no); ?></div>
    <div class="rcpt-meta-item"><strong>Order Date:</strong> <?php echo esc_html($bill->bill_date); ?></div>
    <?php if ($has_items && $bill->final_bill_date) : ?>
      <div class="rcpt-meta-item"><strong><?php echo $is_direct ? 'Sale Date' : 'Final Bill Date'; ?>:</strong> <?php echo esc_html($bill->final_bill_date); ?></div>
    <?php endif; ?>
  </div>

  <div class="rcpt-body">
    <div class="rcpt-cust-grid">
      <div class="rcpt-cust-box"><small>👤 Customer Name</small><strong><?php echo esc_html($bill->customer_name); ?></strong></div>
      <div class="rcpt-cust-box"><small>📱 Phone</small><strong><?php echo esc_html($bill->customer_phone); ?></strong></div>
      <div class="rcpt-cust-box"><small>🏡 Village</small><strong><?php echo esc_html($bill->customer_village ?: '—'); ?></strong></div>
      <div class="rcpt-cust-box"><small>📋 Status</small><strong><?php $s=ljw_status_meta($bill->order_status); echo esc_html($s['icon'].' '.$s['label']); ?></strong></div>
    </div>

    <?php
      $statuses = ljw_order_statuses();
      $cur_index = ljw_status_step_index($bill->order_status ?: 'received');
      $step_i = 0;
    ?>
    <div class="rcpt-order-track">
      <div class="rcpt-ot-title">Order Progress Tracker</div>
      <div class="rcpt-ot-steps">
        <?php foreach ($statuses as $key => $meta) :
          $cls = $step_i < $cur_index ? 'done' : ($step_i === $cur_index ? 'current' : '');
        ?>
          <div class="rcpt-ot-step <?php echo esc_attr($cls); ?>">
            <div class="dot"><?php echo $cls==='done'?'✓':esc_html($meta['icon']); ?></div>
            <div class="lbl"><?php echo esc_html($meta['label']); ?></div>
          </div>
        <?php $step_i++; endforeach; ?>
      </div>
    </div>

    <?php if (!$is_direct) : ?>
    <div class="rcpt-section-title">🪙 Old Gold Details / பழைய தங்கம்</div>
    <table class="rcpt-table">
      <tbody>
        <tr><td>Old Gold Weight</td><td class="money"><?php echo ljw_weight($bill->old_weight); ?></td></tr>
        <tr><td>Tested Purity</td><td class="money"><?php echo number_format((float)$bill->old_purity,2); ?>%</td></tr>
        <tr><td>Pure Weight</td><td class="money"><?php echo ljw_weight($bill->pure_weight); ?></td></tr>
        <tr><td>916 Weight</td><td class="money"><?php echo ljw_weight($bill->weight_916); ?></td></tr>
        <tr><td>Old Gold Stone Weight Deducted</td><td class="money"><?php echo ljw_weight($bill->stone_weight); ?></td></tr>
        <tr class="total-row"><td>NET 916 WEIGHT</td><td class="money"><?php echo ljw_weight($bill->net_916); ?></td></tr>
      </tbody>
    </table>

    <div class="rcpt-section-title">💰 All Advance Payments / அனைத்து முன்பணம்</div>
    <table class="rcpt-table">
      <thead><tr><th>#</th><th>Date</th><th>Receipt</th><th>Amount</th><th>Rate</th><th>Gold (g)</th><th>Mode</th><th>Ref / Proof</th></tr></thead>
      <tbody>
        <?php if (!empty($advances)) :
          $i=1;$sa=0;$sg=0;
          foreach ($advances as $a) :
            $sa += (float)$a->adv_amount; $sg += (float)$a->gold_bought;
        ?>
          <tr>
            <td><?php echo $i++; ?></td>
            <td><?php echo esc_html($a->adv_date ?: '—'); ?></td>
            <td style="font-size:11px"><?php echo esc_html($a->receipt_no ?: '—'); ?></td>
            <td class="money"><?php echo ljw_money($a->adv_amount); ?></td>
            <td class="money"><?php echo ljw_money($a->adv_rate); ?></td>
            <td class="money"><?php echo ljw_weight($a->gold_bought); ?></td>
            <td><?php echo esc_html($a->payment_mode ?: 'Cash'); ?></td>
            <td style="font-size:11px">
              <?php echo !empty($a->payment_ref_number) ? esc_html($a->payment_ref_number) : ''; ?>
              <?php if (!empty($a->payment_proof_image)) : ?>
                <img src="<?php echo esc_url($a->payment_proof_image); ?>" class="rcpt-item-thumb" onclick="lbOpen(this.src)">
              <?php endif; ?>
              <?php if (empty($a->payment_ref_number) && empty($a->payment_proof_image)) echo '—'; ?>
            </td>
          </tr>
        <?php endforeach; ?>
          <tr class="total-row">
            <td colspan="3"><strong>TOTAL</strong></td>
            <td class="money"><strong><?php echo ljw_money($sa); ?></strong></td>
            <td></td>
            <td class="money"><strong><?php echo ljw_weight($sg); ?></strong></td>
            <td></td>
            <td></td>
          </tr>
        <?php else : ?>
          <tr><td colspan="8">No advances recorded</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <?php if ($has_items && !empty($items)) : ?>
      <div class="rcpt-section-title">💍 Finished Items / செய்த நகைகள்</div>
      <div class="item-tbl-hint">⇔ Swipe to see all columns / மேலும் பார்க்க வலமாக நகர்த்தவும்</div>
      <div class="item-tbl-scroll">
      <table class="rcpt-table item-tbl">
        <thead>
          <tr>
            <th>#</th><th>Photo</th><th>Testing Photo</th><th>Item</th><th>Wt(g)</th><th>Stone(g)</th><th>Net(g)</th>
            <th>Wast%</th><th>Wast(g)</th><th>Disc%</th><th>Final(g)</th>
            <th>Gold Amt</th><th>Work</th><th>Total</th>
          </tr>
        </thead>
        <tbody>
          <?php $i=1; foreach ($items as $it) : ?>
            <tr>
              <td><?php echo $i++; ?></td>
              <td>
                <?php if (!empty($it->item_image)) : ?>
                  <img src="<?php echo esc_url($it->item_image); ?>" class="rcpt-item-thumb" onclick="lbOpen(this.src)">
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($it->item_test_image)) : ?>
                  <img src="<?php echo esc_url($it->item_test_image); ?>" class="rcpt-item-thumb" onclick="lbOpen(this.src)">
                <?php else : ?>
                  <span style="font-size:10px;color:#b6a06a">—</span>
                <?php endif; ?>
              </td>
              <td class="iname"><?php echo esc_html($it->item_name); ?></td>
              <td class="money"><?php echo number_format((float)$it->item_weight,3); ?></td>
              <td class="money"><?php echo number_format((float)$it->stone_weight,3); ?></td>
              <td class="money"><?php echo number_format((float)$it->net_weight,3); ?></td>
              <td class="money"><?php echo number_format((float)$it->wastage_pct,2); ?>%</td>
              <td class="money"><?php echo number_format((float)$it->wastage_weight,3); ?></td>
              <td class="money"><?php echo number_format((float)$it->discount_pct,2); ?>%</td>
              <td class="money"><?php echo number_format((float)$it->final_weight,3); ?></td>
              <td class="money"><?php echo number_format((float)$it->gold_amount,2); ?></td>
              <td class="money"><?php echo number_format((float)$it->work_charge,2); ?></td>
              <td class="money"><strong><?php echo number_format((float)$it->item_total,2); ?></strong></td>
            </tr>
          <?php endforeach; ?>
          <tr class="total-row">
            <td colspan="4"><strong>ALL TOTAL</strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_weight,3); ?></strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_stone,3); ?></strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_weight-(float)$bill->items_total_stone,3); ?></strong></td>
            <td></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_wastage_weight,3); ?></strong></td>
            <td></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_final_weight,3); ?></strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_gold_amount,2); ?></strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_work_charge,2); ?></strong></td>
            <td class="money"><strong><?php echo number_format((float)$bill->items_total_amount,2); ?></strong></td>
          </tr>
        </tbody>
      </table>
      </div>
    <?php endif; ?>

    <div class="rcpt-amount-box">
      <?php if ($has_items) : ?>
        <div class="rcpt-amount-row"><span>Gold Rate<?php echo $is_final ? ' (Final)' : ''; ?></span><span><?php echo ljw_money($bill->gold_rate_final); ?>/g</span></div>
        <div class="rcpt-amount-row"><span>Items Gold Amount</span><span><?php echo ljw_money($bill->items_total_gold_amount); ?></span></div>
        <?php
          $wc_is_gold      = (($bill->work_charge_mode ?? 'cash') === 'gold') && (float)($bill->work_charge_gold_weight ?? 0) > 0;
          $wc_gold_source  = $bill->work_charge_gold_source ?? 'old_advance';
          $wc_from_item    = $wc_is_gold && $wc_gold_source === 'item_gold';
          $wc_paid_direct  = (float)($bill->work_charge_paid_direct_amount ?? 0) > 0;
          // When the making charge was already collected in cash/UPI right at
          // final-billing time, keep the headline GRAND TOTAL consistent with
          // the live UI the staff saw while entering the final gold value —
          // net it out here too, instead of silently showing it added back in.
          $grand_total_display = (float)$bill->grand_total - ($wc_paid_direct ? (float)$bill->work_charge_paid_direct_amount : 0);
        ?>
        <div class="rcpt-amount-row"><span>Total Work Charge<?php echo $wc_is_gold ? ' 🪙 (taken as Gold, not cash)' : ''; ?></span><span><?php echo ljw_money($bill->items_total_work_charge); ?></span></div>
        <?php if ($wc_is_gold) : ?>
          <div class="rcpt-amount-row"><span>↳ Work Charge Gold Weight Deducted<?php echo $wc_from_item ? ' (from Item Gold)' : ' (from Old Gold + Advance)'; ?></span><span><?php echo ljw_weight($bill->work_charge_gold_weight); ?></span></div>
        <?php elseif ($wc_paid_direct) : ?>
        <?php else : ?>
          <div class="rcpt-amount-row" style="font-size:10.5px;opacity:.65;font-style:italic"><span>↳ Formula: Items Gold Amount (<?php echo ljw_money($bill->items_total_gold_amount); ?>) + Work Charge (<?php echo ljw_money($bill->items_total_work_charge); ?>) = Grand Total</span><span></span></div>
        <?php endif; ?>
        <div class="rcpt-amount-row grand"><span>GRAND TOTAL<?php echo $wc_from_item ? ' (Work Charge Gold already reduced)' : ($wc_is_gold ? ' (Gold Amount only)' : ($wc_paid_direct ? ' (Work Charge already paid, excluded)' : '')); ?></span><span><?php echo ljw_money($grand_total_display); ?></span></div>
      <?php endif; ?>
      <div class="rcpt-amount-row"><span><?php echo $is_direct ? 'Amount Received from Customer' : 'Total Advance Paid (cash)'; ?></span><span><?php echo ljw_money($bill->advance_total); ?></span></div>
      <?php if ($is_direct) : ?>
        <div class="rcpt-amount-row"><span>Payment Mode</span><span><?php echo esc_html($bill->payment_mode ?: 'Cash'); ?></span></div>
        <?php if (!empty($bill->payment_ref_number)) : ?>
          <div class="rcpt-amount-row"><span>Payment Ref / UPI No.</span><span><?php echo esc_html($bill->payment_ref_number); ?></span></div>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (!$is_direct) : ?>
        <div class="rcpt-amount-row"><span>Advance Gold Weight (cash)</span><span><?php echo ljw_weight($bill->advance_gold_weight); ?></span></div>
      <?php endif; ?>
      <?php if ($is_direct && (float)($bill->applied_credit_weight ?? 0) > 0) : ?>
        <div class="rcpt-amount-row"><span>✨ Extra Gold Credit Applied</span><span><?php echo ljw_weight($bill->applied_credit_weight); ?> (<?php echo ljw_money((float)$bill->applied_credit_weight * (float)$bill->gold_rate_final); ?>)</span></div>
        <?php if ($ljw_credit_origin) : ?>
          <div class="rcpt-amount-row" style="font-size:11px;opacity:.75"><span>↳ From Bill <a href="<?php echo esc_url(ljw_bill_url((int)$ljw_credit_origin->origin_bill_id)); ?>" style="color:inherit;text-decoration:underline"><?php echo esc_html($ljw_credit_origin->origin_bill_no); ?></a>, dated <?php echo esc_html($ljw_credit_origin->final_bill_date ?: $ljw_credit_origin->bill_date); ?></span><span style="font-weight:400"><?php echo esc_html(date_i18n('d M Y', strtotime($ljw_credit_origin->credit_created_at))); ?></span></div>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($is_final) : ?>
        <div class="rcpt-amount-row"><span>Old Gold Weight (Net 916)</span><span><?php echo ljw_weight($bill->net_916); ?></span></div>
        <?php if ((float)($bill->applied_credit_weight ?? 0) > 0) : ?>
          <div class="rcpt-amount-row"><span>✨ Extra Gold Credit Applied</span><span><?php echo ljw_weight($bill->applied_credit_weight); ?></span></div>
          <?php if ($ljw_credit_origin) : ?>
            <div class="rcpt-amount-row" style="font-size:11px;opacity:.75"><span>↳ From Bill <a href="<?php echo esc_url(ljw_bill_url((int)$ljw_credit_origin->origin_bill_id)); ?>" style="color:inherit;text-decoration:underline"><?php echo esc_html($ljw_credit_origin->origin_bill_no); ?></a>, dated <?php echo esc_html($ljw_credit_origin->final_bill_date ?: $ljw_credit_origin->bill_date); ?></span><span style="font-weight:400"><?php echo esc_html(date_i18n('d M Y', strtotime($ljw_credit_origin->credit_created_at))); ?></span></div>
          <?php endif; ?>
        <?php endif; ?>
        <?php $gross_credit_wt = (float)$bill->net_916 + (float)$bill->advance_gold_weight + (float)($bill->applied_credit_weight ?? 0); ?>
        <div class="rcpt-amount-row"><span>Gross Gold Credit (Old Gold + Advance<?php echo (float)($bill->applied_credit_weight ?? 0) > 0 ? ' + Extra Credit' : ''; ?>)</span><span><?php echo ljw_weight($gross_credit_wt); ?></span></div>
        <?php if ($wc_is_gold && !$wc_from_item) : ?>
          <div class="rcpt-amount-row"><span>↳ Less: Work Charge (Gold)</span><span>− <?php echo ljw_weight($bill->work_charge_gold_weight); ?></span></div>
          <div class="rcpt-amount-row"><span><strong>Net Gold Credit</strong></span><span><strong><?php echo ljw_weight($gross_credit_wt - (float)$bill->work_charge_gold_weight); ?></strong></span></div>
        <?php endif; ?>
        <div class="rcpt-amount-row"><span>Gold Credit Value @ Final Rate</span><span><?php echo ljw_money($bill->advance_value_today); ?></span></div>
      <?php endif; ?>
      <?php if ($has_items && (float)($bill->discount_amount ?? 0) > 0) : ?>
        <div class="rcpt-amount-row"><span>🏷️ Discount Given</span><span>- <?php echo ljw_money($bill->discount_amount); ?></span></div>
      <?php endif; ?>
      <?php if ($has_items && (float)($bill->excess_paid_direct_amount ?? 0) > 0) :
        $ex_mode  = $bill->excess_paid_direct_mode ?: 'cash';
        $ex_label = $ex_mode === 'gold' ? '🪙 Excess Paid Direct (Gold, in hand)' : '🤝 Excess Paid Direct (Cash/UPI, in hand)';
      ?>
        <div class="rcpt-amount-row">
          <span><?php echo $ex_label; ?></span>
          <span>
            <?php echo ljw_money($bill->excess_paid_direct_amount); ?>
            <?php if ($ex_mode === 'gold' && (float)$bill->gold_rate_final > 0) : ?>
              <small style="display:block;font-weight:400;opacity:.75"><?php echo ljw_weight($bill->excess_paid_direct_amount / $bill->gold_rate_final); ?></small>
            <?php endif; ?>
          </span>
        </div>
      <?php endif; ?>
      <?php if ($has_items) : ?>
        <div class="rcpt-amount-row balance">
          <?php if ((float)($bill->excess_paid_direct_amount ?? 0) > 0) : ?>
            <span>✅ Balance — Fully Settled</span><span>₹0.00</span>
          <?php else : ?>
            <span><?php echo ((float)$bill->balance_amount>=0)?'💵 Balance to Collect':'💰 Excess Amount (→ saved as Gold Credit)'; ?></span>
            <span><?php echo ljw_money(abs((float)$bill->balance_amount)); ?></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php
      // Any gold credit this bill has ever produced (active OR fully used) —
      // fetched by source_bill_id regardless of status, so we can always show
      // the customer + staff exactly how much was created and how it was used.
      $ljw_credit_here = $wpdb->get_row($wpdb->prepare(
          "SELECT id, credit_weight, used_weight, returned_weight, remaining_weight, status, created_at FROM {$wpdb->prefix}ljw_gold_credits WHERE source_bill_id=%d",
          (int)$bill->id
      ));
      $ljw_credit_usage_here = [];
      $ljw_credit_returns_here = [];
      if ($ljw_credit_here) {
        if ((float)$ljw_credit_here->used_weight > 0) {
          $ljw_credit_usage_here = $wpdb->get_results($wpdb->prepare(
              "SELECT used_bill_no, used_bill_id, weight_used, created_at FROM {$wpdb->prefix}ljw_gold_credit_usage WHERE credit_id=%d ORDER BY created_at ASC",
              (int)$ljw_credit_here->id
          ));
        }
        if ((float)$ljw_credit_here->returned_weight > 0) {
          $ljw_credit_returns_here = $wpdb->get_results($wpdb->prepare(
              "SELECT weight_returned, amount_returned, return_mode, note, created_at FROM {$wpdb->prefix}ljw_gold_credit_returns WHERE credit_id=%d ORDER BY created_at ASC",
              (int)$ljw_credit_here->id
          ));
        }
      }
    ?>
    <?php if ($ljw_credit_here && (float)$ljw_credit_here->credit_weight > 0) : ?>
      <div class="rcpt-amount-box" style="background:rgba(184,134,11,.09);border:1px solid rgba(184,134,11,.35);color:#4A0E18">
        <div class="rcpt-amount-row" style="border-bottom-color:rgba(184,134,11,.25)"><span>✨ Total Gold Credit Created (this bill's excess)</span><span style="color:#6E1423"><?php echo ljw_weight($ljw_credit_here->credit_weight); ?></span></div>
        <div class="rcpt-amount-row" style="border-bottom-color:rgba(184,134,11,.25);font-size:11px;opacity:.8"><span>Created on</span><span style="color:#4A0E18;font-weight:400"><?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($ljw_credit_here->created_at))); ?></span></div>
        <?php if ((float)$ljw_credit_here->remaining_weight > 0.0009) : ?>
          <div class="rcpt-amount-row" style="border-bottom-color:rgba(184,134,11,.25)"><span>Available for Next Order</span><span style="color:#6E1423"><?php echo ljw_weight($ljw_credit_here->remaining_weight); ?></span></div>
        <?php elseif ($ljw_credit_here->status === 'returned') : ?>
          <div class="rcpt-amount-row"><span>Status</span><span style="color:#6E1423">↩️ Fully Returned to Customer</span></div>
        <?php else : ?>
          <div class="rcpt-amount-row"><span>Status</span><span style="color:#6E1423">✅ Fully Used</span></div>
        <?php endif; ?>
        <?php if (!empty($ljw_credit_usage_here)) : ?>
          <div style="margin-top:10px;padding-top:10px;border-top:1px dashed rgba(184,134,11,.4)">
            <div style="font-size:11.5px;font-weight:700;color:#6E1423;margin-bottom:6px">📜 Used In (எங்க customer இந்த credit-ஐ use பண்ணாரு):</div>
            <?php foreach ($ljw_credit_usage_here as $u) : ?>
              <div class="rcpt-amount-row" style="border-bottom-color:rgba(184,134,11,.2);font-size:12.5px">
                <span>Bill <a href="<?php echo esc_url(ljw_bill_url((int)$u->used_bill_id)); ?>" style="color:#6E1423;font-weight:700;text-decoration:underline"><?php echo esc_html($u->used_bill_no); ?></a> — <?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($u->created_at))); ?></span>
                <span style="color:#6E1423"><?php echo ljw_weight($u->weight_used); ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($ljw_credit_returns_here)) : ?>
          <div style="margin-top:10px;padding-top:10px;border-top:1px dashed rgba(184,134,11,.4)">
            <div style="font-size:11.5px;font-weight:700;color:#6E1423;margin-bottom:6px">↩️ Returned to Customer Directly:</div>
            <?php foreach ($ljw_credit_returns_here as $ret) : ?>
              <div class="rcpt-amount-row" style="border-bottom-color:rgba(184,134,11,.2);font-size:12.5px">
                <span><?php echo $ret->return_mode === 'gold' ? '🪙 Gold' : '💵 Cash'; ?> — <?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($ret->created_at))); ?><?php echo !empty($ret->note) ? ' ('.esc_html($ret->note).')' : ''; ?></span>
                <span style="color:#6E1423"><?php echo ljw_weight($ret->weight_returned); ?> (<?php echo ljw_money($ret->amount_returned); ?>)</span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($is_staff && (float)$ljw_credit_here->remaining_weight > 0.0009) : ?>
          <div id="gcReturnWrap" style="margin-top:12px;padding-top:12px;border-top:1px dashed rgba(184,134,11,.4)">
            <div style="font-size:11.5px;font-weight:700;color:#6E1423;margin-bottom:6px">🤝 Excess-ஐ Customer-கிட்ட நேரடியா Return பண்றீங்களா?</div>
            <table class="ljw-field-table">
              <tr><td class="label">Weight to Return (g)</td><td><input type="number" step="0.001" min="0" max="<?php echo esc_attr($ljw_credit_here->remaining_weight); ?>" id="gcReturnWeight" placeholder="0.000"></td></tr>
              <tr><td class="label">Mode</td><td>
                <select id="gcReturnMode">
                  <option value="cash">💵 Cash Equivalent</option>
                  <option value="gold">🪙 Physical Gold</option>
                </select>
              </td></tr>
              <tr><td class="label">Note (optional)</td><td><input type="text" id="gcReturnNote"></td></tr>
            </table>
            <button type="button" class="rcpt-btn delivered" id="gcReturnBtn" data-credit-id="<?php echo (int)$ljw_credit_here->id; ?>" style="margin-top:8px">↩️ Return to Customer</button>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($is_direct && !empty($bill->payment_proof_image)) : ?>
      <div class="rcpt-pay-proof" style="margin-top:12px">📎 Payment Proof: <img src="<?php echo esc_url($bill->payment_proof_image); ?>" onclick="lbOpen(this.src)"></div>
    <?php endif; ?>

    <?php if ($has_items) : ?>
      <div class="rcpt-amount-words">
        <strong>Grand Total in Words:</strong> <?php echo esc_html(ljw_num_to_words_inr($grand_total_display ?? $bill->grand_total)); ?>
      </div>
    <?php endif; ?>

    <?php if (in_array($bill->order_status, ['delivered','settled'], true)) :
      $bp_tbl = $wpdb->prefix.'ljw_balance_payments';
      $bpayments = $wpdb->get_results($wpdb->prepare("SELECT * FROM $bp_tbl WHERE bill_id=%d ORDER BY payment_date ASC, created_at ASC", (int)$bill->id));
      $bp_collected = 0; foreach ($bpayments as $bp) { $bp_collected += (float)$bp->amount; }
      $bp_pending = (float)$bill->balance_amount;
    ?>
    <div class="rcpt-section-title">💰 Balance Collection (Post-Delivery) / மீதி வசூல்</div>
    <div class="rcpt-amount-box" id="bpBox">
      <?php if ($has_items && (float)($bill->discount_amount ?? 0) > 0) : ?>
        <div class="rcpt-amount-row"><span>🏷️ Total Discount Given (already applied above)</span><span>- <?php echo ljw_money($bill->discount_amount); ?></span></div>
      <?php endif; ?>
      <?php if (!empty($bpayments)) : ?>
        <table class="rcpt-table" style="margin-bottom:10px">
          <thead><tr><th>Date</th><th>Receipt No</th><th class="money">Amount</th><th class="money">Discount</th><th>Mode</th><th></th></tr></thead>
          <tbody id="bpRowsTbody">
            <?php $bp_disc_total = 0; foreach ($bpayments as $bp) : $bp_disc_total += (float)($bp->discount_amount ?? 0); ?>
              <tr id="bpRow<?php echo (int)$bp->id; ?>">
                <td><?php echo esc_html(date_i18n('d M Y', strtotime($bp->payment_date))); ?></td>
                <td><?php echo esc_html($bp->receipt_no); ?></td>
                <td class="money"><?php echo ljw_money($bp->amount); ?></td>
                <td class="money"><?php echo ((float)($bp->discount_amount ?? 0) > 0) ? ljw_money($bp->discount_amount) : '—'; ?></td>
                <td><?php echo esc_html($bp->payment_mode); ?></td>
                <td><?php if ($is_staff) : ?><button type="button" class="bp-del-btn" data-pay-id="<?php echo (int)$bp->id; ?>" style="background:none;border:1px solid #B23A2E;color:#B23A2E;border-radius:5px;padding:2px 8px;cursor:pointer">✕</button><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <div class="rcpt-amount-row"><span>Total Collected So Far (cash)</span><span><?php echo ljw_money($bp_collected); ?></span></div>
        <?php if ($bp_disc_total > 0) : ?>
          <div class="rcpt-amount-row"><span>🏷️ Additional Discount (Post-Delivery)</span><span>- <?php echo ljw_money($bp_disc_total); ?></span></div>
        <?php endif; ?>
      <?php else : ?>
        <div class="rcpt-amount-row" style="opacity:.8"><span style="font-style:italic">No collections recorded yet</span><span></span></div>
      <?php endif; ?>

      <?php if ($bill->order_status === 'settled' || $bp_pending <= 0.004) : ?>
        <div class="rcpt-amount-row balance" style="background:rgba(15,81,50,.15);border-color:rgba(15,81,50,.4)">
          <span>💯 Fully Settled<?php echo !empty($bill->settled_at) ? ' — '.esc_html(date_i18n('d M Y, h:i A', strtotime($bill->settled_at))) : ''; ?></span><span>₹0.00</span>
        </div>
      <?php else : ?>
        <div class="rcpt-amount-row balance">
          <span>Pending Balance</span><span><?php echo ljw_money($bp_pending); ?></span>
        </div>
        <?php if ($is_staff) : ?>
        <div id="bpFormWrap" style="margin-top:14px;padding-top:14px;border-top:1px dashed rgba(228,197,103,.3)">
          <table class="ljw-field-table">
            <tr><td class="label">Payment Date</td><td><input type="date" id="bpDate" value="<?php echo esc_attr(current_time('Y-m-d')); ?>"></td></tr>
            <tr><td class="label">Amount Received (₹)</td><td><input type="number" step="0.01" id="bpAmount" placeholder="0.00"></td></tr>
            <tr><td class="label">Discount Amount (₹)<small style="display:block;opacity:.7;font-weight:400">Customer ku இப்போ கொடுக்கும் discount</small></td><td><input type="number" step="0.01" id="bpDiscount" placeholder="0.00"></td></tr>
            <tr><td class="label">Payment Mode</td><td>
              <select id="bpPayMode">
                <option>Cash</option><option>UPI / GPay</option><option>Bank Transfer</option><option>Cheque</option><option>Card</option>
              </select>
            </td></tr>
            <tr><td class="label">Payment Ref / UPI No. (optional)</td><td><input type="text" id="bpPayRef"></td></tr>
            <tr><td class="label">Note (optional)</td><td><input type="text" id="bpNote"></td></tr>
          </table>
          <div style="font-size:11px;color:#8a7a5f;margin-top:6px">Amount Received + Discount சேர்ந்து Pending Balance-ஐ தாண்டக்கூடாது.</div>
          <button type="button" class="rcpt-btn delivered" id="bpAddBtn" data-bill-id="<?php echo (int)$bill->id; ?>" style="margin-top:8px">💾 Record Collection</button>
        </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="rcpt-qr-section">
      <div class="qr-title">🔍 Scan to View This Bill Anytime</div>
      <img src="<?php echo esc_url($qr); ?>">
      <div class="qr-billno"><?php echo esc_html($bill->bill_no); ?></div>
    </div>

    <div class="rcpt-sign">
      <div class="rcpt-sign-box">Customer Signature<br><small>வாடிக்கையாளர்</small></div>
      <div class="rcpt-sign-box">For Lakshmanan Jewel Works<br><small>உரிமையாளர்</small></div>
    </div>
  </div>

  <div class="rcpt-footer">🙏 நன்றி வணக்கம் · Thank You for Choosing Us 🙏</div>
</div>

<?php if ($any_lb_image) : ?>
<div class="rcpt-lightbox" id="lb" onclick="if(event.target.id==='lb')this.classList.remove('show')">
  <button class="rcpt-lightbox-close" onclick="document.getElementById('lb').classList.remove('show')">✕</button>
  <img id="lbImg" src="">
</div>
<?php endif; ?>

<div class="rcpt-btns">
  <button class="rcpt-btn print" onclick="window.print()">🖨️ Print / PDF</button>
  <?php if ($is_staff) : ?>
  <button class="rcpt-btn wa" onclick="shareWA()">📱 WhatsApp</button>
  <button class="rcpt-btn print" id="rcptPdfBtn" onclick="ljwDownloadPDF()">📄 Download PDF</button>
  <a class="rcpt-btn tag" href="<?php echo esc_url(ljw_bill_url((int)$bill->id, 'tag')); ?>" target="_blank">🏷️ Tag</a>
  <?php endif; ?>
  <?php if ($is_staff && !in_array($bill->order_status, ['delivered','settled'], true)) : ?>
    <button class="rcpt-btn delivered" id="rcptDeliveredBtn" data-bill-id="<?php echo (int)$bill->id; ?>">✅ Mark Delivered</button>
  <?php elseif ($bill->order_status === 'settled') :
    // If delivery and full settlement happened at the same moment (settled right on delivery),
    // show one combined line. If the balance was cleared later, show both dates separately.
    $same_moment = empty($bill->settled_at) || !$bill->delivered_at
        || abs(strtotime($bill->settled_at) - strtotime($bill->delivered_at)) < 60;
  ?>
    <?php if ($same_moment) : ?>
      <div class="rcpt-delivered-badge" id="rcptDeliveredBadge">💯 Delivered & Fully Settled<?php echo $bill->delivered_at ? ' — '.esc_html(date_i18n('d M Y, h:i A', strtotime($bill->delivered_at))) : ''; ?></div>
    <?php else : ?>
      <div class="rcpt-delivered-badge multi" id="rcptDeliveredBadge">
        <span>🎉 Delivered — <?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($bill->delivered_at))); ?></span>
        <span>💯 Fully Settled — <?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($bill->settled_at))); ?></span>
      </div>
    <?php endif; ?>
  <?php elseif ($bill->order_status === 'delivered') : ?>
    <div class="rcpt-delivered-badge" id="rcptDeliveredBadge">🎉 Delivered (Balance Pending)<?php echo $bill->delivered_at ? ' — '.esc_html(date_i18n('d M Y, h:i A', strtotime($bill->delivered_at))) : ''; ?></div>
  <?php endif; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script>
const LJW_AJAX = <?php echo wp_json_encode($ajax_url); ?>;
const LJW_NONCE = <?php echo wp_json_encode($nonce); ?>;

function lbOpen(s){const el=document.getElementById('lbImg');if(!el)return;el.src=s;document.getElementById('lb').classList.add('show')}
document.addEventListener('keydown',function(e){if(e.key==='Escape'){var b=document.getElementById('lb');if(b)b.classList.remove('show')}});

function ljwDownloadPDF(){
  const btn=document.getElementById('rcptPdfBtn');
  const el=document.querySelector('.rcpt-wrap');
  if(!el||typeof html2canvas==='undefined'||typeof window.jspdf==='undefined'){
    alert('PDF library load aagala. Internet connection check pannunga, try again pannunga.');
    return;
  }
  const orig=btn.textContent;
  btn.disabled=true;btn.textContent='Generating PDF...';
  html2canvas(el,{scale:2,useCORS:true,backgroundColor:'#ffffff'}).then(function(canvas){
    const imgData=canvas.toDataURL('image/jpeg',0.95);
    const {jsPDF}=window.jspdf;
    const pdf=new jsPDF('p','pt','a4');
    const pageW=pdf.internal.pageSize.getWidth();
    const pageH=pdf.internal.pageSize.getHeight();
    const imgW=pageW;
    const imgH=canvas.height*(imgW/canvas.width);
    let heightLeft=imgH,pos=0;
    pdf.addImage(imgData,'JPEG',0,pos,imgW,imgH);
    heightLeft-=pageH;
    while(heightLeft>0){
      pos=heightLeft-imgH;
      pdf.addPage();
      pdf.addImage(imgData,'JPEG',0,pos,imgW,imgH);
      heightLeft-=pageH;
    }
    pdf.save('<?php echo esc_js($bill->bill_no); ?>.pdf');
    btn.disabled=false;btn.textContent=orig;
  }).catch(function(){
    alert('PDF generate panna mudiyala. Try again pannunga.');
    btn.disabled=false;btn.textContent=orig;
  });
}

function ljwCelebrate(title, subtitle){
  const colors=['#B8860B','#E4C567','#6E1423','#1F4B3F','#2E86AB','#D4AF37'];
  const container=document.createElement('div');
  container.style.cssText='position:fixed;inset:0;pointer-events:none;z-index:99998;overflow:hidden';
  document.body.appendChild(container);
  for(let i=0;i<70;i++){
    const p=document.createElement('div');
    const size=(Math.random()*8+6);
    const left=Math.random()*100;
    const delay=Math.random()*0.4;
    const duration=Math.random()*1.2+1.8;
    const rotate=Math.random()*360;
    const color=colors[Math.floor(Math.random()*colors.length)];
    const shape=Math.random()>0.5?'50%':'2px';
    p.style.cssText='position:absolute;top:-20px;left:'+left+'%;width:'+size+'px;height:'+size+'px;background:'+color+';border-radius:'+shape+';opacity:0.95;transform:rotate('+rotate+'deg);animation:ljwConfettiFall '+duration+'s ease-in '+delay+'s forwards';
    container.appendChild(p);
  }
  setTimeout(function(){container.remove();},3200);

  const overlay=document.createElement('div');
  overlay.style.cssText='position:fixed;inset:0;background:rgba(43,32,24,.55);z-index:99999;display:flex;align-items:center;justify-content:center;animation:ljwFadeIn .25s ease';
  overlay.innerHTML='<div style="background:linear-gradient(160deg,#fffdf5,#fff6df);border:3px solid #E4C567;border-radius:20px;padding:36px 40px;text-align:center;max-width:340px;box-shadow:0 20px 60px rgba(0,0,0,.35);animation:ljwPopIn .4s cubic-bezier(.34,1.56,.64,1)">'
    +'<div style="font-size:52px;line-height:1;margin-bottom:10px">🎉</div>'
    +'<div style="font-size:20px;font-weight:800;color:#6E1423;margin-bottom:6px">'+title+'</div>'
    +'<div style="font-size:14px;color:#8a7a5f">'+(subtitle||'')+'</div>'
    +'</div>';
  document.body.appendChild(overlay);
  overlay.addEventListener('click',function(){overlay.remove()});
  setTimeout(function(){overlay.remove()},2600);

  if(!document.getElementById('ljwConfettiStyle')){
    const st=document.createElement('style');
    st.id='ljwConfettiStyle';
    st.textContent='@keyframes ljwConfettiFall{to{transform:translateY(100vh) rotate(600deg);opacity:0}}@keyframes ljwFadeIn{from{opacity:0}to{opacity:1}}@keyframes ljwPopIn{0%{transform:scale(.5);opacity:0}100%{transform:scale(1);opacity:1}}';
    document.head.appendChild(st);
  }
}

(function(){
  const btn = document.getElementById('rcptDeliveredBtn');
  if (!btn) return;
  btn.addEventListener('click', function(){
    if (!confirm('இந்த ஆர்டரை Delivered ஆக மாற்றவா? / Mark this order as Delivered?')) return;
    btn.disabled = true;
    btn.textContent = 'Updating...';
    const params = new URLSearchParams();
    params.append('action', 'ljw_mark_delivered');
    params.append('nonce', LJW_NONCE);
    params.append('bill_id', btn.getAttribute('data-bill-id'));
    fetch(LJW_AJAX, { method: 'POST', body: params })
      .then(r => r.json())
      .then(res => {
        if (res.success) {
          ljwCelebrate('Delivered! 🎊','Order successfully marked as delivered');
          setTimeout(function(){location.reload();},1800);
        } else {
          alert('Error: ' + (res.data?.msg || 'Failed to update'));
          btn.disabled = false;
          btn.textContent = '✅ Mark Delivered';
        }
      })
      .catch(() => {
        alert('Network error. Please try again.');
        btn.disabled = false;
        btn.textContent = '✅ Mark Delivered';
      });
  });
})();

(function(){
  const addBtn = document.getElementById('bpAddBtn');
  if (addBtn) {
    addBtn.addEventListener('click', function(){
      const amt = parseFloat(document.getElementById('bpAmount').value) || 0;
      const disc = parseFloat(document.getElementById('bpDiscount').value) || 0;
      if (amt <= 0 && disc <= 0) { alert('Amount அல்லது Discount ஒரு valid மதிப்பு போடுங்க / Enter a valid amount or discount'); return; }
      let confirmMsg = '₹' + amt.toFixed(2) + ' balance collection-a save panna confirm-a?';
      if (disc > 0) confirmMsg = '₹' + amt.toFixed(2) + ' received + ₹' + disc.toFixed(2) + ' discount save panna confirm-a?';
      if (!confirm(confirmMsg)) return;
      addBtn.disabled = true;
      addBtn.textContent = 'Saving...';
      const params = new URLSearchParams();
      params.append('action', 'ljw_add_balance_payment');
      params.append('nonce', LJW_NONCE);
      params.append('bill_id', addBtn.getAttribute('data-bill-id'));
      params.append('paymentDate', document.getElementById('bpDate').value);
      params.append('amount', amt);
      params.append('discountAmount', disc);
      params.append('paymentMode', document.getElementById('bpPayMode').value);
      params.append('paymentRefNumber', document.getElementById('bpPayRef').value);
      params.append('note', document.getElementById('bpNote').value);
      fetch(LJW_AJAX, { method: 'POST', body: params })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            location.reload();
          } else {
            alert('Error: ' + (res.data?.msg || 'Failed to save'));
            addBtn.disabled = false;
            addBtn.textContent = '💾 Record Collection';
          }
        })
        .catch(() => {
          alert('Network error. Please try again.');
          addBtn.disabled = false;
          addBtn.textContent = '💾 Record Collection';
        });
    });
  }

  const gcBtn = document.getElementById('gcReturnBtn');
  if (gcBtn) {
    gcBtn.addEventListener('click', function(){
      const w = parseFloat(document.getElementById('gcReturnWeight').value) || 0;
      const mode = document.getElementById('gcReturnMode').value;
      if (w <= 0) { alert('Valid weight போடுங்க / Enter a valid weight'); return; }
      if (!confirm(w.toFixed(3) + 'g ('+ (mode==='gold' ? 'Physical Gold' : 'Cash Equivalent') +') customer-கிட்ட return பண்ணிட்டீங்கனு confirm பண்ணுங்க?')) return;
      gcBtn.disabled = true;
      gcBtn.textContent = 'Saving...';
      const params = new URLSearchParams();
      params.append('action', 'ljw_return_gold_credit');
      params.append('nonce', LJW_NONCE);
      params.append('credit_id', gcBtn.getAttribute('data-credit-id'));
      params.append('weight', w);
      params.append('mode', mode);
      params.append('note', document.getElementById('gcReturnNote').value);
      fetch(LJW_AJAX, { method: 'POST', body: params })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            location.reload();
          } else {
            alert('Error: ' + (res.data?.msg || 'Failed to save'));
            gcBtn.disabled = false;
            gcBtn.textContent = '↩️ Return to Customer';
          }
        })
        .catch(() => {
          alert('Network error. Please try again.');
          gcBtn.disabled = false;
          gcBtn.textContent = '↩️ Return to Customer';
        });
    });
  }

  document.querySelectorAll('.bp-del-btn').forEach(function(delBtn){
    delBtn.addEventListener('click', function(){
      if (!confirm('இந்த collection entry-ஐ delete பண்ணவா? / Delete this collection entry?')) return;
      delBtn.disabled = true;
      const params = new URLSearchParams();
      params.append('action', 'ljw_delete_balance_payment');
      params.append('nonce', LJW_NONCE);
      params.append('payment_id', delBtn.getAttribute('data-pay-id'));
      fetch(LJW_AJAX, { method: 'POST', body: params })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            location.reload();
          } else {
            alert('Error: ' + (res.data?.msg || 'Failed to delete'));
            delBtn.disabled = false;
          }
        })
        .catch(() => {
          alert('Network error. Please try again.');
          delBtn.disabled = false;
        });
    });
  });
})();

function shareWA(){
  const ph='<?php echo esc_js($bill->customer_phone); ?>';
  if(!ph||ph.length!==10){alert('Valid phone required');return}
  /* WhatsApp chat links can't auto-attach a file (WhatsApp platform limit) — so
     we download the bill as a PDF first, then open the chat with the message.
     Staff just needs to tap 📎 in WhatsApp and pick the just-downloaded PDF. */
  if(typeof ljwDownloadPDF==='function' && typeof html2canvas!=='undefined'){
    ljwDownloadPDF();
  }
  const url=<?php echo wp_json_encode($bill_url); ?>;
  const msg=`🙏 வணக்கம் <?php echo esc_js($bill->customer_name); ?>!

*Lakshmanan Jewel Works*
📋 *Full Bill Statement*

Bill No: <?php echo esc_js($bill->bill_no); ?>
Date: <?php echo esc_js($bill->bill_date); ?>

<?php if (!$is_direct) : ?>
🪙 Old Gold: <?php echo esc_js(number_format((float)$bill->old_weight,3)); ?>g @ <?php echo esc_js(number_format((float)$bill->old_purity,2)); ?>%
Net 916: <?php echo esc_js(number_format((float)$bill->net_916,3)); ?>g

<?php endif; ?>
💰 <?php echo $is_direct ? 'Amount Received' : 'Total Advance'; ?>: ₹<?php echo esc_js(number_format((float)$bill->advance_total,2)); ?>

<?php if ($has_items) : ?>
💍 *Items: <?php echo count($items); ?> pieces*
Grand Total: ₹<?php echo esc_js(number_format((float)($grand_total_display ?? $bill->grand_total),2)); ?>
<?php if ((float)($bill->discount_amount ?? 0) > 0) : ?>Discount Given: ₹<?php echo esc_js(number_format((float)$bill->discount_amount,2)); ?>
<?php endif; ?><?php echo ((float)$bill->balance_amount>=0)?'Balance':'Excess'; ?>: ₹<?php echo esc_js(number_format(abs((float)$bill->balance_amount),2)); ?>
<?php endif; ?>

🔍 View bill: ${url}

Contact: 94863 37947`;
  setTimeout(function(){
    window.open('https://wa.me/91'+ph+'?text='+encodeURIComponent(msg),'_blank');
  },600);
}
</script>
</body></html>
    <?php
}

/* =========================================================
   SHORTCODE: MAIN FORM (3 tabs with enhanced save flow)
========================================================= */
add_shortcode('ljw_billing', 'ljw_render_form');
function ljw_render_form() {
    $nonce = wp_create_nonce('ljw_nonce');
    $ajax  = admin_url('admin-ajax.php');
    $logo_left  = LJW_URL . 'logo-left.png';
    $logo_right = LJW_URL . 'logo-right.png';
    ob_start(); ?>
<style>
:root{--maroon:#6E1423;--maroon-dark:#4A0E18;--gold:#B8860B;--gold-light:#E4C567;--champagne:#F8F1DE;--ivory:#FFFDF7;--emerald:#1F4B3F;--ink:#2B2018;--line:#E3D6B4;--danger:#B23A2E;--wa:#25D366;--wa-dark:#128C7E;--blue:#2E86AB;--print:#4A5568;--print-dark:#2D3748}
*{box-sizing:border-box}
.ljw-wrap{max-width:1050px;margin:0 auto;background:var(--champagne);padding:18px;border-radius:12px;font-family:'Poppins',sans-serif;color:var(--ink)}

.ljw-header{background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));border-radius:18px;padding:26px 24px;color:var(--champagne);position:relative;overflow:hidden;box-shadow:0 10px 30px rgba(74,14,24,.3)}
.ljw-header::before{content:"";position:absolute;inset:0;background-image:repeating-linear-gradient(45deg,rgba(228,197,103,0.05) 0 2px,transparent 2px 14px);pointer-events:none}
.ljw-header-inner{position:relative;display:grid;grid-template-columns:auto 1fr auto;gap:20px;align-items:center}
.ljw-logo-side{width:130px;height:130px;object-fit:contain;background:rgba(255,253,247,0.95);border-radius:14px;padding:8px;border:2px solid var(--gold-light);box-shadow:0 4px 12px rgba(0,0,0,0.2)}
.ljw-logo-fallback{width:130px;height:130px;border-radius:14px;background:radial-gradient(circle at 32% 28%,#fffdf7,var(--gold-light) 75%);border:2px solid var(--gold-light);box-shadow:0 4px 12px rgba(0,0,0,0.2);display:none;align-items:center;justify-content:center;font-family:'Cormorant Garamond',serif;font-weight:800;font-size:30px;color:var(--maroon-dark);letter-spacing:.5px}
.ljw-brand-center{text-align:center;font-family:'Noto Sans Tamil','Poppins',sans-serif}
.ljw-brand-name{font-size:32px;font-weight:800;color:var(--gold-light);margin:6px 0;line-height:1.15;text-shadow:0 2px 10px rgba(0,0,0,0.35)}
.ljw-address{font-size:14px;color:#FFE9A8;margin:6px 0 2px;font-weight:500}
.ljw-owner-row{font-size:14px;color:var(--champagne);margin:6px 0;font-weight:500;display:flex;align-items:center;justify-content:center;gap:8px;flex-wrap:wrap}
.ljw-owner-name{font-weight:700;color:var(--gold-light)}
.ljw-phone-box{display:inline-flex;align-items:center;gap:5px;font-weight:600;color:var(--gold-light);background:rgba(228,197,103,0.12);padding:3px 10px;border-radius:20px;border:1px solid rgba(228,197,103,0.3)}
.ljw-hallmark-band{background:rgba(0,0,0,0.35);color:var(--gold-light);padding:9px 16px;margin-top:12px;font-size:15px;font-weight:600;text-align:center;border-radius:8px;border:1px solid rgba(228,197,103,0.4)}

.ljw-tabs{display:flex;gap:0;margin-top:18px;border-radius:14px 14px 0 0;overflow:hidden;border:2px solid var(--gold-light);border-bottom:none}
.ljw-tab{flex:1;padding:14px 10px;text-align:center;font-weight:700;font-size:14px;cursor:pointer;background:var(--ivory);color:var(--maroon-dark);border-right:1px solid var(--gold-light);transition:all .2s}
.ljw-tab:last-child{border-right:none}
.ljw-tab:hover{background:rgba(184,134,11,.08)}
.ljw-tab.active{background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));color:var(--gold-light);position:relative}
.ljw-tab.active::after{content:"";position:absolute;bottom:-2px;left:30%;right:30%;height:3px;background:var(--gold-light);border-radius:3px 3px 0 0}
.ljw-tab-icon{font-size:22px;display:block;margin-bottom:4px}
.ljw-tab-panel{display:none;border:2px solid var(--gold-light);border-top:none;border-radius:0 0 14px 14px;background:var(--ivory);padding:0}
.ljw-tab-panel.active{display:block}

/* ===== POSTER GENERATOR (Tab 6) ===== */
.ljw-pg-wrap{display:grid;grid-template-columns:340px 1fr;gap:0}
@media(max-width:800px){.ljw-pg-wrap{grid-template-columns:1fr}}
.ljw-pg-controls{padding:18px;border-right:1px solid var(--line);background:#FFFCF4}
@media(max-width:800px){.ljw-pg-controls{border-right:none;border-bottom:1px solid var(--line)}}
.ljw-pg-section{margin-bottom:20px}
.ljw-pg-section h4{margin:0 0 10px;font-size:13px;text-transform:uppercase;letter-spacing:.5px;color:var(--maroon-dark);display:flex;align-items:center;gap:6px}
.ljw-pg-section input,.ljw-pg-section textarea{margin-bottom:8px;font-size:13px}
.ljw-pg-save-details{width:100%;padding:9px;background:var(--gold);color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:12.5px}
.ljw-pg-save-details:hover{background:var(--gold-light);color:var(--maroon-dark)}
.ljw-pg-item-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;max-height:280px;overflow-y:auto;padding:4px;border:1px solid var(--line);border-radius:10px;background:#fff}
.ljw-pg-item{position:relative;border:2px solid transparent;border-radius:8px;overflow:hidden;cursor:pointer;background:#111;aspect-ratio:1/1}
.ljw-pg-item img{width:100%;height:100%;object-fit:cover;display:block;opacity:.92}
.ljw-pg-item .nm{position:absolute;left:0;right:0;bottom:0;background:rgba(0,0,0,.62);color:#fff;font-size:10px;padding:3px 4px;text-align:center;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ljw-pg-item.sel{border-color:var(--gold);box-shadow:0 0 0 2px var(--gold-light) inset}
.ljw-pg-item.sel::after{content:"✓";position:absolute;top:3px;right:4px;background:var(--gold);color:#fff;width:18px;height:18px;border-radius:50%;font-size:11px;display:flex;align-items:center;justify-content:center;font-weight:700}
.ljw-pg-item .del{position:absolute;top:3px;left:3px;width:19px;height:19px;border-radius:50%;border:none;background:rgba(178,58,46,.92);color:#fff;font-size:11px;line-height:1;cursor:pointer;display:flex;align-items:center;justify-content:center;font-weight:700;z-index:2;padding:0}
.ljw-pg-item .del:hover{background:#8B0000}
.ljw-pg-item-empty{grid-column:1/-1;padding:16px;text-align:center;font-size:12px;color:#8a7a5f}
.ljw-pg-rate-row{display:flex;gap:8px}
.ljw-pg-rate-row input{flex:1}
.ljw-pg-section input[type="date"]{color:var(--maroon-dark);font-weight:600}
.ljw-pg-addbtn{margin-top:8px;width:100%;padding:8px;background:#fff;border:1.5px dashed var(--gold);color:var(--maroon-dark);border-radius:8px;font-weight:600;font-size:12px;cursor:pointer}
.ljw-pg-addbtn:hover{background:rgba(184,134,11,.08)}
.ljw-pg-tmpl-row{display:flex;gap:6px;flex-wrap:wrap}
.ljw-pg-tmpl{width:34px;height:34px;border-radius:8px;cursor:pointer;border:2px solid transparent;flex-shrink:0}
.ljw-pg-tmpl.sel{border-color:var(--maroon-dark);box-shadow:0 0 0 2px var(--gold-light)}
.ljw-pg-tmpl-note{font-size:11px;color:#8a7a5f;margin-top:6px}
.ljw-pg-preview{padding:18px;background:#EFE6C8;display:flex;flex-direction:column;align-items:center;gap:14px}
.ljw-pg-canvas-wrap{width:100%;max-width:420px;border-radius:10px;overflow:hidden;box-shadow:0 10px 30px rgba(0,0,0,.25);background:#000}
.ljw-pg-canvas-wrap canvas{width:100%;display:block}
.ljw-pg-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:center;width:100%;max-width:420px}
.ljw-pg-actions button{flex:1;min-width:120px;padding:12px 10px;border:none;border-radius:10px;font-weight:700;font-size:13px;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px}
.ljw-pg-dl{background:linear-gradient(135deg,var(--gold),#8f6a08);color:#fff}
.ljw-pg-share{background:linear-gradient(135deg,var(--emerald),#123227);color:#fff}
.ljw-pg-wa{background:linear-gradient(135deg,var(--wa),var(--wa-dark));color:#fff}
.ljw-pg-actions button:active{transform:scale(.97)}
.ljw-pg-phone-row{width:100%;max-width:420px;display:flex;gap:8px}
.ljw-pg-phone-row input{flex:1}

.ljw-rate-card{background:linear-gradient(135deg,var(--emerald),#12332A);border-radius:16px;margin-top:18px;padding:20px;color:var(--champagne);box-shadow:0 8px 22px rgba(31,75,63,.25)}
.ljw-rate-top{display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.ljw-rate-title{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:700;color:var(--gold-light);display:flex;align-items:center;gap:8px}
.ljw-live-dot{width:9px;height:9px;border-radius:50%;background:#5FE39A;animation:ljwPulse 1.6s infinite}
@keyframes ljwPulse{0%{box-shadow:0 0 0 0 rgba(95,227,154,.55)}70%{box-shadow:0 0 0 8px rgba(95,227,154,0)}100%{box-shadow:0 0 0 0 rgba(95,227,154,0)}}
.ljw-rate-clock{font-family:'Roboto Mono',monospace;font-size:12.5px;color:#D8E8E0;text-align:right;line-height:1.4}
.ljw-clk-time{font-size:15px;font-weight:600;color:var(--gold-light)}
.ljw-rate-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.ljw-rate-box{background:rgba(255,255,255,.07);border:1px solid rgba(228,197,103,.25);border-radius:12px;padding:14px}
.ljw-rb-label{font-size:11.5px;text-transform:uppercase;letter-spacing:1px;color:var(--gold-light);margin-bottom:8px}
.ljw-rate-box input{width:100%;background:rgba(255,255,255,.1);border:1px solid rgba(228,197,103,.3);color:#fff;font-family:'Roboto Mono',monospace;font-weight:700;font-size:18px;padding:9px 10px;border-radius:6px}
.ljw-save-rate-btn{margin-top:8px;padding:7px 14px;background:var(--gold);color:#fff;border:none;border-radius:6px;cursor:pointer;font-weight:600;font-size:12px;width:100%}
.ljw-save-rate-btn:hover{background:var(--gold-light);color:var(--maroon-dark)}
.ljw-rb-updated{font-size:10.5px;color:#B9CFC3;margin-top:8px;font-style:italic}
.ljw-area-row{display:flex;align-items:center;gap:10px;margin-bottom:14px;font-size:13px;color:#D8E8E0}
.ljw-area-row input{max-width:200px;padding:8px 10px;border-radius:6px;border:1px solid rgba(228,197,103,.4);background:rgba(255,255,255,.08);color:var(--champagne);font-weight:600}

.ljw-card{background:var(--ivory);border:1px solid var(--line);border-radius:14px;margin-top:18px;overflow:hidden}
.ljw-card h2{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:700;margin:0;padding:14px 20px;background:linear-gradient(90deg,rgba(184,134,11,.12),transparent);border-bottom:1px solid var(--line);color:var(--maroon-dark);display:flex;align-items:center;gap:10px}
.ljw-num{width:26px;height:26px;border-radius:50%;background:var(--gold);color:#fff;font-size:13px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.ljw-field-table{width:100%;border-collapse:collapse}
.ljw-field-table tr{border-bottom:1px solid var(--line)}
.ljw-field-table tr:last-child{border-bottom:none}
.ljw-field-table td{padding:12px 20px;vertical-align:middle}
.ljw-field-table td.label{width:46%;font-size:14px;color:var(--maroon-dark);font-weight:500}
.ljw-field-table td.label small{display:block;font-weight:400;color:#8a7a5f;font-size:11.5px;margin-top:2px}
.ljw-wrap input,.ljw-wrap select,.ljw-wrap textarea{width:100%;padding:9px 12px;border:1px solid var(--line);border-radius:8px;font-size:14px;background:#fff;color:var(--ink)}
.ljw-wrap input:focus,.ljw-wrap select:focus{outline:none;border-color:var(--gold);box-shadow:0 0 0 3px rgba(184,134,11,0.15)}
.ljw-wrap input[readonly]{background:#FBF3D9;font-family:'Roboto Mono',monospace;font-weight:600;color:var(--emerald);border-color:var(--gold-light)}
.row-computed{background:rgba(31,75,63,.04)}

.ljw-phone-wrap{display:flex;gap:8px;align-items:center}
.ljw-phone-wrap input{flex:1}
.ljw-wa-btn{width:44px;height:44px;background:var(--wa);border:none;border-radius:10px;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 3px 8px rgba(37,211,102,.35);flex-shrink:0}
.ljw-wa-btn:hover{background:var(--wa-dark);transform:scale(1.08)}
.ljw-wa-btn:disabled{background:#ccc;cursor:not-allowed;box-shadow:none}
.ljw-wa-btn svg{width:24px;height:24px;fill:#fff}

.ljw-cust-history{margin-top:10px;background:rgba(31,75,63,.07);border:1px solid rgba(31,75,63,.25);border-left:4px solid var(--emerald);border-radius:8px;padding:10px 12px;font-size:12.5px;color:var(--emerald)}
.ljw-cust-history.pending{background:rgba(178,58,46,.07);border-color:rgba(178,58,46,.3);border-left-color:var(--danger);color:var(--danger)}
.ljw-cust-history .ch-title{font-weight:700;margin-bottom:4px;display:block}
.ljw-gold-credit-banner{margin-top:10px;background:rgba(184,134,11,.09);border:1px solid rgba(184,134,11,.35);border-left:4px solid #B8860B;border-radius:8px;padding:10px 12px;font-size:12.5px;color:#7a5c06}
.ljw-gold-credit-banner .gc-title{font-weight:700;margin-bottom:6px;display:block}
.ljw-gold-credit-banner .gc-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;padding:6px 8px;background:rgba(255,255,255,.55);border-radius:6px}
.ljw-gold-credit-banner .gc-row:last-child{margin-bottom:0}
.ljw-gold-credit-banner .gc-src{flex:1 1 auto;min-width:160px}
.ljw-gold-credit-banner .gc-amt-wrap{display:flex;align-items:center;gap:4px}
.ljw-gold-credit-banner .gc-amt-wrap input{width:70px;padding:3px 6px;border:1px solid rgba(184,134,11,.5);border-radius:5px;font-size:12px}
.ljw-gold-credit-banner .gc-apply-btn{background:#B8860B;color:#fff;border:none;border-radius:5px;padding:5px 10px;font-size:12px;font-weight:700;cursor:pointer}
.ljw-gold-credit-banner .gc-apply-btn.applied{background:#1F4B3F}
.ljw-gold-credit-banner .gc-applied-note{margin-top:2px;font-weight:700;color:#1F4B3F}

.ljw-toast-wrap{position:fixed;top:16px;right:16px;z-index:999999;display:flex;flex-direction:column;gap:10px;max-width:380px}
.ljw-toast{background:var(--maroon-dark);color:#F8F1DE;border-left:4px solid var(--gold-light);border-radius:8px;padding:12px 16px;font-size:13px;font-weight:500;box-shadow:0 8px 24px rgba(0,0,0,.25);animation:ljwToastIn .25s ease}
.ljw-toast.success{border-left-color:#5FE39A}
.ljw-toast.error{border-left-color:#FFB199;background:#6E1423}
@keyframes ljwToastIn{from{opacity:0;transform:translateX(20px)}to{opacity:1;transform:translateX(0)}}

.ljw-file-input{display:none}

.ljw-adv-wrap{padding:16px 20px}
.ljw-adv-table{width:100%;border-collapse:collapse;font-size:13px}
.ljw-adv-table thead th{background:linear-gradient(90deg,rgba(184,134,11,.16),rgba(184,134,11,.05));color:var(--maroon-dark);padding:9px;text-align:left;border-bottom:2px solid var(--gold-light);white-space:nowrap;font-size:11px}
.ljw-adv-table tbody td{padding:7px 5px;border-bottom:1px solid var(--line)}
.ljw-adv-empty{text-align:center;color:#8a7a5f;padding:16px;font-style:italic}
.ljw-adv-add-btn{margin-top:12px;border:1.5px dashed var(--gold);background:rgba(184,134,11,.06);color:var(--maroon-dark);font-weight:600;padding:10px;border-radius:9px;cursor:pointer;width:100%}
.del-btn{width:30px;height:30px;border-radius:8px;border:1px solid var(--danger);background:#fff;color:var(--danger);cursor:pointer}

.ljw-search-section{padding:20px}
.ljw-search-wrap{display:flex;gap:10px;margin-bottom:14px}
.ljw-search-wrap input{flex:1}
.ljw-search-wrap button{padding:10px 20px;background:var(--maroon);color:#fff;border:none;border-radius:8px;cursor:pointer;font-weight:600}
.ljw-search-results{max-height:300px;overflow-y:auto}
.ljw-search-bill-card{background:#fff;border:1px solid var(--gold-light);border-left:4px solid var(--maroon);border-radius:10px;padding:12px 14px;margin-bottom:10px;cursor:pointer;transition:all .2s}
.ljw-search-bill-card:hover{background:rgba(184,134,11,.06);border-left-color:var(--gold)}
.ljw-search-bill-card .sbc-top{display:flex;justify-content:space-between;align-items:center}
.ljw-search-bill-card .sbc-no{font-weight:800;color:var(--maroon-dark);font-size:15px}
.ljw-search-bill-card .sbc-date{font-size:11px;color:#8a7a5f}
.ljw-search-bill-card .sbc-name{font-size:13px;color:var(--ink);margin-top:4px}
.ljw-search-bill-card .sbc-details{font-size:11.5px;color:#8a7a5f;margin-top:2px}
.ljw-search-bill-card .sbc-phase{display:inline-block;padding:2px 8px;border-radius:12px;font-size:10px;font-weight:600;color:#fff;margin-left:6px}
.sbc-phase-old_gold{background:#6E7B8B}
.sbc-phase-final{background:#1F4B3F}

/* ---- TAB 5: Customer Full Detail ---- */
.ljw-t5-search-wrap{display:grid;grid-template-columns:1.3fr 1fr auto auto;gap:10px;margin-bottom:8px}
.ljw-t5-search-wrap button{padding:10px 22px;background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));color:#fff;border:none;border-radius:8px;cursor:pointer;font-weight:700;box-shadow:0 4px 10px rgba(110,20,35,.25);white-space:nowrap}
.ljw-t5-search-wrap button:hover{filter:brightness(1.08)}
.ljw-t5-search-wrap #t5AllCustBtn{background:linear-gradient(135deg,var(--emerald),#16352c);box-shadow:0 4px 10px rgba(31,75,63,.25)}
.ljw-t5-hint{font-size:11.5px;color:#8a7a5f;font-style:italic;margin-bottom:16px}
.ljw-t5-empty{text-align:center;color:#8a7a5f;padding:30px 10px;font-style:italic}
.ljw-t5-loading{text-align:center;color:var(--maroon-dark);padding:20px;font-weight:600}

/* ---- TAB 5: All Customers Modal ---- */
.ljw-t5cust-modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(43,32,24,.55);z-index:99998;justify-content:center;align-items:flex-start;padding:40px 16px;backdrop-filter:blur(2px)}
.ljw-t5cust-modal.show{display:flex}
.ljw-t5cust-box{background:var(--ivory);border-radius:16px;max-width:640px;width:100%;max-height:85vh;display:flex;flex-direction:column;box-shadow:0 20px 50px rgba(0,0,0,.35);overflow:hidden}
.ljw-t5cust-head{background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));padding:16px 20px;display:flex;justify-content:space-between;align-items:center;flex-shrink:0}
.ljw-t5cust-head h3{margin:0;font-family:'Cormorant Garamond',serif;font-size:20px;color:var(--gold-light)}
.ljw-t5cust-close{background:rgba(255,255,255,.15);color:#fff;border:2px solid #fff;width:32px;height:32px;border-radius:50%;cursor:pointer;font-size:15px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.ljw-t5cust-close:hover{background:rgba(255,255,255,.3)}
.ljw-t5cust-filter{margin:14px 20px 8px;padding:10px 14px;border:1.5px solid var(--line);border-radius:8px;font-size:13px;flex-shrink:0}
.ljw-t5cust-filter:focus{outline:none;border-color:var(--gold)}
.ljw-t5cust-list{overflow-y:auto;padding:4px 20px 20px}
.ljw-t5cust-row{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 14px;border:1px solid var(--line);border-radius:10px;margin-bottom:8px;cursor:pointer;background:#fff;transition:.15s}
.ljw-t5cust-row:hover{border-color:var(--gold);background:rgba(184,134,11,.06);transform:translateX(2px)}
.ljw-t5cust-row .cr-name{font-weight:700;color:var(--maroon-dark);font-size:14px}
.ljw-t5cust-row .cr-sub{font-size:11.5px;color:#8a7a5f;margin-top:2px}
.ljw-t5cust-row .cr-count{font-size:10.5px;background:rgba(31,75,63,.1);color:var(--emerald);padding:3px 9px;border-radius:12px;font-weight:700;white-space:nowrap;flex-shrink:0}
@media(max-width:520px){
  .ljw-t5cust-modal{padding:0}
  .ljw-t5cust-box{max-width:100%;height:100%;max-height:100%;border-radius:0}
}

.ljw-cp{background:var(--ivory);border:2px solid var(--gold-light);border-radius:16px;overflow:hidden;box-shadow:0 8px 22px rgba(74,14,24,.08);margin-top:6px}
.ljw-cp-head{background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));color:var(--champagne);padding:18px 20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px}
.ljw-cp-id .cp-name{font-family:'Cormorant Garamond',serif;font-size:24px;font-weight:800;color:var(--gold-light);line-height:1.2}
.ljw-cp-id .cp-sub{font-size:13px;color:#FFE9A8;margin-top:3px;display:flex;gap:14px;flex-wrap:wrap}
.ljw-cp-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;padding:16px 20px}
.ljw-cp-stat{background:rgba(31,75,63,.06);border:1px solid rgba(31,75,63,.18);border-radius:10px;padding:12px;text-align:center}
.ljw-cp-stat .cs-lbl{font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#6b7f76;font-weight:600}
.ljw-cp-stat .cs-val{font-family:'Roboto Mono',monospace;font-weight:700;font-size:16px;color:var(--emerald);margin-top:5px}
.ljw-cp-stat.due{background:rgba(178,58,46,.08);border-color:rgba(178,58,46,.3)}
.ljw-cp-stat.due .cs-val{color:var(--danger)}
.ljw-cp-stat.clear{background:rgba(31,75,63,.1);border-color:rgba(31,75,63,.3)}
.ljw-cp-stat.clear .cs-val{color:var(--emerald)}

.ljw-cp-section-title{margin:16px 20px 8px;font-family:'Cormorant Garamond',serif;font-size:17px;color:var(--maroon-dark);border-bottom:2px solid var(--gold);padding-bottom:6px}
.ljw-cp-credits{padding:0 20px}
.ljw-gc-card{background:rgba(184,134,11,.07);border:1px solid rgba(184,134,11,.35);border-radius:10px;padding:12px 14px;margin-bottom:10px}
.ljw-gc-head{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;font-size:13px;font-weight:700;color:var(--maroon-dark)}
.ljw-gc-head a{color:var(--maroon-dark);text-decoration:underline}
.ljw-gc-badge{font-size:10px;font-weight:700;padding:3px 9px;border-radius:12px}
.ljw-gc-badge.active{background:rgba(31,75,63,.15);color:var(--emerald)}
.ljw-gc-badge.used{background:rgba(184,134,11,.2);color:#8a6d0b}
.ljw-gc-meta{font-size:11px;color:#8a7a5f;margin-top:6px}
.ljw-gc-usage-title{font-size:11.5px;font-weight:700;color:var(--maroon-dark);margin-top:10px;padding-top:8px;border-top:1px dashed rgba(184,134,11,.35)}
.ljw-gc-usage-row{display:flex;justify-content:space-between;gap:10px;font-size:12px;padding:4px 0;flex-wrap:wrap}
.ljw-gc-usage-row a{color:var(--blue);font-weight:700;text-decoration:none}
.ljw-gc-usage-row a:hover{text-decoration:underline}
.ljw-gc-usage-date{color:#8a7a5f}
.ljw-gc-usage-wt{font-family:'Roboto Mono',monospace;font-weight:700;color:var(--maroon-dark)}
.ljw-gc-usage-empty{font-size:11.5px;font-style:italic;color:#8a7a5f;margin-top:8px}

.ljw-cp-bills{padding:4px 20px 20px}
.ljw-cp-bill{background:#fff;border:1px solid var(--line);border-left:4px solid var(--gold);border-radius:12px;margin-top:14px;overflow:hidden}
.ljw-cp-bill-head{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;background:rgba(184,134,11,.06);flex-wrap:wrap;gap:8px}
.ljw-cp-bill-head .cbh-left{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.ljw-cp-bill-head .cbh-no{font-weight:800;color:var(--maroon-dark);font-size:14.5px}
.ljw-cp-bill-head .cbh-date{font-size:11.5px;color:#8a7a5f}
.ljw-cp-bill-head .cbh-status{padding:3px 10px;border-radius:12px;font-size:10.5px;font-weight:700;color:#fff}
.ljw-cp-bill-head .cbh-link{font-size:12px;color:var(--blue);text-decoration:none;font-weight:600}
.ljw-cp-bill-head .cbh-link:hover{text-decoration:underline}
.ljw-cp-items-table{width:100%;border-collapse:collapse;font-size:12.5px}
.ljw-cp-items-table thead th{background:rgba(31,75,63,.08);color:var(--emerald);padding:8px 10px;text-align:left;font-size:10.5px;text-transform:uppercase;letter-spacing:.4px;border-bottom:1px solid var(--line)}
.ljw-cp-items-table tbody td{padding:8px 10px;border-bottom:1px solid var(--line)}
.ljw-cp-items-table tbody tr:last-child td{border-bottom:none}
.ljw-cp-items-table .it-name{font-weight:600;color:var(--ink)}
.ljw-cp-noitems{padding:12px 16px;font-size:12px;color:#8a7a5f;font-style:italic}
.ljw-cp-bill-foot{display:flex;justify-content:flex-end;gap:18px;padding:10px 16px;background:rgba(184,134,11,.04);flex-wrap:wrap;font-size:12.5px}
.ljw-cp-bill-foot b{color:var(--maroon-dark)}
.ljw-cp-bill-foot .bal-due{color:var(--danger);font-weight:800}
.ljw-cp-bill-foot .bal-clear{color:var(--emerald);font-weight:800}
@media(max-width:760px){
  .ljw-t5-search-wrap{grid-template-columns:1fr}
  .ljw-cp-stats{grid-template-columns:repeat(2,1fr)}
  .ljw-cp-items-table{font-size:11px}
  .ljw-cp-items-table thead th:nth-child(3),.ljw-cp-items-table tbody td:nth-child(3){display:none}
}

.ljw-selected-bill{background:linear-gradient(135deg,rgba(110,20,35,.06),rgba(228,197,103,.08));border:2px solid var(--gold-light);border-radius:12px;padding:16px;margin-bottom:18px}
.ljw-selected-bill .sb-title{font-size:18px;font-weight:800;color:var(--maroon-dark);margin-bottom:8px}
.ljw-selected-bill .sb-row{font-size:13px;color:var(--ink);margin-bottom:3px}
.ljw-selected-bill .sb-row b{color:var(--maroon)}
.ljw-selected-bill .sb-change{display:inline-block;margin-top:8px;font-size:12px;color:var(--blue);cursor:pointer;text-decoration:underline}

/* Items */
.ljw-items-wrap{padding:16px 20px;overflow-x:auto}
.ljw-items-table{width:100%;border-collapse:collapse;font-size:12px;min-width:900px}
.ljw-items-table thead th{background:linear-gradient(90deg,rgba(110,20,35,.12),rgba(110,20,35,.04));color:var(--maroon-dark);padding:8px 4px;text-align:left;border-bottom:2px solid var(--maroon);font-size:11px;white-space:nowrap}
.ljw-items-table tbody td{padding:5px 3px;border-bottom:1px solid var(--line)}
.ljw-items-table input,.ljw-items-table select{padding:6px 5px;font-size:12px}
.ljw-item-add-btn{margin-top:12px;border:1.5px dashed var(--maroon);background:rgba(110,20,35,.04);color:var(--maroon-dark);font-weight:600;padding:10px;border-radius:9px;cursor:pointer;width:100%}
.ljw-items-totals{margin-top:14px;display:flex;flex-wrap:wrap;gap:10px}
.ljw-item-chip{flex:1;min-width:130px;background:var(--champagne);border:1px solid var(--gold-light);border-radius:10px;padding:10px 14px}
.ljw-item-chip .lbl{font-size:10px;color:#8a7a5f;text-transform:uppercase}
.ljw-item-chip .val{font-family:'Roboto Mono',monospace;font-weight:700;color:var(--emerald);font-size:14px}

/* Summary */
.ljw-summary{background:linear-gradient(135deg,var(--maroon-dark),var(--maroon));border-radius:14px;margin-top:18px;padding:6px 0 20px;color:var(--champagne)}
.ljw-summary h2{font-family:'Cormorant Garamond',serif;font-size:22px;padding:16px 24px 10px;margin:0;color:var(--gold-light);border-bottom:1px dashed rgba(228,197,103,.35)}
.sum-row{display:flex;justify-content:space-between;padding:10px 24px;font-size:14px;border-bottom:1px dashed rgba(228,197,103,.15)}
.sum-row span:last-child{font-family:'Roboto Mono',monospace;font-weight:600}
.sum-row.total{font-size:18px;padding-top:16px}
.sum-row.total span:last-child{color:var(--gold-light)}
.sum-row.balance{margin:6px 16px 0;background:rgba(228,197,103,.12);border-radius:10px;padding:14px 16px;font-size:18px}
.sum-row.balance span:last-child{color:#FFE9A8;font-size:22px}

/* SAVE BUTTON (LARGE) */
.ljw-save-hero{margin-top:20px;padding:2px;background:linear-gradient(135deg,var(--gold-light),var(--gold),var(--maroon));border-radius:16px;position:relative;overflow:hidden}
.ljw-save-hero::before{content:"";position:absolute;top:-50%;left:-50%;width:200%;height:200%;background:linear-gradient(45deg,transparent 40%,rgba(255,255,255,0.15) 50%,transparent 60%);animation:ljwShine 3s infinite}
@keyframes ljwShine{0%{transform:translate(-100%,-100%)}100%{transform:translate(100%,100%)}}
.ljw-save-btn{width:100%;background:linear-gradient(135deg,var(--maroon-dark),var(--maroon));color:#fff;border:none;border-radius:14px;padding:20px 24px;font-size:18px;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:12px;letter-spacing:.5px;text-transform:uppercase;transition:all .25s;position:relative;z-index:1;font-family:'Poppins',sans-serif}
.ljw-save-btn:hover:not(:disabled){background:linear-gradient(135deg,var(--maroon),var(--maroon-dark));transform:translateY(-2px);box-shadow:0 8px 22px rgba(74,14,24,.4)}
.ljw-save-btn:disabled{background:linear-gradient(135deg,#7a7a7a,#5a5a5a);cursor:wait;opacity:.85}
.ljw-save-btn .save-icon{font-size:24px}
.ljw-save-btn .save-text{display:flex;flex-direction:column;align-items:flex-start;line-height:1.15}
.ljw-save-btn .save-text small{font-size:11px;font-weight:500;text-transform:none;letter-spacing:0;opacity:.85;margin-top:2px}
.ljw-save-btn .spinner{display:none;width:20px;height:20px;border:3px solid rgba(255,255,255,.25);border-top-color:#fff;border-radius:50%;animation:ljwSpin .8s linear infinite}
.ljw-save-btn.loading .spinner{display:inline-block}
.ljw-save-btn.loading .save-icon{display:none}
@keyframes ljwSpin{to{transform:rotate(360deg)}}

/* SUCCESS PANEL WITH ACTION BUTTONS */
.ljw-success-panel{display:none;margin-top:20px;background:linear-gradient(135deg,#fff,#fefaf0);border-radius:16px;overflow:hidden;box-shadow:0 15px 40px rgba(74,14,24,.15);border:2px solid var(--gold-light);animation:ljwPopIn .35s cubic-bezier(.16,1,.3,1)}
.ljw-success-panel.show{display:block}
@keyframes ljwPopIn{from{opacity:0;transform:scale(.92) translateY(20px)}to{opacity:1;transform:scale(1) translateY(0)}}

.sp-header{background:linear-gradient(135deg,var(--emerald),#12332A);color:#fff;padding:22px 20px;text-align:center;position:relative;overflow:hidden}
.sp-header::before{content:"";position:absolute;inset:0;background:radial-gradient(circle at top right,rgba(228,197,103,.15),transparent);pointer-events:none}
.sp-header::after{content:"";position:absolute;bottom:0;left:0;right:0;height:4px;background:linear-gradient(90deg,var(--gold-light),var(--gold),var(--gold-light))}
.sp-check{width:70px;height:70px;background:linear-gradient(135deg,#5FE39A,#3BB07C);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:34px;color:#fff;box-shadow:0 6px 18px rgba(95,227,154,.5);animation:ljwBounce .6s cubic-bezier(.36,.07,.19,.97) .1s both;position:relative;z-index:1}
@keyframes ljwBounce{0%{transform:scale(0)}60%{transform:scale(1.15)}100%{transform:scale(1)}}
.sp-title{font-family:'Cormorant Garamond',serif;font-size:26px;font-weight:800;color:var(--gold-light);margin:0;letter-spacing:.5px;position:relative;z-index:1;text-shadow:0 2px 10px rgba(0,0,0,.35)}
.sp-subtitle{font-size:13px;color:#D8E8E0;margin-top:4px;position:relative;z-index:1}
.sp-billno{margin-top:14px;display:inline-block;background:rgba(228,197,103,.18);border:1.5px solid var(--gold-light);color:var(--gold-light);padding:8px 20px;border-radius:24px;font-family:'Roboto Mono',monospace;font-size:15px;font-weight:700;letter-spacing:1.5px;position:relative;z-index:1}

.sp-body{padding:24px 22px}
.sp-msg{background:linear-gradient(135deg,#fbf3d9,#f8f1de);color:var(--maroon-dark);padding:14px 18px;border-radius:10px;border-left:4px solid var(--gold);font-size:13.5px;font-weight:500;text-align:center;line-height:1.55;margin-bottom:18px}
.sp-msg strong{color:var(--maroon)}

.sp-actions{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.sp-actions.three{grid-template-columns:1fr 1fr 1fr}
@media(max-width:640px){.sp-actions,.sp-actions.three{grid-template-columns:1fr}}

.sp-btn{border:none;border-radius:14px;padding:18px 16px;font-weight:700;font-size:14px;cursor:pointer;text-decoration:none;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;transition:all .22s;position:relative;overflow:hidden;color:#fff;font-family:'Poppins',sans-serif;box-shadow:0 6px 16px rgba(0,0,0,.12);text-align:center}
.sp-btn::before{content:"";position:absolute;top:0;left:-100%;width:100%;height:100%;background:linear-gradient(90deg,transparent,rgba(255,255,255,.2),transparent);transition:left .5s}
.sp-btn:hover{transform:translateY(-3px);box-shadow:0 12px 24px rgba(0,0,0,.2)}
.sp-btn:hover::before{left:100%}
.sp-btn:active{transform:translateY(-1px)}
.sp-btn .btn-icon{font-size:28px;line-height:1}
.sp-btn .btn-label{font-size:14px;font-weight:800;letter-spacing:.3px;line-height:1.1}
.sp-btn .btn-hint{font-size:10.5px;opacity:.9;font-weight:500;letter-spacing:.3px}

.sp-btn.print{background:linear-gradient(135deg,var(--print),var(--print-dark))}
.sp-btn.print:hover{background:linear-gradient(135deg,var(--print-dark),#1A202C)}
.sp-btn.wa{background:linear-gradient(135deg,var(--wa),var(--wa-dark))}
.sp-btn.wa:hover{background:linear-gradient(135deg,var(--wa-dark),#0E7060)}
.sp-btn.view{background:linear-gradient(135deg,var(--gold),#9C6F09)}
.sp-btn.view:hover{background:linear-gradient(135deg,#9C6F09,#7A5507)}
.sp-btn.tag{background:linear-gradient(135deg,var(--maroon),var(--maroon-dark))}
.sp-btn.tag:hover{background:linear-gradient(135deg,var(--maroon-dark),#380B12)}

.sp-delivered-row{margin-top:14px;text-align:center}
.sp-delivered-btn{background:linear-gradient(135deg,#1F4B3F,#163A30);color:#F8F1DE;border:none;padding:12px 24px;border-radius:24px;font-weight:700;font-size:13.5px;cursor:pointer;box-shadow:0 6px 18px rgba(31,75,63,.3);transition:transform .15s}
.sp-delivered-btn:hover{transform:translateY(-2px)}
.sp-delivered-btn:disabled{opacity:.65;cursor:not-allowed;transform:none}
.sp-delivered-done{display:inline-flex;align-items:center;gap:6px;background:rgba(31,75,63,.1);color:#1F4B3F;border:1px solid rgba(31,75,63,.25);padding:10px 20px;border-radius:24px;font-weight:700;font-size:13px}

.sp-secondary{margin-top:16px;padding-top:16px;border-top:1px dashed var(--line);display:flex;flex-wrap:wrap;gap:10px;justify-content:center;font-size:12.5px}
.sp-sec-link{display:inline-flex;align-items:center;gap:5px;color:var(--maroon);text-decoration:none;padding:6px 12px;background:rgba(184,134,11,.08);border-radius:20px;border:1px solid rgba(184,134,11,.2);font-weight:600;transition:all .2s}
.sp-sec-link:hover{background:rgba(184,134,11,.15);color:var(--maroon-dark)}

.sp-newbill{margin-top:14px;text-align:center}
.sp-newbill button{background:transparent;border:2px solid var(--maroon);color:var(--maroon);padding:10px 22px;border-radius:24px;font-weight:600;font-size:13px;cursor:pointer;transition:all .2s}
.sp-newbill button:hover{background:var(--maroon);color:#fff}

/* Payment proof (UPI/Card/Bank) mini widgets */
.ljw-pay-card{background:linear-gradient(135deg,rgba(184,134,11,.05),rgba(228,197,103,.08));border:1.5px dashed var(--gold);border-radius:10px;padding:12px 14px;margin-top:10px}
.ljw-pay-hint{font-size:11.5px;color:#8a7a5f;margin-bottom:8px;font-style:italic}
.ljw-pay-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start}
.ljw-pay-ref{flex:1;min-width:160px}
.ljw-pay-proof-btn{background:var(--maroon);color:#fff;border:none;border-radius:8px;padding:9px 14px;font-size:12.5px;font-weight:600;cursor:pointer;white-space:nowrap;display:flex;align-items:center;gap:6px}
.ljw-pay-proof-btn:hover{background:var(--maroon-dark)}
.ljw-pay-proof-thumb{display:none;margin-top:8px;align-items:center;gap:10px}
.ljw-pay-proof-thumb.show{display:flex}
.ljw-pay-proof-thumb img{width:52px;height:52px;object-fit:cover;border-radius:8px;border:2px solid var(--gold-light);cursor:zoom-in}
.ljw-pay-proof-thumb .rm{background:var(--danger);color:#fff;border:none;width:22px;height:22px;border-radius:50%;font-size:11px;cursor:pointer}
.ljw-pay-proof-status{font-size:11.5px;margin-top:6px;font-weight:600}
.ljw-pay-proof-status.ok{color:var(--emerald)}
.ljw-pay-proof-status.err{color:var(--danger)}

/* Item-row image cell (Tab 3 / Tab 4 items table) */
.ljw-item-img-cell{text-align:center;white-space:nowrap}
.ljw-item-img-thumb{width:34px;height:34px;object-fit:cover;border-radius:6px;border:1.5px solid var(--gold-light);cursor:zoom-in;display:block;margin:0 auto 3px}
.ljw-item-img-placeholder{width:34px;height:34px;border-radius:6px;border:1.5px dashed #cbb98a;display:flex;align-items:center;justify-content:center;font-size:14px;color:#b6a06a;margin:0 auto 3px;background:#fbf8ef}
.ljw-item-img-btn{font-size:9.5px;background:var(--maroon);color:#fff;border:none;border-radius:5px;padding:2px 6px;cursor:pointer;font-weight:600}
.ljw-item-img-btn:hover{background:var(--maroon-dark)}
.ljw-item-master-badge{font-size:9px;color:var(--emerald);font-weight:700;display:block;margin-top:2px}

.rcpt-pay-proof{margin-top:8px;padding-top:8px;border-top:1px dashed var(--line);font-size:12px;color:var(--maroon-dark)}
.rcpt-pay-proof img{width:60px;height:60px;object-fit:cover;border-radius:8px;border:2px solid var(--gold-light);cursor:zoom-in;vertical-align:middle;margin-left:8px}
.rcpt-item-thumb{width:30px;height:30px;object-fit:cover;border-radius:5px;border:1px solid var(--gold-light);vertical-align:middle;margin-right:6px;cursor:zoom-in}

.ljw-lightbox{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.92);z-index:99999;justify-content:center;align-items:center;padding:20px;cursor:zoom-out}
.ljw-lightbox.show{display:flex}
.ljw-lightbox img{max-width:95%;max-height:95%;object-fit:contain;border-radius:8px}
.ljw-lightbox-close{position:absolute;top:20px;right:30px;background:rgba(255,255,255,0.15);color:#fff;border:2px solid #fff;width:50px;height:50px;border-radius:50%;font-size:24px;cursor:pointer;display:flex;align-items:center;justify-content:center}

@media(max-width:760px){
  .ljw-header-inner{grid-template-columns:1fr;gap:14px;text-align:center}
  .ljw-logo-side,.ljw-logo-fallback,.ljw-logo-side-wrap{width:100px;height:100px;margin:0 auto;font-size:24px}
  .ljw-brand-name{font-size:24px}
  .ljw-rate-grid{grid-template-columns:1fr}
  .ljw-tab{font-size:11px;padding:12px 5px}
  .ljw-tab-icon{font-size:18px}
  .sp-btn{padding:14px 12px}
  .sp-btn .btn-icon{font-size:24px}
  .ljw-save-btn{font-size:15px;padding:16px 20px}
}
</style>

<div class="ljw-wrap">
  <div class="ljw-header">
    <div class="ljw-header-inner">
      <div class="ljw-logo-side-wrap" style="position:relative;width:130px;height:130px">
        <img src="<?php echo esc_url($logo_left); ?>" class="ljw-logo-side" alt="Logo" style="position:absolute;inset:0" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <div class="ljw-logo-fallback">LJW</div>
      </div>
      <div class="ljw-brand-center">
        <div style="font-size:14px;color:var(--gold-light);font-weight:600">உ</div>
        <div style="font-size:18px;font-weight:700;color:var(--gold-light)">ஓம் சக்தி</div>
        <div class="ljw-brand-name">லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</div>
        <div class="ljw-address">மெயின்ரோடு, ஆவுடையானூர் - 627 808</div>
        <div class="ljw-owner-row">
          <span>உரிமை :</span>
          <span class="ljw-owner-name">T.L. சூரியநாதன்</span>
          <span class="ljw-phone-box">☎ 94863 37947</span>
        </div>
        <div class="ljw-hallmark-band">916 ஹால்மார்க் 22 ct நகைகள் செய்து தரப்படும்</div>
      </div>
      <div class="ljw-logo-side-wrap" style="position:relative;width:130px;height:130px">
        <img src="<?php echo esc_url($logo_right); ?>" class="ljw-logo-side" alt="Logo" style="position:absolute;inset:0" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <div class="ljw-logo-fallback">916</div>
      </div>
    </div>
  </div>

  <div class="ljw-rate-card">
    <div class="ljw-rate-top">
      <div class="ljw-rate-title"><span class="ljw-live-dot"></span> Today's Gold & Silver Rate</div>
      <div class="ljw-rate-clock">
        <div class="ljw-clk-time" id="ljwClkTime">--:--:--</div>
        <div id="ljwClkDate">-- --- ----</div>
      </div>
    </div>
    <div class="ljw-area-row">
      <span>📍 Area:</span>
      <input type="text" id="ljwArea" value="Aavudaiyanur">
    </div>
    <div class="ljw-rate-grid">
      <div class="ljw-rate-box">
        <div class="ljw-rb-label">🟡 Gold Rate (₹/gram, 916)</div>
        <input type="number" step="0.01" id="ljwLiveGold" placeholder="0.00">
        <button type="button" class="ljw-save-rate-btn" data-metal="gold">💾 Save Gold Rate</button>
        <div class="ljw-rb-updated" id="ljwGoldUpdated">Loading...</div>
      </div>
      <div class="ljw-rate-box">
        <div class="ljw-rb-label">⚪ Silver Rate (₹/gram)</div>
        <input type="number" step="0.01" id="ljwLiveSilver" placeholder="0.00">
        <button type="button" class="ljw-save-rate-btn" data-metal="silver">💾 Save Silver Rate</button>
        <div class="ljw-rb-updated" id="ljwSilverUpdated">Loading...</div>
      </div>
    </div>
  </div>

  <div class="ljw-tabs">
    <div class="ljw-tab active" data-tab="tab1"><span class="ljw-tab-icon">📥</span>New Bill<br><small>Old Gold + Advance</small></div>
    <div class="ljw-tab" data-tab="tab2"><span class="ljw-tab-icon">💰</span>Add Advance<br><small>To Existing Bill</small></div>
    <div class="ljw-tab" data-tab="tab3"><span class="ljw-tab-icon">💍</span>Final Billing<br><small>Items + Statement</small></div>
    <div class="ljw-tab" data-tab="tab4"><span class="ljw-tab-icon">💎</span>New Sale<br><small>Cash → Multi-Item</small></div>
    <div class="ljw-tab" data-tab="tab5"><span class="ljw-tab-icon">🔎</span>Customer Detail<br><small>Name / Phone Search</small></div>
    <div class="ljw-tab" data-tab="tab6"><span class="ljw-tab-icon">🖼️</span>Rate Poster<br><small>Daily Collection Poster</small></div>
  </div>

  <!-- TAB 1 -->
  <div class="ljw-tab-panel active" id="tab1">
    <div class="ljw-card" style="border:none;border-radius:0;margin-top:0">
      <h2><span class="ljw-num">1</span>Customer Details</h2>
      <table class="ljw-field-table">
        <tr><td class="label">Customer Name *</td><td><input type="text" id="t1CustName"></td></tr>
        <tr>
          <td class="label">Phone Number<small>10 digits</small></td>
          <td>
            <div class="ljw-phone-wrap">
              <input type="tel" id="t1CustPhone" maxlength="10" placeholder="9486337947">
              <button type="button" class="ljw-wa-btn" id="t1WaBtn" disabled title="Send WhatsApp">
                <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347"/></svg>
              </button>
            </div>
            <div id="t1CustHistory" class="ljw-cust-history" style="display:none"></div>
            <div id="t1GoldCredit" class="ljw-gold-credit-banner" style="display:none"></div>
            <input type="hidden" id="t1ApplyCreditId" value="0">
            <input type="hidden" id="t1ApplyCreditWeight" value="0">
          </td>
        </tr>
        <tr><td class="label">Village / ஊர்</td><td><input type="text" id="t1CustVillage"></td></tr>
      </table>
    </div>

    <div class="ljw-card">
      <h2><span class="ljw-num">2</span>Old Gold Details / பழைய தங்கம்</h2>
      <table class="ljw-field-table">
        <tr><td class="label">Old Gold Weight (g)</td><td><input type="number" step="0.001" id="t1OldWeight"></td></tr>
        <tr><td class="label">Old Gold Purity %</td><td><input type="number" step="0.01" id="t1OldPurity"></td></tr>
        <tr class="row-computed"><td class="label">Pure Gold Weight (g)</td><td><input type="text" id="t1PureWeight" readonly value="0.000"></td></tr>
        <tr class="row-computed"><td class="label">916 Weight (g)</td><td><input type="text" id="t1W916" readonly value="0.000"></td></tr>
        <tr><td class="label">Stone Weight (g)</td><td><input type="number" step="0.001" id="t1StoneWeight"></td></tr>
        <tr class="row-computed"><td class="label">Net 916 Weight (g)</td><td><input type="text" id="t1Net916" readonly value="0.000"></td></tr>
      </table>
    </div>

    <div class="ljw-card">
      <h2><span class="ljw-num">3</span>First Advance / முதல் முன்பணம்</h2>
      <div class="ljw-adv-wrap">
        <table class="ljw-adv-table">
          <thead><tr><th>Date</th><th>Amount (₹)</th><th>Gold Rate</th><th>Gold (g)</th><th>Mode</th><th>Ref No / UPI No</th><th>Proof Photo</th><th>Note</th><th></th></tr></thead>
          <tbody id="t1AdvTbody"></tbody>
        </table>
        <div id="t1AdvEmpty" class="ljw-adv-empty">No advance entries yet. Click below to add.</div>
        <button type="button" class="ljw-adv-add-btn" id="t1AddAdvBtn">+ Add Advance Entry</button>
      </div>
    </div>

    <div class="ljw-card">
      <h2><span class="ljw-num">4</span>Bill Date & Delivery</h2>
      <table class="ljw-field-table">
        <tr><td class="label">Bill Date</td><td><input type="date" id="t1BillDate"></td></tr>
        <tr><td class="label">Expected Delivery Date</td><td><input type="date" id="t1ExpDelivery"></td></tr>
      </table>
    </div>

    <!-- SAVE BUTTON -->
    <div class="ljw-save-hero">
      <button class="ljw-save-btn" id="t1SaveBtn" type="button">
        <span class="save-icon">💾</span>
        <span class="spinner"></span>
        <span class="save-text">
          <span>Save Old Gold Receipt</span>
          <small>Database la store aagum & receipt generate aagum</small>
        </span>
      </button>
    </div>

    <!-- SUCCESS PANEL -->
    <div class="ljw-success-panel" id="t1Success">
      <div class="sp-header">
        <div class="sp-check">✓</div>
        <div class="sp-title">Bill Successfully Saved!</div>
        <div class="sp-subtitle">✨ Data safely stored in database ✨</div>
        <div class="sp-billno" id="t1SuccessBillNo">—</div>
      </div>
      <div class="sp-body">
        <div class="sp-msg">
          🎉 <strong>Old Gold Receipt</strong> ready pannirkken!<br>
          Kizhe irukkura button click panni <strong>print</strong> pannalam or <strong>WhatsApp</strong> la customer-ku annuppalam.
        </div>
        <div class="sp-actions three">
          <a class="sp-btn print" id="t1BtnPrint" href="#" target="_blank">
            <span class="btn-icon">🖨️</span>
            <span class="btn-label">Print Receipt</span>
            <span class="btn-hint">A4 / Save PDF</span>
          </a>
          <button class="sp-btn wa" id="t1BtnWA" type="button">
            <span class="btn-icon">📱</span>
            <span class="btn-label">Send WhatsApp</span>
            <span class="btn-hint">Customer number-ku</span>
          </button>
          <a class="sp-btn tag" id="t1BtnTag" href="#" target="_blank">
            <span class="btn-icon">🏷️</span>
            <span class="btn-label">Print Tag</span>
            <span class="btn-hint">Sticker for pouch</span>
          </a>
        </div>
        <div class="sp-secondary">
          <a class="sp-sec-link" id="t1BtnView" href="#" target="_blank">📋 View Full Receipt Page</a>
          <a class="sp-sec-link" id="t1BtnAdvReceipt" href="#" target="_blank" style="display:none">💰 Advance Receipt</a>
        </div>
        <div class="sp-newbill">
          <button type="button" id="t1NewBillBtn">➕ Start New Bill</button>
        </div>
      </div>
    </div>
  </div>

  <!-- TAB 2 -->
  <div class="ljw-tab-panel" id="tab2">
    <div class="ljw-search-section">
      <h3 style="color:var(--maroon-dark);margin-top:0">🔍 Find Existing Bill to Add Advance</h3>
      <div class="ljw-search-wrap">
        <input type="text" id="t2SearchInput" placeholder="Search by name, phone, or bill number...">
        <button type="button" id="t2SearchBtn">Search</button>
      </div>
      <div class="ljw-search-results" id="t2SearchResults"></div>
    </div>

    <div id="t2SelectedBill" style="display:none;padding:0 20px 20px">
      <div class="ljw-selected-bill">
        <div class="sb-title" id="t2BillTitle">—</div>
        <div class="sb-row" id="t2BillInfo1"></div>
        <div class="sb-row" id="t2BillInfo2"></div>
        <div class="sb-row" id="t2BillInfo3"></div>
        <span class="sb-change" id="t2ChangeBtn">← Search Different Bill</span>
      </div>

      <div class="ljw-card" id="t2PrevAdvCard" style="display:none">
        <h2><span class="ljw-num">📜</span>Previously Saved Advances</h2>
        <table class="ljw-field-table" id="t2PrevAdvTable" style="width:100%;border-collapse:collapse">
          <thead>
            <tr style="text-align:left;font-size:11.5px;color:#8a7a5f">
              <th style="padding:6px">Date</th><th style="padding:6px">Receipt</th><th style="padding:6px">Amount</th>
              <th style="padding:6px">Rate</th><th style="padding:6px">Gold</th><th style="padding:6px">Mode</th><th style="padding:6px"></th>
            </tr>
          </thead>
          <tbody id="t2PrevAdvTbody"></tbody>
        </table>
        <div id="t2EditingNote" style="display:none;margin-top:8px;padding:8px 10px;background:#fff6e0;border-left:3px solid #B8860B;font-size:.9em">
          ✏️ Editing advance <b id="t2EditingRcpt"></b> — form below la மாற்றி <b>Update Advance Payment</b> click pannunga.
          <span id="t2CancelEdit" style="cursor:pointer;color:#4A0E18;text-decoration:underline;margin-left:8px">Cancel</span>
        </div>
      </div>

      <div class="ljw-card" style="margin-top:0">
        <h2><span class="ljw-num">💰</span><span id="t2FormTitle">Add New Advance Payment</span></h2>
        <table class="ljw-field-table">
          <tr><td class="label">Advance Date</td><td><input type="date" id="t2AdvDate"></td></tr>
          <tr><td class="label">Amount (₹)</td><td><input type="number" step="0.01" id="t2AdvAmount"></td></tr>
          <tr><td class="label">Gold Rate on that day (₹/g)</td><td><input type="number" step="0.01" id="t2AdvRate"></td></tr>
          <tr class="row-computed"><td class="label">Gold Bought (g)</td><td><input type="text" id="t2AdvGold" readonly value="0.000"></td></tr>
          <tr><td class="label">Payment Mode</td><td>
            <select id="t2PayMode">
              <option>Cash</option><option>UPI / GPay</option><option>Bank Transfer</option><option>Cheque</option><option>Card</option>
            </select>
          </td></tr>
          <tr id="t2PayProofRow"><td class="label">Payment Proof<small>UPI/Card/Bank — photo OR ref number (either one)</small></td><td>
            <div class="ljw-pay-card">
              <div class="ljw-pay-hint">📌 Enter the UPI/Card/Bank reference number, or upload a screenshot — only one is needed</div>
              <div class="ljw-pay-row">
                <input type="text" class="ljw-pay-ref" id="t2PayRef" placeholder="UPI Ref / Txn No (optional)">
                <button type="button" class="ljw-pay-proof-btn ljw-generic-upload-btn" data-hidden="t2PayProof" data-thumbwrap="t2PayProofWrap" data-thumbimg="t2PayProofImg" data-status="t2PayProofStatus">📷 Upload Screenshot</button>
              </div>
              <input type="hidden" id="t2PayProof" value="">
              <div class="ljw-pay-proof-thumb" id="t2PayProofWrap">
                <img id="t2PayProofImg" src="" class="ljw-lb-trigger">
                <button type="button" class="rm" data-clear="t2PayProof|t2PayProofWrap">✕</button>
              </div>
              <div class="ljw-pay-proof-status" id="t2PayProofStatus"></div>
            </div>
          </td></tr>
          <tr><td class="label">Note (optional)</td><td><input type="text" id="t2AdvNote" placeholder="e.g. Second advance"></td></tr>
        </table>
      </div>

      <!-- SAVE BUTTON -->
      <div class="ljw-save-hero">
        <button class="ljw-save-btn" id="t2SaveAdvBtn" type="button">
          <span class="save-icon">💾</span>
          <span class="spinner"></span>
          <span class="save-text">
            <span id="t2SaveBtnLabel">Save Advance Payment</span>
            <small id="t2SaveBtnHint">Database la store aagum & advance receipt generate aagum</small>
          </span>
        </button>
      </div>

      <!-- SUCCESS PANEL -->
      <div class="ljw-success-panel" id="t2Success">
        <div class="sp-header">
          <div class="sp-check">✓</div>
          <div class="sp-title">Advance Received!</div>
          <div class="sp-subtitle">💰 Payment saved to database</div>
          <div class="sp-billno" id="t2SuccessRcptNo">—</div>
        </div>
        <div class="sp-body">
          <div class="sp-msg">
            🎉 <strong>Advance Receipt</strong> generate aayiduthu!<br>
            Customer-ku <strong>print</strong> or <strong>WhatsApp</strong> la annuppa kizhe irukkura button use pannunga.
          </div>
          <div class="sp-actions">
            <a class="sp-btn print" id="t2BtnPrint" href="#" target="_blank">
              <span class="btn-icon">🖨️</span>
              <span class="btn-label">Print Receipt</span>
              <span class="btn-hint">A4 / Save PDF</span>
            </a>
            <button class="sp-btn wa" id="t2BtnWA" type="button">
              <span class="btn-icon">📱</span>
              <span class="btn-label">Send WhatsApp</span>
              <span class="btn-hint">Customer number-ku</span>
            </button>
          </div>
          <div class="sp-secondary">
            <a class="sp-sec-link" id="t2BtnViewFullBill" href="#" target="_blank">📋 View Full Bill</a>
          </div>
          <div class="sp-newbill">
            <button type="button" id="t2AddMoreBtn">➕ Add Another Advance</button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- TAB 3 -->
  <div class="ljw-tab-panel" id="tab3">
    <div class="ljw-search-section">
      <h3 style="color:var(--maroon-dark);margin-top:0">🔍 Find Bill for Final Billing</h3>
      <div class="ljw-search-wrap">
        <input type="text" id="t3SearchInput" placeholder="Search by name, phone, or bill number...">
        <button type="button" id="t3SearchBtn">Search</button>
      </div>
      <div class="ljw-search-results" id="t3SearchResults"></div>
    </div>

    <div id="t3SelectedBill" style="display:none;padding:0 20px 20px">
      <div class="ljw-selected-bill">
        <div class="sb-title" id="t3BillTitle">—</div>
        <div class="sb-row" id="t3BillInfo1"></div>
        <div class="sb-row" id="t3BillInfo2"></div>
        <div class="sb-row" id="t3BillInfo3"></div>
        <div class="sb-row" id="t3BillInfo4"></div>
        <span class="sb-change" id="t3ChangeBtn">← Search Different Bill</span>
      </div>

      <div class="ljw-card" style="margin-top:0">
        <h2><span class="ljw-num">💍</span>Add Finished Items</h2>
        <table class="ljw-field-table">
          <tr><td class="label">Today's Final Gold Rate (₹/g)<small>Used for all items</small></td><td><input type="number" step="0.01" id="t3GoldRate"></td></tr>
          <tr>
            <td class="label">Work Charge Collection<small>Making charge evlo edukurom, adha eppadi vaanguvom</small></td>
            <td>
              <select id="t3WorkChargeMode">
                <option value="cash">💵 Cash — add to bill total (customer pays cash/UPI)</option>
                <option value="gold">🪙 Gold — deduct gold weight instead of cash</option>
              </select>
            </td>
          </tr>
          <tr id="t3WcGoldSourceRow" style="display:none">
            <td class="label">↳ Work Charge Gold-a Enga Irundhu Edukanum?<small>Gold mode select pannirundha mattum</small></td>
            <td>
              <select id="t3WcGoldSource">
                <option value="old_advance">🏦 Old Gold + Advance Gold-la irundhu edukkanum</option>
                <option value="item_gold">💍 Item-oda own Total Gold-la irundhu edukkanum (final weight/amount kammum)</option>
              </select>
            </td>
          </tr>
        </table>
      </div>

      <div class="ljw-card">
        <h2><span class="ljw-num">📋</span>Individual Items — Weight, Stone, Wastage & Work Charge</h2>
        <div class="ljw-items-wrap">
          <table class="ljw-items-table">
            <thead>
              <tr>
                <th>Image</th><th>Testing Photo</th><th>Item Name</th><th>Weight (g)</th><th>Stone (g)</th><th>Net Wt (g)</th>
                <th>Wastage %</th><th>Wastage (g)</th><th>Discount %</th><th>Final Wt (g)</th>
                <th>Gold Amt (₹)</th><th>Work Charge (₹)</th><th>Item Total (₹)</th><th></th>
              </tr>
            </thead>
            <tbody id="t3ItemsTbody"></tbody>
          </table>
          <button type="button" class="ljw-item-add-btn" id="t3AddItemBtn">+ Add Item (Chain, Kamal, Ring, etc.)</button>
          <div class="ljw-items-totals">
            <div class="ljw-item-chip"><div class="lbl">Total Weight</div><div class="val" id="t3TotWeight">0.000 g</div></div>
            <div class="ljw-item-chip"><div class="lbl">Total Stone</div><div class="val" id="t3TotStone">0.000 g</div></div>
            <div class="ljw-item-chip"><div class="lbl">Total Wastage</div><div class="val" id="t3TotWastage">0.000 g</div></div>
            <div class="ljw-item-chip"><div class="lbl">Final Weight</div><div class="val" id="t3TotFinalWt">0.000 g</div></div>
            <div class="ljw-item-chip"><div class="lbl">Gold Amount</div><div class="val" id="t3TotGoldAmt">₹0.00</div></div>
            <div class="ljw-item-chip"><div class="lbl">Work Charge</div><div class="val" id="t3TotWork">₹0.00</div></div>
            <div class="ljw-item-chip" style="background:var(--maroon)"><div class="lbl" style="color:var(--gold-light)">Grand Total</div><div class="val" style="color:#FFE9A8;font-size:18px" id="t3GrandTotal">₹0.00</div></div>
          </div>
        </div>
      </div>

      <div class="ljw-summary" id="t3Summary">
        <h2>📋 Final Statement / மொத்த கணக்கு</h2>
        <div class="sum-row"><span>Customer</span><span id="t3SumName">—</span></div>
        <div class="sum-row"><span>Old Gold Net 916</span><span id="t3SumOldGold">0.000 g</span></div>
        <div class="sum-row" id="t3SumCreditRow" style="display:none"><span>✨ Extra Gold Credit Applied<small style="display:block;opacity:.7;font-weight:400">Earlier bill-la irundhu vandha excess gold</small></span><span id="t3SumCredit">0.000 g</span></div>
        <div class="sum-row"><span>Total Items</span><span id="t3SumItems">0</span></div>
        <div class="sum-row"><span>Final Gold Rate</span><span id="t3SumRate">₹0.00/g</span></div>
        <div class="sum-row"><span>All Items Gold Amount</span><span id="t3SumGoldAmt">₹0.00</span></div>
        <div class="sum-row"><span>Total Work Charge</span><span id="t3SumWork">₹0.00</span></div>
        <div class="sum-row" id="t3WcPaidDirectRow" style="display:none;background:rgba(31,75,63,.12);border-radius:10px;margin:6px 16px 0;padding:12px 16px;flex-wrap:wrap;gap:10px">
          <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-weight:600;width:100%">
            <input type="checkbox" id="t3WcPaidDirect" style="width:18px;height:18px;flex-shrink:0;accent-color:#1F4B3F">
            <span>💵 Work Charge-a customer already cash/UPI-la direct kudutheengala?<small style="display:block;opacity:.75;font-weight:400;margin-top:4px">Check pannina → Work Charge amount Balance to Pay-la add aagadhu (already vaangitainga nu artham). Check pannaama irundha (default) → Balance to Pay-la sேrum.</small></span>
          </label>
        </div>
        <div class="sum-row total"><span>Grand Total / மொத்தம்</span><span id="t3SumTotal">₹0.00</span></div>
        <div class="sum-row" id="t3WcGoldRow" style="display:none"><span>🪙 Work Charge deducted as Gold</span><span id="t3SumWcGold">0.000 g</span></div>
        <div class="sum-row"><span>Old Gold + Advance (gold value today)</span><span id="t3SumAdvance">₹0.00</span></div>
        <div class="sum-row" id="t3DiscRow">
          <span>🏷️ Discount Amount (₹)<small style="display:block;opacity:.7;font-weight:400">Customer ku kudukura discount</small></span>
          <span><input type="number" step="0.01" min="0" id="t3DiscountAmt" value="0" style="width:120px;text-align:right;background:rgba(255,255,255,.08);border:1px solid rgba(228,197,103,.4);border-radius:6px;color:#FFE9A8;padding:6px 8px;font-size:16px"></span>
        </div>
        <div class="sum-row balance" id="t3BalRow">
          <span id="t3BalLabel">Balance / மீதி</span>
          <span id="t3SumBalance">₹0.00</span>
        </div>
        <div class="sum-row" id="t3ExcessDirectRow" style="display:none;background:rgba(46,134,171,.12);border-radius:10px;margin:6px 16px 0;padding:12px 16px;flex-wrap:wrap;gap:10px">
          <span>🤝 Excess amount-a customer kitta already direct kudutheengala?<small style="display:block;opacity:.75;font-weight:400;margin-top:4px">Cash/UPI-la kudutheengala, illa gold-a (nagai/edai) return pannirukeengala nu select pannunga — rendume bill settle aayiduchu-nu mark aagum, balance/Gold Credit onnume touch aagadhu.<br>Onnum select pannalana: pathivu ella maadhiri Extra Gold Credit-a customer account-la save aagum (adutha order-ku use pannalam).</small></span>
          <span style="white-space:nowrap;display:flex;flex-direction:column;gap:6px">
            <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t3ExcessMode" id="t3ExcessModeNone" value="none" checked style="width:18px;height:18px;accent-color:#1F4B3F"> ❌ Illa — Gold Credit-a save pannunga</label>
            <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t3ExcessMode" id="t3ExcessModeCash" value="cash" style="width:18px;height:18px;accent-color:#1F4B3F"> 💵 Cash/UPI-la direct kudutheachu</label>
            <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t3ExcessMode" id="t3ExcessModeGold" value="gold" style="width:18px;height:18px;accent-color:#1F4B3F"> 🪙 Gold-a (nagai/edai) direct kudutheachu</label>
          </span>
        </div>
      </div>

      <!-- SAVE BUTTON -->
      <div class="ljw-save-hero">
        <button class="ljw-save-btn" id="t3SaveFinalBtn" type="button">
          <span class="save-icon">💾</span>
          <span class="spinner"></span>
          <span class="save-text">
            <span>Save Final Bill & Statement</span>
            <small>Ellam database la store aagum & complete statement ready aagum</small>
          </span>
        </button>
      </div>

      <!-- SUCCESS PANEL -->
      <div class="ljw-success-panel" id="t3Success">
        <div class="sp-header">
          <div class="sp-check">✓</div>
          <div class="sp-title">Final Bill Generated!</div>
          <div class="sp-subtitle">📋 Complete statement ready</div>
          <div class="sp-billno" id="t3SuccessBillNo">—</div>
        </div>
        <div class="sp-body">
          <div class="sp-msg" id="t3SuccessMsg">
            🎉 Complete <strong>Final Bill Statement</strong> ready pannirkken!<br>
            Old gold + Ellam advances + Ellam items with grand total statement — ellam ready.
          </div>
          <div class="sp-actions">
            <a class="sp-btn print" id="t3BtnPrint" href="#" target="_blank">
              <span class="btn-icon">🖨️</span>
              <span class="btn-label">Print Statement</span>
              <span class="btn-hint">A4 / Save PDF</span>
            </a>
            <button class="sp-btn wa" id="t3BtnWA" type="button">
              <span class="btn-icon">📱</span>
              <span class="btn-label">Send WhatsApp</span>
              <span class="btn-hint">Customer number-ku</span>
            </button>
          </div>
          <div class="sp-delivered-row" id="t3DeliveredRow">
            <button class="sp-delivered-btn" id="t3BtnDelivered" type="button">✅ Mark as Delivered</button>
            <div class="sp-delivered-done" id="t3DeliveredDone" style="display:none">🎉 Delivered — <span id="t3DeliveredTime"></span></div>
          </div>
          <div class="sp-secondary">
            <a class="sp-sec-link" id="t3BtnView" href="#" target="_blank">📋 View Statement Page</a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- TAB 4 -->
  <div class="ljw-tab-panel" id="tab4">
    <div class="ljw-card" style="border:none;border-radius:0;margin-top:0">
      <h2><span class="ljw-num">1</span>Customer Details</h2>
      <table class="ljw-field-table">
        <tr><td class="label">Customer Name *</td><td><input type="text" id="t4CustName"></td></tr>
        <tr>
          <td class="label">Phone Number<small>10 digits</small></td>
          <td>
            <div class="ljw-phone-wrap">
              <input type="tel" id="t4CustPhone" maxlength="10" placeholder="9486337947">
              <button type="button" class="ljw-wa-btn" id="t4WaBtn" disabled title="Send WhatsApp">
                <svg viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347"/></svg>
              </button>
            </div>
            <div id="t4CustHistory" class="ljw-cust-history" style="display:none"></div>
            <div id="t4GoldCredit" class="ljw-gold-credit-banner" style="display:none"></div>
            <input type="hidden" id="t4ApplyCreditId" value="0">
            <input type="hidden" id="t4ApplyCreditWeight" value="0">
          </td>
        </tr>
        <tr><td class="label">Village / ஊர்</td><td><input type="text" id="t4CustVillage"></td></tr>
        <tr><td class="label">Bill Date</td><td><input type="date" id="t4BillDate"></td></tr>
      </table>
    </div>

    <div class="ljw-card">
      <h2><span class="ljw-num">2</span>Amount Received & Gold Rate</h2>
      <table class="ljw-field-table">
        <tr><td class="label">Total Amount Customer Gave (₹) *<small>Customer paid this cash to buy new gold jewellery</small></td><td><input type="number" step="0.01" id="t4AmountReceived"></td></tr>
        <tr><td class="label">Payment Mode</td><td>
          <select id="t4PayMode">
            <option>Cash</option><option>UPI / GPay</option><option>Bank Transfer</option><option>Cheque</option><option>Card</option>
          </select>
        </td></tr>
        <tr id="t4PayProofRow"><td class="label">Payment Proof<small>UPI/Card/Bank — photo OR ref number (either one)</small></td><td>
          <div class="ljw-pay-card">
            <div class="ljw-pay-hint">📌 Enter the UPI/Card/Bank reference number, or upload a screenshot — only one is needed</div>
            <div class="ljw-pay-row">
              <input type="text" class="ljw-pay-ref" id="t4PayRef" placeholder="UPI Ref / Txn No (optional)">
              <button type="button" class="ljw-pay-proof-btn ljw-generic-upload-btn" data-hidden="t4PayProof" data-thumbwrap="t4PayProofWrap" data-thumbimg="t4PayProofImg" data-status="t4PayProofStatus">📷 Upload Screenshot</button>
            </div>
            <input type="hidden" id="t4PayProof" value="">
            <div class="ljw-pay-proof-thumb" id="t4PayProofWrap">
              <img id="t4PayProofImg" src="" class="ljw-lb-trigger">
              <button type="button" class="rm" data-clear="t4PayProof|t4PayProofWrap">✕</button>
            </div>
            <div class="ljw-pay-proof-status" id="t4PayProofStatus"></div>
          </div>
        </td></tr>
        <tr><td class="label">Today's Gold Rate (₹/g)<small>Used to price all items below</small></td><td><input type="number" step="0.01" id="t4GoldRate"></td></tr>
        <tr class="row-computed"><td class="label">Gold Weight for this Budget (g)<small>Amount ÷ Rate — for your reference</small></td><td><input type="text" id="t4BudgetGold" readonly value="0.000"></td></tr>
        <tr>
          <td class="label">Work Charge Collection<small>Only applies if an Extra Gold Credit is used below</small></td>
          <td>
            <select id="t4WorkChargeMode">
              <option value="cash">💵 Cash — add to bill total</option>
              <option value="gold">🪙 Gold — deduct gold weight instead of cash</option>
            </select>
          </td>
        </tr>
        <tr id="t4WcGoldSourceRow" style="display:none">
          <td class="label">↳ Work Charge Gold-a Enga Irundhu Edukanum?<small>Gold mode select pannirundha mattum</small></td>
          <td>
            <select id="t4WcGoldSource">
              <option value="old_advance">✨ Extra Gold Credit applied-la irundhu edukkanum</option>
              <option value="item_gold">💍 Item-oda own Total Gold-la irundhu edukkanum (final weight/amount kammum)</option>
            </select>
          </td>
        </tr>
      </table>
    </div>

    <div class="ljw-card">
      <h2><span class="ljw-num">📋</span>Items to Make — Multiple Chains + Kamal, or a Single Item</h2>
      <div class="ljw-items-wrap">
        <table class="ljw-items-table">
          <thead>
            <tr>
              <th>Image</th><th>Testing Photo</th><th>Item Name</th><th>Weight (g)</th><th>Stone (g)</th><th>Net Wt (g)</th>
              <th>Wastage %</th><th>Wastage (g)</th><th>Discount %</th><th>Final Wt (g)</th>
              <th>Gold Amt (₹)</th><th>Work Charge (₹)</th><th>Item Total (₹)</th><th></th>
            </tr>
          </thead>
          <tbody id="t4ItemsTbody"></tbody>
        </table>
        <button type="button" class="ljw-item-add-btn" id="t4AddItemBtn">+ Add Item (Chain, Kamal, Ring, etc.)</button>
        <div class="ljw-items-totals">
          <div class="ljw-item-chip"><div class="lbl">Total Weight</div><div class="val" id="t4TotWeight">0.000 g</div></div>
          <div class="ljw-item-chip"><div class="lbl">Total Stone</div><div class="val" id="t4TotStone">0.000 g</div></div>
          <div class="ljw-item-chip"><div class="lbl">Total Wastage</div><div class="val" id="t4TotWastage">0.000 g</div></div>
          <div class="ljw-item-chip"><div class="lbl">Final Weight</div><div class="val" id="t4TotFinalWt">0.000 g</div></div>
          <div class="ljw-item-chip"><div class="lbl">Gold Amount</div><div class="val" id="t4TotGoldAmt">₹0.00</div></div>
          <div class="ljw-item-chip"><div class="lbl">Work Charge</div><div class="val" id="t4TotWork">₹0.00</div></div>
          <div class="ljw-item-chip" style="background:var(--maroon)"><div class="lbl" style="color:var(--gold-light)">Grand Total</div><div class="val" style="color:#FFE9A8;font-size:18px" id="t4GrandTotal">₹0.00</div></div>
        </div>
      </div>
    </div>

    <div class="ljw-summary" id="t4Summary">
      <h2>📋 Sale Summary / விற்பனை கணக்கு</h2>
      <div class="sum-row"><span>Customer</span><span id="t4SumName">—</span></div>
      <div class="sum-row"><span>Total Items</span><span id="t4SumItems">0</span></div>
      <div class="sum-row"><span>Gold Rate</span><span id="t4SumRate">₹0.00/g</span></div>
      <div class="sum-row"><span>All Items Gold Amount</span><span id="t4SumGoldAmt">₹0.00</span></div>
      <div class="sum-row"><span>Total Work Charge</span><span id="t4SumWork">₹0.00</span></div>
      <div class="sum-row" id="t4WcPaidDirectRow" style="display:none;background:rgba(31,75,63,.12);border-radius:10px;margin:6px 16px 0;padding:12px 16px;flex-wrap:wrap;gap:10px">
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-weight:600;width:100%">
          <input type="checkbox" id="t4WcPaidDirect" style="width:18px;height:18px;flex-shrink:0;accent-color:#1F4B3F">
          <span>💵 Work Charge-a customer already cash/UPI-la direct kudutheengala?<small style="display:block;opacity:.75;font-weight:400;margin-top:4px">Check pannina → Work Charge amount Balance to Collect-la add aagadhu. Check pannaama irundha (default) → Balance-la sேrum.</small></span>
        </label>
      </div>
      <div class="sum-row total"><span>Grand Total / மொத்தம்</span><span id="t4SumTotal">₹0.00</span></div>
      <div class="sum-row" id="t4WcGoldRow" style="display:none"><span>🪙 Work Charge deducted as Gold</span><span id="t4SumWcGold">0.000 g</span></div>
      <div class="sum-row"><span>Amount Received from Customer</span><span id="t4SumReceived">₹0.00</span></div>
      <div class="sum-row" id="t4DiscRow">
        <span>🏷️ Discount Amount (₹)<small style="display:block;opacity:.7;font-weight:400">Customer ku kudukura discount</small></span>
        <span><input type="number" step="0.01" min="0" id="t4DiscountAmt" value="0" style="width:120px;text-align:right;background:rgba(255,255,255,.08);border:1px solid rgba(228,197,103,.4);border-radius:6px;color:#FFE9A8;padding:6px 8px;font-size:16px"></span>
      </div>
      <div class="sum-row balance" id="t4BalRow">
        <span id="t4BalLabel">Balance to Collect / மீதி</span>
        <span id="t4SumBalance">₹0.00</span>
      </div>
      <div class="sum-row" id="t4ExcessDirectRow" style="display:none;background:rgba(46,134,171,.12);border-radius:10px;margin:6px 16px 0;padding:12px 16px;flex-wrap:wrap;gap:10px">
        <span>🤝 Excess amount-a customer kitta already direct kudutheengala?<small style="display:block;opacity:.75;font-weight:400;margin-top:4px">Cash/UPI-la kudutheengala, illa gold-a (nagai/edai) return pannirukeengala nu select pannunga — rendume bill settle aayiduchu-nu mark aagum, balance/Gold Credit onnume touch aagadhu.<br>Onnum select pannalana: pathivu ella maadhiri Extra Gold Credit-a customer account-la save aagum (adutha order-ku use pannalam).</small></span>
        <span style="white-space:nowrap;display:flex;flex-direction:column;gap:6px">
          <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t4ExcessMode" id="t4ExcessModeNone" value="none" checked style="width:18px;height:18px;accent-color:#1F4B3F"> ❌ Illa — Gold Credit-a save pannunga</label>
          <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t4ExcessMode" id="t4ExcessModeCash" value="cash" style="width:18px;height:18px;accent-color:#1F4B3F"> 💵 Cash/UPI-la direct kudutheachu</label>
          <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600"><input type="radio" name="t4ExcessMode" id="t4ExcessModeGold" value="gold" style="width:18px;height:18px;accent-color:#1F4B3F"> 🪙 Gold-a (nagai/edai) direct kudutheachu</label>
        </span>
      </div>
    </div>

    <!-- SAVE BUTTON -->
    <div class="ljw-save-hero">
      <button class="ljw-save-btn" id="t4SaveBtn" type="button">
        <span class="save-icon">💾</span>
        <span class="spinner"></span>
        <span class="save-text">
          <span>Save New Sale Bill</span>
          <small>Database la store aagum & receipt generate aagum</small>
        </span>
      </button>
    </div>

    <!-- SUCCESS PANEL -->
    <div class="ljw-success-panel" id="t4Success">
      <div class="sp-header">
        <div class="sp-check">✓</div>
        <div class="sp-title">New Sale Saved!</div>
        <div class="sp-subtitle">💎 Data safely stored in database</div>
        <div class="sp-billno" id="t4SuccessBillNo">—</div>
      </div>
      <div class="sp-body">
        <div class="sp-msg" id="t4SuccessMsg">
          🎉 <strong>New Sale Bill</strong> ready pannirkken!<br>
          Kizhe irukkura button click panni <strong>print</strong> pannalam or <strong>WhatsApp</strong> la customer-ku annuppalam.
        </div>
        <div class="sp-actions three">
          <a class="sp-btn print" id="t4BtnPrint" href="#" target="_blank">
            <span class="btn-icon">🖨️</span>
            <span class="btn-label">Print Bill</span>
            <span class="btn-hint">A4 / Save PDF</span>
          </a>
          <button class="sp-btn wa" id="t4BtnWA" type="button">
            <span class="btn-icon">📱</span>
            <span class="btn-label">Send WhatsApp</span>
            <span class="btn-hint">Customer number-ku</span>
          </button>
          <a class="sp-btn tag" id="t4BtnTag" href="#" target="_blank">
            <span class="btn-icon">🏷️</span>
            <span class="btn-label">Print Tag</span>
            <span class="btn-hint">Sticker for pouch</span>
          </a>
        </div>
        <div class="sp-delivered-row" id="t4DeliveredRow">
          <button class="sp-delivered-btn" id="t4BtnDelivered" type="button">✅ Mark as Delivered</button>
          <div class="sp-delivered-done" id="t4DeliveredDone" style="display:none">🎉 Delivered — <span id="t4DeliveredTime"></span></div>
        </div>
        <div class="sp-secondary">
          <a class="sp-sec-link" id="t4BtnView" href="#" target="_blank">📋 View Full Bill</a>
        </div>
        <div class="sp-newbill">
          <button type="button" id="t4NewBtn">➕ Start New Sale</button>
        </div>
      </div>
    </div>
  </div>

  <!-- TAB 5: CUSTOMER FULL DETAIL -->
  <div class="ljw-tab-panel" id="tab5">
    <div class="ljw-search-section">
      <h3 style="color:var(--maroon-dark);margin-top:0">🔎 Customer Full Detail — Name / Phone podunga</h3>
      <div class="ljw-t5-search-wrap">
        <input type="text" id="t5Name" placeholder="👤 Customer Name (e.g. Kumar)">
        <input type="tel" id="t5Phone" maxlength="10" placeholder="📞 Phone Number (10 digits)">
        <button type="button" id="t5SearchBtn">🔍 Search</button>
        <button type="button" id="t5AllCustBtn">👥 All Customers</button>
      </div>
      <div class="ljw-t5-hint">Name mattum, phone mattum, or rendume podalam. Rendu podra pothu results kirukku correct-ah varum. Illana "All Customers" button click pannunga — bill create panna ella customer list-um varum, name-a click panna avanga detail seekiram varum.</div>
      <div id="t5Results"></div>
    </div>
  </div>

  <!-- TAB 6: POSTER GENERATOR -->
  <div class="ljw-tab-panel" id="tab6">
    <div class="ljw-pg-wrap">
      <div class="ljw-pg-controls">

        <div class="ljw-pg-section">
          <h4>🏷️ Shop Details (poster-la varum)</h4>
          <input type="text" id="pgShopTa" placeholder="Shop name (Tamil)">
          <input type="text" id="pgShopEn" placeholder="Shop name (English)">
          <textarea id="pgAddress" rows="2" placeholder="Address"></textarea>
          <input type="tel" id="pgPhone" maxlength="10" placeholder="WhatsApp number">
          <button type="button" class="ljw-pg-save-details" id="pgSaveDetails">💾 Save Shop Details</button>
        </div>

        <div class="ljw-pg-section">
          <h4>💰 Gold / Silver Rate &amp; Date (poster-la varum)</h4>
          <div class="ljw-pg-rate-row">
            <input type="number" step="0.01" id="pgGoldRate" placeholder="Gold rate ₹/g">
            <input type="number" step="0.01" id="pgSilverRate" placeholder="Silver rate ₹/g">
          </div>
          <input type="date" id="pgPosterDate">
          <div class="ljw-pg-tmpl-note">Tab 1 live rate + inniku date automatic-a fill aagum. Vera rate/date venumna neraga ingayae edit pannunga — poster udane update aagum.</div>
        </div>

        <div class="ljw-pg-section">
          <h4>💎 Select Items (max 3)</h4>
          <div class="ljw-pg-item-grid" id="pgItemGrid">
            <div class="ljw-pg-item-empty">Loading item photos...</div>
          </div>
          <button type="button" class="ljw-pg-addbtn" id="pgAddItemBtn">➕ Add New Item Photo</button>
          <input type="file" id="pgFileInput" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none">
        </div>

        <div class="ljw-pg-section">
          <h4>🎨 Poster Style</h4>
          <div class="ljw-pg-tmpl-row" id="pgTmplRow"></div>
          <div class="ljw-pg-tmpl-note" id="pgTmplNote">Today's style auto-selected — matum every naal automatic-a maaridum. Vera style venumna mேலே click pannunga.</div>
        </div>
      </div>

      <div class="ljw-pg-preview">
        <div class="ljw-pg-canvas-wrap">
          <canvas id="pgCanvas" width="900" height="1260"></canvas>
        </div>
        <div class="ljw-pg-actions">
          <button type="button" class="ljw-pg-dl" id="pgDownloadBtn">⬇️ Download</button>
          <button type="button" class="ljw-pg-share" id="pgShareBtn">📤 Share</button>
        </div>
        <div class="ljw-pg-phone-row">
          <input type="tel" id="pgSendPhone" maxlength="15" placeholder="Customer WhatsApp number (optional)">
          <button type="button" class="ljw-pg-wa" id="pgWaBtn" style="flex:0 0 auto;padding:12px 16px;border:none;border-radius:10px;font-weight:700;cursor:pointer">💬 WhatsApp</button>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="ljw-lightbox" id="ljwLightbox">
  <button class="ljw-lightbox-close" id="ljwLBClose">✕</button>
  <img id="ljwLBImg" src="">
</div>

<div class="ljw-t5cust-modal" id="ljwT5CustModal">
  <div class="ljw-t5cust-box">
    <div class="ljw-t5cust-head">
      <h3>👥 All Customers</h3>
      <button type="button" class="ljw-t5cust-close" id="ljwT5CustClose">✕</button>
    </div>
    <input type="text" id="t5CustFilter" class="ljw-t5cust-filter" placeholder="🔎 Peru / phone / village type pannunga...">
    <div class="ljw-t5cust-list" id="t5CustListWrap">
      <div class="ljw-t5-loading">🔎 Loading customers...</div>
    </div>
  </div>
</div>

<datalist id="ljwItemMasterList"></datalist>
<input type="file" id="ljwGenericFileInput" class="ljw-file-input" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none">

<div class="ljw-toast-wrap" id="ljwToastWrap"></div>

<script>
jQuery(function($){
  const AJAX=<?php echo wp_json_encode($ajax); ?>;
  const NONCE=<?php echo wp_json_encode($nonce); ?>;
  const ADMIN_NONCE=<?php echo wp_json_encode(wp_create_nonce('ljw_admin_nonce')); ?>;
  const LOGO_LEFT_URL=<?php echo wp_json_encode($logo_left); ?>;
  const LOGO_RIGHT_URL=<?php echo wp_json_encode($logo_right); ?>;
  const LOGO_PREMIUM_URL=<?php echo wp_json_encode(LJW_URL . 'logo-premium.png'); ?>;
  let t1AdvCount=0,t3ItemCount=0,t4ItemCount=0,t2SelBill=null,t3SelBill=null;
  let t1Saved=null,t2Saved=null,t3Saved=null,t4Saved=null;
  let t2EditingAdvId=null;
  let custTimer4=null;

  /* ========== ITEM MASTER: load once, reuse everywhere (Tab3 + Tab4) ========== */
  let ITEM_MASTER={}; // { 'chain': {name:'Chain', image:'https://...'} } keyed lowercase
  function rebuildItemDatalist(){
    let names=Object.assign({},{});
    ITEM_TYPES.forEach(n=>names[n.toLowerCase()]=n);
    Object.values(ITEM_MASTER).forEach(it=>names[it.name.toLowerCase()]=it.name);
    const $dl=$('#ljwItemMasterList').empty();
    Object.values(names).forEach(n=>$dl.append('<option value="'+n.replace(/"/g,'&quot;')+'">'));
  }
  function loadItemMasterAJAX(){
    // AJAX not defined yet at this point in closure order in some browsers; safe because function body runs after full parse
  }
  $.post(AJAX,{action:'ljw_get_item_master',nonce:NONCE},function(res){
    if(res && res.success && res.data.items){
      res.data.items.forEach(function(it){
        if(it.item_image) ITEM_MASTER[it.item_name.toLowerCase()]={name:it.item_name,image:it.item_image};
      });
    }
    rebuildItemDatalist();
  });

  /* ========== GENERIC MINI UPLOADER: used for payment proof + item image ========== */
  let currentUploadTarget=null;
  $(document).on('click','.ljw-generic-upload-btn',function(){
    currentUploadTarget={
      hidden:$(this).data('hidden'),
      thumbimg:$(this).data('thumbimg'),
      placeholder:$(this).data('placeholder'),
      status:$(this).data('status'),
      badge:$(this).data('badge'),
      isItem:$(this).data('itemimage')==1,
      itemNameId:$(this).data('itemname')
    };
    $('#ljwGenericFileInput').val('').trigger('click');
  });
  $('#ljwGenericFileInput').on('change',function(){
    if(!this.files[0]||!currentUploadTarget)return;
    const t=currentUploadTarget;
    const fd=new FormData();fd.append('action','ljw_upload_image');fd.append('nonce',NONCE);fd.append('order_image',this.files[0]);
    if(t.status)$('#'+t.status).text('Uploading...').removeClass('ok err');
    $.ajax({url:AJAX,type:'POST',data:fd,processData:false,contentType:false,
      success:function(res){
        if(res.success){
          const url=res.data.url;
          $('#'+t.hidden).val(url);
          if(t.thumbimg){
            $('#'+t.thumbimg).attr('src',url).show();
            if(t.placeholder)$('#'+t.placeholder).hide();
          }
          if(t.status)$('#'+t.status).text('✅ Uploaded').removeClass('err').addClass('ok');
          // payment-proof style thumb wrapper (t2/t4)
          $('#'+t.hidden).closest('.ljw-pay-card').find('.ljw-pay-proof-thumb').addClass('show');
          const wrapId=t.hidden+'Wrap';
          if($('#'+wrapId).length)$('#'+wrapId).addClass('show');

          if(t.isItem){
            const nm=($('#'+t.itemNameId).val()||'').trim();
            if(nm){
              $.post(AJAX,{action:'ljw_save_item_master_item',nonce:NONCE,item_name:nm,item_image:url},function(mres){
                if(mres&&mres.success){
                  ITEM_MASTER[nm.toLowerCase()]={name:nm,image:url};
                  rebuildItemDatalist();
                  if(t.badge)$('#'+t.badge).text('✓ saved for future bills').show();
                  toast('📷 Photo saved for "'+nm+'" — auto-fills next time','success');
                }
              });
            } else {
              toast('⚠️ Type the item name first, then Set photo again to save it for future reuse','error');
            }
          }
        } else {
          if(t.status)$('#'+t.status).text(res.data?.msg||'Failed').removeClass('ok').addClass('err');
          toast('❌ Upload failed: '+(res.data?.msg||'Error'),'error');
        }
      },
      error:function(){
        if(t.status)$('#'+t.status).text('Upload failed').removeClass('ok').addClass('err');
        toast('❌ Network error during upload','error');
      }
    });
  });
  $(document).on('click','[data-clear]',function(){
    const parts=$(this).data('clear').split('|');
    $('#'+parts[0]).val('');
    if(parts[1])$('#'+parts[1]).removeClass('show').hide();
    $(this).closest('.ljw-pay-proof-thumb').removeClass('show');
  });

  /* Auto-fill item image + item type defaults when a known item name is typed/selected */
  $(document).on('change input','input[list="ljwItemMasterList"]',function(){
    const $inp=$(this);
    const id=$inp.attr('id'); // e.g. t3IName3
    const m=id.match(/^(t[34])IName(\d+)$/);
    if(!m)return;
    const prefix=m[1],rowId=m[2];
    const nm=($inp.val()||'').trim().toLowerCase();
    const found=ITEM_MASTER[nm];
    if(found){
      $('#'+prefix+'IImg'+rowId).val(found.image);
      $('#'+prefix+'IImgThumb'+rowId).attr('src',found.image).show();
      $('#'+prefix+'IImgPh'+rowId).hide();
      $('#'+prefix+'IImgBadge'+rowId).text('✓ from item master').show();
    }
  });

  /* Lightbox for any thumbnail marked .ljw-lb-trigger (payment proof / item images) */
  $(document).on('click','.ljw-lb-trigger',function(){
    const src=$(this).attr('src');
    if(!src)return;
    $('#ljwLBImg').attr('src',src);
    $('#ljwLightbox').addClass('show');
  });
  $('#ljwLightbox,#ljwLBClose').on('click',function(e){if(e.target.id==='ljwLightbox'||e.target.id==='ljwLBClose')$('#ljwLightbox').removeClass('show')});

  function toast(msg,type){type=type||'info';const $t=$('<div class="ljw-toast '+type+'">'+msg+'</div>');$('#ljwToastWrap').append($t);setTimeout(()=>$t.fadeOut(250,function(){$(this).remove()}),4200)}

  function ljwCelebrate(title, subtitle){
    const colors=['#B8860B','#E4C567','#6E1423','#1F4B3F','#2E86AB','#D4AF37'];
    const container=document.createElement('div');
    container.style.cssText='position:fixed;inset:0;pointer-events:none;z-index:99998;overflow:hidden';
    document.body.appendChild(container);
    for(let i=0;i<70;i++){
      const p=document.createElement('div');
      const size=(Math.random()*8+6);
      const left=Math.random()*100;
      const delay=Math.random()*0.4;
      const duration=Math.random()*1.2+1.8;
      const rotate=Math.random()*360;
      const color=colors[Math.floor(Math.random()*colors.length)];
      const shape=Math.random()>0.5?'50%':'2px';
      p.style.cssText='position:absolute;top:-20px;left:'+left+'%;width:'+size+'px;height:'+size+'px;background:'+color+';border-radius:'+shape+';opacity:0.95;transform:rotate('+rotate+'deg);animation:ljwConfettiFall '+duration+'s ease-in '+delay+'s forwards';
      container.appendChild(p);
    }
    setTimeout(function(){container.remove();},3200);

    const overlay=document.createElement('div');
    overlay.style.cssText='position:fixed;inset:0;background:rgba(43,32,24,.55);z-index:99999;display:flex;align-items:center;justify-content:center;animation:ljwFadeIn .25s ease';
    overlay.innerHTML='<div style="background:linear-gradient(160deg,#fffdf5,#fff6df);border:3px solid #E4C567;border-radius:20px;padding:36px 40px;text-align:center;max-width:340px;box-shadow:0 20px 60px rgba(0,0,0,.35);animation:ljwPopIn .4s cubic-bezier(.34,1.56,.64,1)">'
      +'<div style="font-size:52px;line-height:1;margin-bottom:10px">🎉</div>'
      +'<div style="font-size:20px;font-weight:800;color:#6E1423;margin-bottom:6px">'+title+'</div>'
      +'<div style="font-size:14px;color:#8a7a5f">'+(subtitle||'')+'</div>'
      +'</div>';
    document.body.appendChild(overlay);
    overlay.addEventListener('click',function(){overlay.remove()});
    setTimeout(function(){overlay.remove()},2600);

    if(!document.getElementById('ljwConfettiStyle')){
      const st=document.createElement('style');
      st.id='ljwConfettiStyle';
      st.textContent='@keyframes ljwConfettiFall{to{transform:translateY(100vh) rotate(600deg);opacity:0}}@keyframes ljwFadeIn{from{opacity:0}to{opacity:1}}@keyframes ljwPopIn{0%{transform:scale(.5);opacity:0}100%{transform:scale(1);opacity:1}}';
      document.head.appendChild(st);
    }
  }
  function num(id){const v=parseFloat($('#'+id).val());return isNaN(v)?0:v}
  function setVal(id,v,d){$('#'+id).val((+v).toFixed(d))}
  function fmtM(v){return '₹'+(+(v||0)).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2})}
  function fmtW(v){return(+(v||0)).toFixed(3)+' g'}
  function fmtDT(v){ if(!v) return '—'; const d=new Date(String(v).replace(' ','T')); if(isNaN(d)) return escHtml(v); return d.toLocaleDateString('en-IN',{day:'2-digit',month:'short',year:'numeric'})+', '+d.toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit',hour12:true}); }
  function pad(n){return n<10?'0'+n:''+n}

  function tickClock(){const now=new Date();const months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];let h=now.getHours();const ap=h>=12?'PM':'AM';h=h%12;if(h===0)h=12;$('#ljwClkTime').text(pad(h)+':'+pad(now.getMinutes())+':'+pad(now.getSeconds())+' '+ap);$('#ljwClkDate').text(pad(now.getDate())+' '+months[now.getMonth()]+' '+now.getFullYear())}
  tickClock();setInterval(tickClock,1000);

  function setBtnLoading($btn,loading){
    if(loading){$btn.addClass('loading').prop('disabled',true)}
    else{$btn.removeClass('loading').prop('disabled',false)}
  }
  function scrollToPanel(id){
    setTimeout(function(){const el=document.getElementById(id);if(el)el.scrollIntoView({behavior:'smooth',block:'center'});},200);
  }

  $(document).on('click','.ljw-tab',function(){const tab=$(this).data('tab');$('.ljw-tab').removeClass('active');$(this).addClass('active');$('.ljw-tab-panel').removeClass('active');$('#'+tab).addClass('active');try{sessionStorage.setItem('ljwActiveTab',tab)}catch(e){}});

  /* Restore the tab that was open, and the last-saved bill's print/WhatsApp panel,
     after a save-triggered page refresh (Tabs 1, 2 & 4). This way staff never lose
     the ability to print/WhatsApp a bill just because the page auto-refreshed. */
  (function(){
    try{
      const savedTab=sessionStorage.getItem('ljwActiveTab');
      if(savedTab && savedTab!=='tab1' && document.getElementById(savedTab)){
        $('.ljw-tab').removeClass('active');
        $('.ljw-tab[data-tab="'+savedTab+'"]').addClass('active');
        $('.ljw-tab-panel').removeClass('active');
        $('#'+savedTab).addClass('active');
      }
    }catch(e){}
    try{
      const d1=sessionStorage.getItem('ljwLastSaved_tab1');
      if(d1){t1Saved=JSON.parse(d1);t1ShowSuccess(t1Saved);}
    }catch(e){}
    try{
      const d2=sessionStorage.getItem('ljwLastSaved_tab2');
      if(d2){t2Saved=JSON.parse(d2);t2ShowSuccess(t2Saved);}
    }catch(e){}
    try{
      const b2=sessionStorage.getItem('ljwT2SelBill');
      if(b2){t2SelectBill(JSON.parse(b2));}
    }catch(e){}
    try{
      const d4=sessionStorage.getItem('ljwLastSaved_tab4');
      if(d4){t4Saved=JSON.parse(d4);t4ShowSuccess(t4Saved);}
    }catch(e){}
  })();

  function loadRates(){
    $.post(AJAX,{action:'ljw_get_rates',nonce:NONCE},function(res){
      if(!res.success)return;
      if(res.data.gold){$('#ljwLiveGold').val(res.data.gold.rate);$('#ljwGoldUpdated').text('Updated: '+res.data.gold.updated_at);$('#ljwArea').val(res.data.gold.area||'Madurai')}
      else $('#ljwGoldUpdated').text('Not set yet');
      if(res.data.silver){$('#ljwLiveSilver').val(res.data.silver.rate);$('#ljwSilverUpdated').text('Updated: '+res.data.silver.updated_at)}
      else $('#ljwSilverUpdated').text('Not set yet');
      if(typeof drawPoster==='function') drawPoster();
    });
  }
  loadRates();

  $('.ljw-save-rate-btn').on('click',function(){
    const metal=$(this).data('metal');
    const rateVal=metal==='gold'?$('#ljwLiveGold').val():$('#ljwLiveSilver').val();
    $.post(AJAX,{action:'ljw_save_rate',nonce:NONCE,metal:metal,rate:rateVal,area:$('#ljwArea').val()},function(res){
      if(res.success){if(metal==='gold')$('#ljwGoldUpdated').text('Updated: '+res.data.time);else $('#ljwSilverUpdated').text('Updated: '+res.data.time);toast('✅ '+res.data.msg,'success')}
      else toast(res.data?.msg||'Error','error');
      if(typeof drawPoster==='function') drawPoster();
    });
  });
  $('#ljwLiveGold,#ljwLiveSilver').on('input change',function(){
    if($('#pgGoldRate').length){ $('#pgGoldRate').val($('#ljwLiveGold').val()||''); $('#pgSilverRate').val($('#ljwLiveSilver').val()||''); }
    if(typeof drawPoster==='function') drawPoster();
  });

  $('#ljwLightbox,#ljwLBClose').on('click',function(e){if(e.target.id==='ljwLightbox'||e.target.id==='ljwLBClose')$('#ljwLightbox').removeClass('show')});

  /* =========================================================
     POSTER GENERATOR (TAB 6)
     - Reuses ITEM_MASTER / ljw_get_item_master / ljw_upload_image
       / ljw_save_item_master_item already loaded above.
     - 7 premium colour templates, auto-picked by day-of-year so
       the poster looks different every single day; can override.
  ========================================================= */
  const PG = { items: [], selected: [], settings: {shop_name_ta:'',shop_name_en:'',address:'',phone:''}, templateIdx: null, pendingItemName: null };
  const PG_IMG_CACHE = {};

  const PG_PALETTES = [
    {name:'Royal Gold',    bg1:'#F7E7A8', bg2:'#C9971C', frame1:'#FFF3C4', frame2:'#8B6508', accent:'#B8221B', accent2:'#7A1610', panel:'#FFFDF6'},
    {name:'Emerald Gold',  bg1:'#F3E3A0', bg2:'#B8860B', frame1:'#FFEFC0', frame2:'#6E4E06', accent:'#1F4B3F', accent2:'#0F2A22', panel:'#FFFDF6'},
    {name:'Ruby Maroon',   bg1:'#F6D9A0', bg2:'#A67C1E', frame1:'#FCE9B8', frame2:'#5C3E05', accent:'#6E1423', accent2:'#4A0E18', panel:'#FFFCF2'},
    {name:'Sapphire Gold', bg1:'#F5E6B8', bg2:'#B98A1E', frame1:'#FFF0C6', frame2:'#5C4106', accent:'#1B3B6F', accent2:'#0E2340', panel:'#FFFDF7'},
    {name:'Rosewood',      bg1:'#F8DFC0', bg2:'#C08A2E', frame1:'#FFF1DA', frame2:'#7A4A10', accent:'#8B3A2B', accent2:'#5E2419', panel:'#FFFAF2'},
    {name:'Peacock Gold',  bg1:'#F0E5B0', bg2:'#A9821E', frame1:'#FBF0C0', frame2:'#4E3B04', accent:'#0F5C5C', accent2:'#083838', panel:'#FFFDF6'},
    {name:'Classic Ivory', bg1:'#F4EAC6', bg2:'#BE9A2E', frame1:'#FFF7DE', frame2:'#6B4F08', accent:'#5A3A1E', accent2:'#3B2510', panel:'#FFFEF8'},
    /* ---- Midnight Royale: dark, editorial "TODAY'S RATE" showcase style ---- */
    {name:'Midnight Navy', dark:true, bg1:'#132A52', bg2:'#050B18', gold1:'#F7E4A6', gold2:'#D4A72C', gold3:'#8A6A16', txt:'#F3E9CE'},
    {name:'Onyx Gold',     dark:true, bg1:'#232323', bg2:'#000000', gold1:'#F7E4A6', gold2:'#D4A72C', gold3:'#8A6A16', txt:'#F3E9CE'},
    {name:'Emerald Night', dark:true, bg1:'#0E2E27', bg2:'#020806', gold1:'#F7E4A6', gold2:'#D4A72C', gold3:'#8A6A16', txt:'#F3E9CE'},
    /* ---- LJW Signature: premium maroon/gold showcase, set as the default best style ---- */
    {name:'LJW Signature', dark:true, bg1:'#4A0E1E', bg2:'#0A0403', gold1:'#F4E2A1', gold2:'#D9AE52', gold3:'#8A6A24', txt:'#F3E7C9'},
    /* ---- Royal Silk Showcase: golden-satin single-product ad look (necklace/ring/
       bangles/earring poster style) with gold-leaf corners + rate/contact footer.
       This is the new default style. ---- */
    {name:'Royal Silk Showcase', silk:true, bg1:'#FFE9A8', bg2:'#E8B923', bg3:'#8B6508',
     leaf1:'#FFEFC0', leaf2:'#6E4E06', ink:'#3B2410', accent:'#7A1610', accent2:'#4A0E10', panel:'#FFFDF6'}
  ];
  PG.templateIdx = PG_PALETTES.length-1; /* Royal Silk Showcase opens by default — best/branded look; shop can still switch styles below */

  function pgTodaysTemplateIndex(){
    const d=new Date();
    const start=new Date(d.getFullYear(),0,0);
    const dayOfYear=Math.floor((d-start)/86400000);
    return dayOfYear % PG_PALETTES.length;
  }

  function pgBuildSwatches(){
    const $row=$('#pgTmplRow').empty();
    PG_PALETTES.forEach(function(p,i){
      $('<div class="ljw-pg-tmpl" title="'+p.name+'"></div>')
        .css('background','linear-gradient(135deg,'+p.bg1+','+(p.dark?p.gold2:p.accent)+')')
        .attr('data-idx',i).appendTo($row);
    });
    pgHighlightSwatch();
  }
  function pgHighlightSwatch(){
    const idx = PG.templateIdx===null ? pgTodaysTemplateIndex() : PG.templateIdx;
    $('.ljw-pg-tmpl').removeClass('sel').each(function(){ if(parseInt($(this).data('idx'))===idx) $(this).addClass('sel'); });
    const isAuto = PG.templateIdx===null;
    $('#pgTmplNote').text(isAuto
      ? '📅 Today\'s auto style: "'+PG_PALETTES[idx].name+'" — every naal automatic-a maaridum.'
      : '🎨 "'+PG_PALETTES[idx].name+'" style select pannirukeenga (manual).');
  }
  $(document).on('click','.ljw-pg-tmpl',function(){
    PG.templateIdx=parseInt($(this).data('idx'));
    pgHighlightSwatch();
    drawPoster();
  });

  /* ---- shop details ---- */
  function loadPosterSettings(){
    $.post(AJAX,{action:'ljw_get_poster_settings',nonce:NONCE},function(res){
      if(res && res.success){
        PG.settings=res.data;
        $('#pgShopTa').val(res.data.shop_name_ta);
        $('#pgShopEn').val(res.data.shop_name_en);
        $('#pgAddress').val(res.data.address);
        $('#pgPhone').val(res.data.phone);
        drawPoster();
      }
    });
  }
  $('#pgSaveDetails').on('click',function(){
    $.post(AJAX,{action:'ljw_save_poster_settings',nonce:NONCE,
      shop_name_ta:$('#pgShopTa').val(),shop_name_en:$('#pgShopEn').val(),
      address:$('#pgAddress').val(),phone:$('#pgPhone').val()
    },function(res){
      if(res&&res.success){ PG.settings=res.data.settings; toast('✅ Shop details saved','success'); drawPoster(); }
      else toast('❌ Save failed','error');
    });
  });
  $('#pgShopTa,#pgShopEn,#pgAddress,#pgPhone').on('input',function(){ drawPoster(); });

  /* ---- item picker ---- */
  function loadPosterItems(){
    $.post(AJAX,{action:'ljw_get_item_master',nonce:NONCE},function(res){
      const $grid=$('#pgItemGrid').empty();
      PG.items=(res&&res.success&&res.data.items)?res.data.items.filter(function(it){return it.item_image;}):[];
      if(PG.items.length){
        PG.items.forEach(function(it){
          $('<div class="ljw-pg-item" data-name="'+it.item_name.replace(/"/g,'&quot;')+'" data-id="'+it.id+'">'+
            '<img src="'+it.item_image+'" loading="lazy"><div class="nm">'+it.item_name+'</div>'+
            '<button type="button" class="del" data-id="'+it.id+'" data-name="'+it.item_name.replace(/"/g,'&quot;')+'" title="Delete this photo">✕</button></div>').appendTo($grid);
        });
      } else {
        $grid.append('<div class="ljw-pg-item-empty">Innum item photo illa — Tab 3/4-la item photo upload panna, adhu automatic-a inga varum. Illana "Add New Item Photo" click pannunga.</div>');
      }
      pgRefreshSelUI();
    });
  }
  $(document).on('click','.ljw-pg-item',function(){
    const nm=$(this).data('name');
    const i=PG.selected.indexOf(nm);
    if(i>=0) PG.selected.splice(i,1);
    else { if(PG.selected.length>=3){ toast('⚠️ Max 3 items thaan select pannalam','error'); return; } PG.selected.push(nm); }
    pgRefreshSelUI();
    drawPoster();
  });
  $(document).on('click','.ljw-pg-item .del',function(e){
    e.stopPropagation();
    const id=$(this).data('id'), nm=$(this).data('name');
    if(!confirm('Idha delete pannalama? — "'+nm+'" photo item master listinnu permanent-a remove aagum.')) return;
    $.post(AJAX,{action:'ljw_delete_item_master_item',nonce:ADMIN_NONCE,id:id},function(res){
      if(res&&res.success){
        toast('🗑️ "'+nm+'" photo removed','success');
        const si=PG.selected.indexOf(nm); if(si>=0) PG.selected.splice(si,1);
        delete ITEM_MASTER[nm.toLowerCase()];
        loadPosterItems();
        drawPoster();
      } else toast('❌ '+(res&&res.data&&res.data.msg?res.data.msg:'Delete failed'),'error');
    });
  });
  function pgRefreshSelUI(){
    $('.ljw-pg-item').each(function(){ $(this).toggleClass('sel', PG.selected.indexOf($(this).data('name'))>=0); });
  }
  $('#pgAddItemBtn').on('click',function(){
    const nm=prompt('Item name podunga (e.g. Chain, Necklace, Ring, Bangle):');
    if(!nm||!nm.trim()) return;
    PG.pendingItemName=nm.trim();
    $('#pgFileInput').val('').trigger('click');
  });
  $('#pgFileInput').on('change',function(){
    if(!this.files[0]||!PG.pendingItemName) return;
    const fd=new FormData();
    fd.append('action','ljw_upload_image');fd.append('nonce',NONCE);fd.append('order_image',this.files[0]);
    toast('⏳ Uploading photo...','info');
    $.ajax({url:AJAX,type:'POST',data:fd,processData:false,contentType:false,success:function(res){
      if(res&&res.success){
        const url=res.data.url, nm=PG.pendingItemName;
        $.post(AJAX,{action:'ljw_save_item_master_item',nonce:NONCE,item_name:nm,item_image:url},function(mres){
          if(mres&&mres.success){
            toast('✅ "'+nm+'" photo saved','success');
            ITEM_MASTER[nm.toLowerCase()]={name:nm,image:url};
            rebuildItemDatalist();
            loadPosterItems();
          } else toast('❌ Could not save item','error');
        });
      } else toast('❌ Upload failed: '+(res.data?.msg||'Error'),'error');
    }});
  });

  /* ---- canvas drawing helpers ---- */
  function pgRoundRectPath(ctx,x,y,w,h,r){
    ctx.beginPath();
    ctx.moveTo(x+r,y);
    ctx.arcTo(x+w,y,x+w,y+h,r);
    ctx.arcTo(x+w,y+h,x,y+h,r);
    ctx.arcTo(x,y+h,x,y,r);
    ctx.arcTo(x,y,x+w,y,r);
    ctx.closePath();
  }
  function pgFillRoundRect(ctx,x,y,w,h,r,fill){ pgRoundRectPath(ctx,x,y,w,h,r); ctx.fillStyle=fill; ctx.fill(); }
  function pgDrawDiamond(ctx,cx,cy,size,color){
    ctx.save();ctx.translate(cx,cy);ctx.rotate(Math.PI/4);ctx.fillStyle=color;ctx.fillRect(-size/2,-size/2,size,size);ctx.restore();
  }
  function pgCornerFlourish(ctx,x,y,rotation,palette){
    ctx.save();ctx.translate(x,y);ctx.rotate(rotation);
    ctx.strokeStyle=palette.frame2;ctx.lineWidth=3;
    for(let i=0;i<3;i++){ ctx.beginPath(); ctx.arc(8+i*7,8+i*7,12+i*9,Math.PI*0.9,Math.PI*1.9); ctx.stroke(); }
    ctx.fillStyle=palette.frame1;
    for(let a=0;a<5;a++){ ctx.save(); ctx.rotate(a*0.34); ctx.beginPath(); ctx.ellipse(34,0,14,6,0,0,Math.PI*2); ctx.fill(); ctx.restore(); }
    ctx.restore();
  }
  function pgWrapLines(ctx,text,font,maxWidth){
    ctx.font=font;
    const words=(text||'').split(' ');
    let line='',lines=[];
    words.forEach(function(w){
      const t=line?line+' '+w:w;
      if(ctx.measureText(t).width>maxWidth && line){ lines.push(line); line=w; } else line=t;
    });
    if(line) lines.push(line);
    return lines.length?lines:[''];
  }
  function pgDrawWrapped(ctx,lines,cx,cy,font,color,lh){
    ctx.font=font;ctx.fillStyle=color;ctx.textAlign='center';ctx.textBaseline='middle';
    const startY=cy-((lines.length-1)*lh)/2;
    lines.forEach(function(l,i){ ctx.fillText(l,cx,startY+i*lh); });
  }
  function pgGetImg(url,cb){
    let img=PG_IMG_CACHE[url];
    if(img){ if(img.complete && img.naturalWidth>0) cb(img); else img.addEventListener('load',function(){cb(img);}); return; }
    img=new Image(); img.crossOrigin='anonymous';
    img.onload=function(){ cb(img); drawPosterQuiet(); };
    PG_IMG_CACHE[url]=img; img.src=url;
  }
  let pgQuietTimer=null;
  function drawPosterQuiet(){ clearTimeout(pgQuietTimer); pgQuietTimer=setTimeout(drawPoster,10); }

  /* ---- logo badges (left/right corner monograms + optional premium centre badge) ---- */
  function pgDrawCircleLogo(ctx,url,cx,cy,r,ringColor){
    ctx.save();
    ctx.shadowColor='rgba(0,0,0,0.35)';ctx.shadowBlur=10;ctx.shadowOffsetY=3;
    ctx.beginPath();ctx.arc(cx,cy,r,0,Math.PI*2);
    ctx.fillStyle='rgba(0,0,0,0.15)';ctx.fill();
    ctx.restore();
    /* every logo lands at the exact same fixed diameter (2r), cover-cropped so
       source images of any size/aspect ratio never stretch or overflow */
    pgGetImg(url,function(img){
      ctx.save();
      ctx.beginPath();ctx.arc(cx,cy,r-3,0,Math.PI*2);ctx.clip();
      ctx.fillStyle='#ffffff';ctx.fillRect(cx-r,cy-r,r*2,r*2);
      const scale=Math.max((r*2)/img.width,(r*2)/img.height);
      const dw=img.width*scale, dh=img.height*scale;
      ctx.drawImage(img, cx-dw/2, cy-dh/2, dw, dh);
      ctx.restore();
    });
    /* gradient coin-ring for a premium finish */
    const ringGrad=ctx.createLinearGradient(cx-r,cy-r,cx+r,cy+r);
    ringGrad.addColorStop(0,'#FFF6D6');ringGrad.addColorStop(0.5,ringColor);ringGrad.addColorStop(1,'#FFF6D6');
    ctx.save();
    ctx.beginPath();ctx.arc(cx,cy,r,0,Math.PI*2);
    ctx.lineWidth=4;ctx.strokeStyle=ringGrad;ctx.stroke();
    ctx.beginPath();ctx.arc(cx,cy,r-4,0,Math.PI*2);
    ctx.lineWidth=1;ctx.strokeStyle='rgba(255,255,255,0.6)';ctx.stroke();
    ctx.restore();
  }
  function pgDrawLogos(ctx,areaX,areaW,cy,r,ringColor){
    pgDrawCircleLogo(ctx,LOGO_LEFT_URL, areaX+r+4, cy, r, ringColor);
    pgDrawCircleLogo(ctx,LOGO_RIGHT_URL, areaX+areaW-r-4, cy, r, ringColor);
  }

  function drawPoster(){
    const canvas=document.getElementById('pgCanvas');
    if(!canvas || !canvas.getContext) return;
    const ctx=canvas.getContext('2d');
    const W=canvas.width, H=canvas.height;
    const idx = PG.templateIdx===null ? pgTodaysTemplateIndex() : PG.templateIdx;
    const P=PG_PALETTES[idx];
    if(P.dark){ drawDarkPoster(ctx,W,H,P); return; }
    if(P.silk){ drawSilkPoster(ctx,W,H,P); return; }
    const frameW=78;

    ctx.clearRect(0,0,W,H);

    const g=ctx.createLinearGradient(0,0,W,H);
    g.addColorStop(0,P.bg1);g.addColorStop(0.5,P.bg2);g.addColorStop(1,P.bg1);
    ctx.fillStyle=g;ctx.fillRect(0,0,W,H);

    const rg=ctx.createRadialGradient(W/2,H*0.15,40,W/2,H*0.15,W*0.85);
    rg.addColorStop(0,'rgba(255,255,255,0.35)');rg.addColorStop(1,'rgba(255,255,255,0)');
    ctx.fillStyle=rg;ctx.fillRect(0,0,W,H);

    pgRoundRectPath(ctx,16,16,W-32,H-32,28); ctx.lineWidth=6;ctx.strokeStyle=P.frame1;ctx.stroke();
    pgRoundRectPath(ctx,30,30,W-60,H-60,24); ctx.lineWidth=3;ctx.strokeStyle=P.frame2;ctx.stroke();

    for(let x=frameW;x<W-frameW;x+=40){ pgDrawDiamond(ctx,x,50,7,P.frame2); pgDrawDiamond(ctx,x,H-50,7,P.frame2); }
    for(let y=90;y<H-90;y+=40){ pgDrawDiamond(ctx,50,y,7,P.frame2); pgDrawDiamond(ctx,W-50,y,7,P.frame2); }

    pgCornerFlourish(ctx,70,70,0,P);
    pgCornerFlourish(ctx,W-70,70,Math.PI/2,P);
    pgCornerFlourish(ctx,W-70,H-70,Math.PI,P);
    pgCornerFlourish(ctx,70,H-70,-Math.PI/2,P);

    pgFillRoundRect(ctx,frameW,frameW,W-frameW*2,H-frameW*2,20,P.panel);
    pgRoundRectPath(ctx,frameW,frameW,W-frameW*2,H-frameW*2,20); ctx.lineWidth=2;ctx.strokeStyle=P.bg2;ctx.stroke();

    const areaX=frameW+30, areaW=W-frameW*2-60;
    let cy=frameW+26;

    /* ---- logo badges (left & right) ---- */
    const logoR=42;
    pgDrawLogos(ctx,areaX,areaW,cy+logoR,logoR,P.accent);
    cy += logoR*2+16;

    /* ---- top ribbon banner (foil gradient) ---- */
    const ribbonH=50;
    const ribbonGrad=ctx.createLinearGradient(areaX,0,areaX+areaW,0);
    ribbonGrad.addColorStop(0,P.accent2);ribbonGrad.addColorStop(0.5,P.accent);ribbonGrad.addColorStop(1,P.accent2);
    pgFillRoundRect(ctx,areaX,cy,areaW,ribbonH,16,ribbonGrad);
    ctx.save();
    pgRoundRectPath(ctx,areaX,cy,areaW,ribbonH,16);ctx.lineWidth=1.5;ctx.strokeStyle=P.frame1;ctx.stroke();
    ctx.textAlign='center';ctx.textBaseline='middle';
    ctx.font='700 24px "Playfair Display",serif';
    const foilGrad=ctx.createLinearGradient(0,cy,0,cy+ribbonH);
    foilGrad.addColorStop(0,'#FFF6D6');foilGrad.addColorStop(0.5,'#F2CF6B');foilGrad.addColorStop(1,'#FFF6D6');
    ctx.fillStyle=foilGrad;
    ctx.fillText('\u2726  TODAY\u2019S GOLD & SILVER RATE  \u2726', W/2, cy+ribbonH/2+1, areaW-40);
    ctx.restore();
    cy += ribbonH+18;

    /* ---- shop name pill ---- */
    const nameLines=[]; if(PG.settings.shop_name_ta) nameLines.push(PG.settings.shop_name_ta); if(PG.settings.shop_name_en) nameLines.push(PG.settings.shop_name_en);
    if(!nameLines.length) nameLines.push('Your Shop Name');
    const pillH=34+nameLines.length*44;
    pgFillRoundRect(ctx,areaX,cy,areaW,pillH,20,'#ffffff');
    pgRoundRectPath(ctx,areaX,cy,areaW,pillH,20); ctx.lineWidth=1.5;ctx.strokeStyle=P.bg2;ctx.stroke();
    ctx.textAlign='center';ctx.textBaseline='middle';
    const nameGrad=ctx.createLinearGradient(0,cy,0,cy+pillH);
    nameGrad.addColorStop(0,P.accent2);nameGrad.addColorStop(0.5,P.accent);nameGrad.addColorStop(1,P.accent2);
    nameLines.forEach(function(line,i){
      ctx.font = i===0 ? '700 38px "Cormorant Garamond","Noto Sans Tamil",serif' : '600 26px "Cormorant Garamond",serif';
      ctx.fillStyle=nameGrad;
      ctx.fillText(line, W/2, cy+pillH/2 - ((nameLines.length-1)*22) + i*44, areaW-100);
    });
    /* little diamond flourishes flanking the shop name */
    pgDrawDiamond(ctx, areaX+26, cy+pillH/2, 9, P.accent);
    pgDrawDiamond(ctx, areaX+areaW-26, cy+pillH/2, 9, P.accent);
    cy += pillH+20;

    /* ---- item image boxes (fixed, equal-size, cover-cropped + name ribbon) ---- */
    const items = PG.selected.map(function(nm){ return PG.items.find(function(it){return it.item_name===nm;}); }).filter(Boolean);
    const boxAreaH=366, gap=16;
    if(!items.length){
      pgFillRoundRect(ctx,areaX,cy,areaW,boxAreaH,14,'#111');
      ctx.font='26px Poppins,sans-serif';ctx.fillStyle='#E4C567';ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.fillText('\uD83D\uDC8E Select items on the left', W/2, cy+boxAreaH/2, areaW-40);
    } else {
      /* n=1 -> one full-width fixed box; n=2 -> two equal fixed boxes side by
         side — every box is the SAME fixed boxW x boxAreaH, and every photo is
         "cover" scaled+centred to fill it exactly (no stretching, no gaps) */
      const n=items.length, boxW=(areaW-gap*(n-1))/n;
      items.forEach(function(it,i){
        const bx=areaX+i*(boxW+gap);
        ctx.save();
        ctx.shadowColor='rgba(0,0,0,0.35)';ctx.shadowBlur=14;ctx.shadowOffsetY=6;
        pgFillRoundRect(ctx,bx,cy,boxW,boxAreaH,14,'#111');
        ctx.restore();
        pgGetImg(it.item_image,function(img){
          ctx.save();
          pgRoundRectPath(ctx,bx,cy,boxW,boxAreaH,14); ctx.clip();
          const scale=Math.max(boxW/img.width, boxAreaH/img.height);
          const dw=img.width*scale, dh=img.height*scale;
          ctx.drawImage(img, bx+(boxW-dw)/2, cy+(boxAreaH-dh)/2, dw, dh);
          /* bottom name-ribbon caption */
          const capH=40;
          const capGrad=ctx.createLinearGradient(0,cy+boxAreaH-capH,0,cy+boxAreaH);
          capGrad.addColorStop(0,'rgba(0,0,0,0)');capGrad.addColorStop(1,'rgba(0,0,0,0.72)');
          ctx.fillStyle=capGrad; ctx.fillRect(bx,cy+boxAreaH-capH,boxW,capH);
          ctx.fillStyle='#FFFFFF';ctx.font='700 16px Poppins,sans-serif';ctx.textAlign='center';ctx.textBaseline='middle';
          ctx.fillText(it.item_name, bx+boxW/2, cy+boxAreaH-capH/2+1, boxW-14);
          ctx.restore();
        });
        /* double gold ring frame around each item box for a premium finish */
        pgRoundRectPath(ctx,bx+2,cy+2,boxW-4,boxAreaH-4,12); ctx.lineWidth=3;ctx.strokeStyle=P.accent;ctx.stroke();
        pgRoundRectPath(ctx,bx+6,cy+6,boxW-12,boxAreaH-12,9); ctx.lineWidth=1;ctx.strokeStyle='rgba(255,255,255,0.55)';ctx.stroke();
      });
    }
    cy += boxAreaH+22;

    /* ---- date strip ---- */
    const goldRate=$('#pgGoldRate').val()||$('#ljwLiveGold').val()||'0';
    const silverRate=$('#pgSilverRate').val()||$('#ljwLiveSilver').val()||'0';
    let dateStr=$('#pgPosterDate').val();
    let todayStr;
    if(dateStr){
      const parts=dateStr.split('-');
      todayStr = parts.length===3 ? (parts[2]+'-'+parts[1]+'-'+parts[0]) : dateStr;
    } else {
      const d=new Date();
      todayStr=('0'+d.getDate()).slice(-2)+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+d.getFullYear();
    }
    const dateH=42;
    pgFillRoundRect(ctx,areaX,cy,areaW,dateH,14,P.accent);
    ctx.textAlign='center';ctx.textBaseline='middle';
    ctx.font='700 22px "Roboto Mono",monospace'; ctx.fillStyle='#FFF7DE';
    ctx.fillText('\uD83D\uDCC5  '+todayStr, W/2, cy+dateH/2+1, areaW-40);
    cy += dateH+12;

    /* ---- gold & silver rate cards (side by side) ---- */
    const rateH=142, rgap=16, rw=(areaW-rgap)/2;
    function pgRateCard(x,label,rate,metal){
      const isSilver = metal==='silver';
      const cg=ctx.createLinearGradient(x,cy,x,cy+rateH);
      if(isSilver){
        /* true polished-chrome banding for the silver card */
        cg.addColorStop(0,'#FFFFFF');cg.addColorStop(0.30,'#E9ECEF');cg.addColorStop(0.52,'#AEB4BA');
        cg.addColorStop(0.68,'#DDE1E4');cg.addColorStop(1,'#868C93');
      } else {
        cg.addColorStop(0,'#FFF3C0');cg.addColorStop(1,'#E9C246');
      }
      ctx.save();ctx.shadowColor='rgba(0,0,0,0.28)';ctx.shadowBlur=12;ctx.shadowOffsetY=5;
      pgFillRoundRect(ctx,x,cy,rw,rateH,16,cg);
      ctx.restore();
      pgRoundRectPath(ctx,x,cy,rw,rateH,16); ctx.lineWidth=2;ctx.strokeStyle= isSilver ? '#6E7580' : P.accent2; ctx.stroke();
      /* diagonal shine sweep for a metallic highlight */
      ctx.save();
      pgRoundRectPath(ctx,x,cy,rw,rateH,16); ctx.clip();
      const shine=ctx.createLinearGradient(x,cy,x+rw*0.65,cy+rateH);
      shine.addColorStop(0,'rgba(255,255,255,0.65)');shine.addColorStop(0.28,'rgba(255,255,255,0.08)');shine.addColorStop(1,'rgba(255,255,255,0)');
      ctx.fillStyle=shine; ctx.fillRect(x,cy,rw,rateH);
      ctx.restore();
      const textC = isSilver ? '#2E3237' : P.accent2;
      ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.font='800 18px Poppins,sans-serif'; ctx.fillStyle=textC;
      ctx.fillText(label, x+rw/2, cy+34, rw-24);
      ctx.font='800 34px Poppins,sans-serif';
      ctx.fillText('\u20B9'+Number(rate).toLocaleString('en-IN',{minimumFractionDigits:2}), x+rw/2, cy+78, rw-24);
      ctx.font='700 15px Poppins,sans-serif';
      ctx.fillText('PER GRAM', x+rw/2, cy+112, rw-24);
    }
    pgRateCard(areaX,'\u2726 GOLD RATE', goldRate, 'gold');
    pgRateCard(areaX+rw+rgap,'\u2726 SILVER RATE', silverRate, 'silver');
    cy += rateH+20;

    /* ---- address pill (bold, stylish) ---- */
    const addrFont='700 25px "Playfair Display","Cormorant Garamond",serif';
    const addrText='\uD83D\uDCCD  '+(PG.settings.address||'Shop address here');
    const addrLines=pgWrapLines(ctx, addrText, addrFont, areaW-60);
    const addrH=36+addrLines.length*34;
    ctx.save();ctx.shadowColor='rgba(0,0,0,0.18)';ctx.shadowBlur=10;ctx.shadowOffsetY=4;
    pgFillRoundRect(ctx,areaX,cy,areaW,addrH,18,'#ffffff');
    ctx.restore();
    pgRoundRectPath(ctx,areaX,cy,areaW,addrH,18); ctx.lineWidth=2;ctx.strokeStyle=P.accent;ctx.stroke();
    pgDrawWrapped(ctx,addrLines,W/2,cy+addrH/2,addrFont,P.accent2,34);
    cy += addrH+20;

    /* ---- whatsapp / phone row (bold + prominent) ---- */
    const phone=PG.settings.phone||'';
    const phoneText=phone.length===10 ? phone.slice(0,4)+' '+phone.slice(4,7)+' '+phone.slice(7) : phone;
    ctx.font='800 34px "Poppins",sans-serif';
    const textW=ctx.measureText(phoneText).width;
    const totalW=62+16+textW, startX=W/2-totalW/2, waY=cy+24;
    ctx.save();ctx.shadowColor='rgba(0,0,0,0.3)';ctx.shadowBlur=10;
    ctx.beginPath();ctx.arc(startX+27,waY,27,0,Math.PI*2);ctx.fillStyle='#25D366';ctx.fill();
    ctx.restore();
    ctx.lineWidth=2;ctx.strokeStyle='#ffffff';ctx.beginPath();ctx.arc(startX+27,waY,27,0,Math.PI*2);ctx.stroke();
    ctx.fillStyle='#fff';ctx.font='26px sans-serif';ctx.textAlign='center';ctx.textBaseline='middle';ctx.fillText('\u260E',startX+27,waY+1);
    ctx.font='800 34px "Poppins",sans-serif';ctx.fillStyle=P.accent;ctx.textAlign='left';ctx.textBaseline='middle';
    ctx.fillText(phoneText, startX+60, waY+1);
  }

  /* =========================================================
     DARK "MIDNIGHT ROYALE" LAYOUT — deep navy/black editorial
     showcase style: TODAY badge, script headline, ornamental
     rate bar (per-gram + per-sovereign), glowing item spotlight.
  ========================================================= */
  function pgSparkles(ctx,W,H,seedBase,count,goldColor){
    let seed=seedBase;
    function rnd(){ seed=(seed*9301+49297)%233280; return seed/233280; }
    for(let i=0;i<count;i++){
      const x=rnd()*W, y=rnd()*H, r=1+rnd()*2.2, a=0.15+rnd()*0.45;
      ctx.beginPath();ctx.arc(x,y,r,0,Math.PI*2);
      ctx.fillStyle='rgba(255,255,255,'+a.toFixed(2)+')';ctx.fill();
    }
  }
  function drawDarkPoster(ctx,W,H,P){
    ctx.clearRect(0,0,W,H);

    /* deep navy/black backdrop with soft glow */
    const g=ctx.createLinearGradient(0,0,W,H);
    g.addColorStop(0,P.bg1);g.addColorStop(0.55,P.bg2);g.addColorStop(1,'#000000');
    ctx.fillStyle=g;ctx.fillRect(0,0,W,H);
    const rg=ctx.createRadialGradient(W/2,H*0.32,20,W/2,H*0.32,W*0.75);
    rg.addColorStop(0,'rgba(120,150,210,0.22)');rg.addColorStop(1,'rgba(0,0,0,0)');
    ctx.fillStyle=rg;ctx.fillRect(0,0,W,H);
    pgSparkles(ctx,W,H,42,140,P.gold1);

    /* thin double gold border */
    pgRoundRectPath(ctx,26,26,W-52,H-52,18); ctx.lineWidth=2;ctx.strokeStyle=P.gold3;ctx.stroke();
    pgRoundRectPath(ctx,36,36,W-72,H-72,14); ctx.lineWidth=1;ctx.strokeStyle=P.gold2;ctx.stroke();

    const areaX=68, areaW=W-136;
    let cy=76;

    /* ---- logo badges (left & right) ---- */
    const logoR=40;
    pgDrawLogos(ctx,areaX,areaW,cy+logoR-16,logoR,P.gold2);
    cy += logoR*2+8;

    /* ---- TODAY badge (top-left) + date (top-right) ---- */
    ctx.textAlign='left';ctx.textBaseline='middle';
    ctx.font='800 30px Cinzel,"Playfair Display",serif';
    const todayGrad=ctx.createLinearGradient(areaX,0,areaX+140,0);
    todayGrad.addColorStop(0,P.gold1);todayGrad.addColorStop(1,P.gold2);
    ctx.fillStyle=todayGrad; ctx.fillText('TODAY', areaX, cy);
    ctx.fillRect(areaX+2, cy+16, 60, 2);

    let dateStr=$('#pgPosterDate').val();
    let dateOut;
    if(dateStr){ const parts=dateStr.split('-'); dateOut = parts.length===3 ? (parts[2]+'/'+parts[1]+'/'+parts[0]) : dateStr; }
    else { const d=new Date(); dateOut=('0'+d.getDate()).slice(-2)+'/'+('0'+(d.getMonth()+1)).slice(-2)+'/'+d.getFullYear(); }
    ctx.textAlign='right';ctx.font='600 20px "Roboto Mono",monospace'; ctx.fillStyle=P.txt;
    ctx.fillText(dateOut, areaX+areaW, cy);
    cy += 58;

    /* ---- shop name + script "Gold Rate" headline ---- */
    const shopNm = PG.settings.shop_name_en || PG.settings.shop_name_ta || 'Your Shop Name';
    ctx.textAlign='center';
    ctx.font='700 24px "Cormorant Garamond","Noto Sans Tamil",serif'; ctx.fillStyle=P.txt;
    ctx.fillText(shopNm.toUpperCase(), W/2, cy, areaW-40);
    cy += 46;

    const scriptGrad=ctx.createLinearGradient(0,cy-30,0,cy+30);
    scriptGrad.addColorStop(0,P.gold1);scriptGrad.addColorStop(0.5,P.gold2);scriptGrad.addColorStop(1,P.gold1);
    ctx.font='700 64px "Great Vibes",cursive'; ctx.fillStyle=scriptGrad;
    ctx.fillText('Gold Rate', W/2, cy+10, areaW-20);
    cy += 66;

    /* ---- Gold Rate + Silver Rate, side by side in one row ---- */
    const goldRate=Number($('#pgGoldRate').val()||$('#ljwLiveGold').val()||0);
    const silverRate=Number($('#pgSilverRate').val()||$('#ljwLiveSilver').val()||0);
    const barH=100, bgap=16, bw=(areaW-bgap)/2;
    function pgDarkRateCard(x,label,rate,frac,metal){
      const isSilver = metal==='silver';
      const ring = isSilver ? '#D7DBDF' : P.gold2;
      const txtColor = isSilver ? '#EDEFF1' : P.gold1;
      pgRoundRectPath(ctx,x,cy,bw,barH,12); ctx.lineWidth=1.5;ctx.strokeStyle=ring;ctx.stroke();
      if(isSilver){
        const sg=ctx.createLinearGradient(x,cy,x,cy+barH);
        sg.addColorStop(0,'rgba(230,233,236,0.16)');sg.addColorStop(1,'rgba(140,146,152,0.10)');
        pgFillRoundRect(ctx,x+1,cy+1,bw-2,barH-2,11,sg);
        ctx.save();
        pgRoundRectPath(ctx,x+1,cy+1,bw-2,barH-2,11); ctx.clip();
        const shine=ctx.createLinearGradient(x,cy,x+bw*0.55,cy+barH);
        shine.addColorStop(0,'rgba(255,255,255,0.30)');shine.addColorStop(0.4,'rgba(255,255,255,0.03)');shine.addColorStop(1,'rgba(255,255,255,0)');
        ctx.fillStyle=shine; ctx.fillRect(x,cy,bw,barH);
        ctx.restore();
      } else {
        pgFillRoundRect(ctx,x+1,cy+1,bw-2,barH-2,11,'rgba(255,255,255,0.04)');
      }
      ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.font='800 16px Poppins,sans-serif'; ctx.fillStyle=txtColor;
      ctx.fillText(label, x+bw/2, cy+24, bw-24);
      ctx.font='800 32px Poppins,sans-serif'; ctx.fillStyle=txtColor;
      ctx.fillText('\u20B9'+rate.toLocaleString('en-IN',{minimumFractionDigits:frac?2:0}), x+bw/2, cy+58, bw-24);
      ctx.font='700 15px Poppins,sans-serif'; ctx.fillStyle=P.txt;
      ctx.fillText('PER GRAM', x+bw/2, cy+84, bw-24);
    }
    pgDarkRateCard(areaX,'\u2726 GOLD RATE', goldRate, false, 'gold');
    pgDarkRateCard(areaX+bw+bgap,'\u2726 SILVER RATE', silverRate, true, 'silver');
    cy += barH+30;

    /* ---- item spotlight (glowing showcase) ---- */
    const items = PG.selected.map(function(nm){ return PG.items.find(function(it){return it.item_name===nm;}); }).filter(Boolean);
    const spotH=420;
    const glow=ctx.createRadialGradient(W/2,cy+spotH/2,20,W/2,cy+spotH/2,spotH*0.62);
    glow.addColorStop(0,'rgba(140,170,230,0.30)');glow.addColorStop(1,'rgba(140,170,230,0)');
    ctx.fillStyle=glow; ctx.fillRect(areaX,cy,areaW,spotH);

    if(!items.length){
      ctx.font='26px Poppins,sans-serif';ctx.fillStyle=P.gold1;ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.fillText('\uD83D\uDC8E Select items on the left', W/2, cy+spotH/2, areaW-60);
    } else {
      /* n=1 -> one full-width fixed box; n=2 -> two equal fixed boxes side by
         side — every box is the SAME fixed boxW x spotH, and every photo is
         "cover" scaled+centred to fill it exactly (no stretching, no gaps) */
      const n=items.length, gap=18, boxW=(areaW-gap*(n-1))/n;
      items.forEach(function(it,i){
        const bx=areaX+i*(boxW+gap);
        ctx.save();ctx.shadowColor='rgba(0,0,0,0.5)';ctx.shadowBlur=20;ctx.shadowOffsetY=8;
        pgFillRoundRect(ctx,bx,cy,boxW,spotH,16,'rgba(10,14,24,0.55)');
        ctx.restore();
        pgGetImg(it.item_image,function(img){
          ctx.save();
          pgRoundRectPath(ctx,bx+3,cy+3,boxW-6,spotH-6,14); ctx.clip();
          const scale=Math.max((boxW-6)/img.width, (spotH-6)/img.height);
          const dw=img.width*scale, dh=img.height*scale;
          ctx.drawImage(img, bx+3+(boxW-6-dw)/2, cy+3+(spotH-6-dh)/2, dw, dh);
          const capH=42;
          const capGrad=ctx.createLinearGradient(0,cy+spotH-capH,0,cy+spotH);
          capGrad.addColorStop(0,'rgba(0,0,0,0)');capGrad.addColorStop(1,'rgba(0,0,0,0.75)');
          ctx.fillStyle=capGrad; ctx.fillRect(bx,cy+spotH-capH,boxW,capH);
          ctx.fillStyle=P.gold1;ctx.font='700 16px Poppins,sans-serif';ctx.textAlign='center';ctx.textBaseline='middle';
          ctx.fillText(it.item_name, bx+boxW/2, cy+spotH-capH/2+1, boxW-14);
          ctx.restore();
        });
        pgRoundRectPath(ctx,bx+2,cy+2,boxW-4,spotH-4,14); ctx.lineWidth=1.5;ctx.strokeStyle=P.gold2;ctx.stroke();
        pgRoundRectPath(ctx,bx+6,cy+6,boxW-12,spotH-12,10); ctx.lineWidth=1;ctx.strokeStyle='rgba(255,255,255,0.25)';ctx.stroke();
      });
    }
    cy += spotH+30;

    /* ---- address / tagline (bold, stylish) ---- */
    const addrFont='700 22px "Playfair Display","Cormorant Garamond",serif';
    const addrText='\uD83D\uDCCD  '+(PG.settings.address||'Shop address here');
    const addrLines=pgWrapLines(ctx, addrText, addrFont, areaW-60);
    pgDrawWrapped(ctx,addrLines,W/2,cy+addrLines.length*13,addrFont,P.txt,28);
    cy += addrLines.length*28+22;

    /* ---- phone row (bold + prominent) ---- */
    const phone=PG.settings.phone||'';
    const phoneText=phone.length===10 ? phone.slice(0,4)+' '+phone.slice(4,7)+' '+phone.slice(7) : phone;
    ctx.font='800 30px "Poppins",sans-serif';
    const textW=ctx.measureText(phoneText).width;
    const totalW=56+14+textW, startX=W/2-totalW/2, waY=cy+18;
    ctx.save();ctx.shadowColor='rgba(0,0,0,0.4)';ctx.shadowBlur=10;
    ctx.beginPath();ctx.arc(startX+24,waY,24,0,Math.PI*2);ctx.fillStyle='#25D366';ctx.fill();
    ctx.restore();
    ctx.lineWidth=2;ctx.strokeStyle=P.gold2;ctx.beginPath();ctx.arc(startX+24,waY,24,0,Math.PI*2);ctx.stroke();
    ctx.fillStyle='#fff';ctx.font='24px sans-serif';ctx.textAlign='center';ctx.textBaseline='middle';ctx.fillText('\u260E',startX+24,waY+1);
    ctx.font='800 30px "Poppins",sans-serif';ctx.fillStyle=P.gold1;ctx.textAlign='left';ctx.textBaseline='middle';
    ctx.fillText(phoneText, startX+54, waY+1);
  }

  /* =========================================================
     ROYAL SILK SHOWCASE — golden-satin single-product ad layout
     (matches the reference "DIAMOND NECKLACE / RING / BANGLES /
     KAMAL" style poster) + a rate/contact footer band underneath,
     so it stays a fully-usable daily rate poster, not just an ad.
  ========================================================= */
  function pgDrawSpacedText(ctx,text,cx,cy,font,color,spacing,maxWidth){
    ctx.font=font;
    const chars=String(text).split('');
    function widthAt(sp){ let w=0; chars.forEach(function(c){ w+=ctx.measureText(c).width+sp; }); return w-sp; }
    let sp=spacing, totalWidth=widthAt(sp);
    if(maxWidth && totalWidth>maxWidth){
      sp=Math.max(0, spacing-(totalWidth-maxWidth)/Math.max(1,chars.length-1));
      totalWidth=widthAt(sp);
    }
    ctx.fillStyle=color; ctx.textAlign='left'; ctx.textBaseline='middle';
    let x=cx-totalWidth/2;
    chars.forEach(function(c){ ctx.fillText(c,x,cy); x+=ctx.measureText(c).width+sp; });
  }
  /* embossed / extruded "3D model" lettering — stacked offset copies build the
     depth, a bright top face + thin highlight edge sell the raised-metal look */
  function pgDraw3DText(ctx,text,cx,cy,font,topFill,sideColor,depth,spacing,maxWidth){
    for(let i=depth;i>=1;i--){
      pgDrawSpacedText(ctx,text,cx+i*0.9,cy+i*0.9,font,sideColor,spacing,maxWidth);
    }
    ctx.save(); ctx.globalAlpha=0.6;
    pgDrawSpacedText(ctx,text,cx-0.7,cy-0.7,font,'rgba(255,255,255,0.65)',spacing,maxWidth);
    ctx.restore();
    ctx.save();
    ctx.shadowColor='rgba(0,0,0,0.35)'; ctx.shadowBlur=6; ctx.shadowOffsetY=2;
    pgDrawSpacedText(ctx,text,cx,cy,font,topFill,spacing,maxWidth);
    ctx.restore();
  }
  function pgLeafShape(ctx,len,wid,angle,fill){
    ctx.save(); ctx.rotate(angle);
    ctx.beginPath(); ctx.moveTo(0,0);
    ctx.quadraticCurveTo(wid,-len*0.35,0,-len);
    ctx.quadraticCurveTo(-wid,-len*0.35,0,0);
    ctx.closePath(); ctx.fillStyle=fill; ctx.fill();
    ctx.beginPath(); ctx.moveTo(0,-3); ctx.lineTo(0,-len+5);
    ctx.strokeStyle='rgba(255,255,255,0.32)'; ctx.lineWidth=1; ctx.stroke();
    ctx.restore();
  }
  function pgDrawLeafCluster(ctx,x,y,palette,mirror,scale){
    scale=scale||1; const dir=mirror?-1:1;
    const leafGrad=ctx.createLinearGradient(x-60*scale,y-60*scale,x+60*scale,y+60*scale);
    leafGrad.addColorStop(0,palette.leaf1); leafGrad.addColorStop(1,palette.leaf2);
    ctx.save(); ctx.translate(x,y);
    const angles=[-1.15,-0.72,-0.3,0.16,0.55].map(function(a){ return a*dir; });
    const lens=[80,118,145,112,78].map(function(l){ return l*scale; });
    angles.forEach(function(a,i){ ctx.save(); pgLeafShape(ctx,lens[i],(14+i*2)*scale,a,leafGrad); ctx.restore(); });
    ctx.fillStyle=palette.accent;
    for(let i=0;i<5;i++){
      ctx.beginPath(); ctx.arc(dir*(12+i*7)*scale,(-14-i*15)*scale,4.5*scale,0,Math.PI*2); ctx.fill();
      ctx.beginPath(); ctx.arc(dir*(12+i*7)*scale-dir*2,(-14-i*15)*scale-2,1.4*scale,0,Math.PI*2);
      ctx.fillStyle='rgba(255,255,255,0.55)'; ctx.fill(); ctx.fillStyle=palette.accent;
    }
    ctx.restore();
  }
  function pgSilkDivider(ctx,cx,cy,width,color){
    const halfGap=26;
    ctx.strokeStyle=color; ctx.lineWidth=1.5;
    ctx.beginPath(); ctx.moveTo(cx-width/2,cy); ctx.lineTo(cx-halfGap,cy); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(cx+halfGap,cy); ctx.lineTo(cx+width/2,cy); ctx.stroke();
    pgDrawDiamond(ctx,cx,cy,11,color);
    ctx.beginPath(); ctx.arc(cx-halfGap,cy,3,0,Math.PI*2); ctx.fillStyle=color; ctx.fill();
    ctx.beginPath(); ctx.arc(cx+halfGap,cy,3,0,Math.PI*2); ctx.fillStyle=color; ctx.fill();
  }
  /* CONTAIN-fit (never crops) so long items like chains/haram always show
     full length; a soft edge feather is fitted to the actual drawn image
     bounds (+pad) instead of the box, so it never eats into the photo. */
  function pgFeatherContain(img,boxW,boxH,pad){
    const off=document.createElement('canvas'); off.width=boxW; off.height=boxH;
    const octx=off.getContext('2d');
    const scale=Math.min(boxW/img.width, boxH/img.height);
    const dw=img.width*scale, dh=img.height*scale;
    const dx=(boxW-dw)/2, dy=(boxH-dh)/2;
    octx.drawImage(img,dx,dy,dw,dh);
    octx.globalCompositeOperation='destination-in';
    const cx=boxW/2, cy=boxH/2;
    const rx=dw/2+pad, ry=dh/2+pad;
    const rMax=Math.max(rx,ry);
    octx.save();
    octx.translate(cx,cy);
    octx.scale(rx/rMax, ry/rMax);
    octx.translate(-cx,-cy);
    const grad=octx.createRadialGradient(cx,cy,rMax*0.74,cx,cy,rMax);
    grad.addColorStop(0,'rgba(0,0,0,1)'); grad.addColorStop(1,'rgba(0,0,0,0)');
    octx.fillStyle=grad;
    octx.beginPath(); octx.arc(cx,cy,rMax,0,Math.PI*2); octx.fill();
    octx.restore();
    octx.globalCompositeOperation='source-over';
    return {canvas:off, dx:dx, dy:dy, dw:dw, dh:dh};
  }
  const PG_SILK_TAGLINES={
    necklace:'TIMELESS BEAUTY. ETERNAL ELEGANCE.', haram:'TIMELESS BEAUTY. ETERNAL ELEGANCE.',
    bangle:'CRAFTED TO PERFECTION. DESIGNED TO SHINE.', vala:'CRAFTED TO PERFECTION. DESIGNED TO SHINE.',
    ring:'TIMELESS ELEGANCE. FOREVER BRILLIANT.',
    earring:'TIMELESS TRADITION. RADIANT TODAY.', jimikki:'TIMELESS TRADITION. RADIANT TODAY.', jhumka:'TIMELESS TRADITION. RADIANT TODAY.',
    chain:'STRENGTH IN EVERY LINK. GRACE IN EVERY DETAIL.',
    bracelet:'ELEGANCE THAT WRAPS AROUND YOU.',
    pendant:'A SPARKLE THAT SPEAKS FOR ITSELF.',
    anklet:'EVERY STEP, A STATEMENT.'
  };
  function pgSilkTagline(name){
    const n=(name||'').toLowerCase();
    const key=Object.keys(PG_SILK_TAGLINES).find(function(k){ return n.indexOf(k)!==-1; });
    return key?PG_SILK_TAGLINES[key]:'TIMELESS BEAUTY. ETERNAL ELEGANCE.';
  }
  function drawSilkPoster(ctx,W,H,P){
    ctx.clearRect(0,0,W,H);

    /* ---- warm gold satin backdrop ---- */
    const g=ctx.createLinearGradient(0,0,W,H);
    g.addColorStop(0,P.bg1); g.addColorStop(0.45,P.bg2); g.addColorStop(1,P.bg3);
    ctx.fillStyle=g; ctx.fillRect(0,0,W,H);
    const rg=ctx.createRadialGradient(W*0.5,H*0.22,30,W*0.5,H*0.22,W*0.95);
    rg.addColorStop(0,'rgba(255,255,255,0.30)'); rg.addColorStop(1,'rgba(255,255,255,0)');
    ctx.fillStyle=rg; ctx.fillRect(0,0,W,H);

    /* soft diagonal satin sheen streaks */
    ctx.save(); ctx.globalAlpha=0.10;
    for(let i=-2;i<6;i++){
      ctx.beginPath();
      ctx.moveTo(i*180-120,0); ctx.lineTo(i*180+40,0); ctx.lineTo(i*180-260,H); ctx.lineTo(i*180-400,H);
      ctx.closePath(); ctx.fillStyle='#FFFFFF'; ctx.fill();
    }
    ctx.restore();

    /* thin gold frame */
    pgRoundRectPath(ctx,18,18,W-36,H-36,22); ctx.lineWidth=3; ctx.strokeStyle=P.leaf1; ctx.stroke();
    pgRoundRectPath(ctx,30,30,W-60,H-60,18); ctx.lineWidth=1.5; ctx.strokeStyle=P.leaf2; ctx.stroke();

    /* corner gold-leaf ornaments (peeking off the edges, like the reference posters) */
    pgDrawLeafCluster(ctx,W-30,55,P,false,1.05);
    pgDrawLeafCluster(ctx,30,H-60,P,true,1.05);

    const areaX=70, areaW=W-140;
    let cy=56;

    /* ---- logo badges ---- */
    const logoR=32;
    pgDrawLogos(ctx,areaX,areaW,cy+logoR,logoR,P.accent);
    cy += logoR*2+16;

    /* =========================================================
       SHOP NAME — a styled ribbon banner at the very top, in
       raised/embossed "3D" gold lettering.
    ========================================================= */
    const shopTa=PG.settings.shop_name_ta||'', shopEn=(PG.settings.shop_name_en||'YOUR SHOP NAME').toUpperCase();
    const ribbonH = shopTa ? 62 : 50;
    const ribbonGrad=ctx.createLinearGradient(areaX,cy,areaX+areaW,cy);
    ribbonGrad.addColorStop(0,P.accent2); ribbonGrad.addColorStop(0.5,P.accent); ribbonGrad.addColorStop(1,P.accent2);
    ctx.save(); ctx.shadowColor='rgba(0,0,0,0.30)'; ctx.shadowBlur=10; ctx.shadowOffsetY=4;
    pgFillRoundRect(ctx,areaX,cy,areaW,ribbonH,16,ribbonGrad);
    ctx.restore();
    pgRoundRectPath(ctx,areaX,cy,areaW,ribbonH,16); ctx.lineWidth=1.5; ctx.strokeStyle=P.leaf1; ctx.stroke();
    const foil3D=ctx.createLinearGradient(0,cy,0,cy+ribbonH);
    foil3D.addColorStop(0,'#FFF6D6'); foil3D.addColorStop(0.5,'#F2CF6B'); foil3D.addColorStop(1,'#D9AE52');
    if(shopTa){
      pgDraw3DText(ctx,shopTa,W/2,cy+ribbonH*0.40,'700 27px "Cormorant Garamond","Noto Sans Tamil",serif',foil3D,'#3B1808',2.5,0.5,areaW-70);
      pgDraw3DText(ctx,shopEn,W/2,cy+ribbonH*0.76,'600 15px "Poppins",sans-serif',foil3D,'#3B1808',1.5,2.2,areaW-70);
    } else {
      pgDraw3DText(ctx,shopEn,W/2,cy+ribbonH/2,'700 22px "Cormorant Garamond",serif',foil3D,'#3B1808',2.5,2.4,areaW-70);
    }
    pgDrawDiamond(ctx, areaX+24, cy+ribbonH/2, 8, P.leaf1);
    pgDrawDiamond(ctx, areaX+areaW-24, cy+ribbonH/2, 8, P.leaf1);
    cy += ribbonH+30;

    /* ---- hero product image(s) — CONTAIN fit so nothing is ever cropped;
       up to 2 selected photos show side-by-side like the reference posters. */
    const items = PG.selected.map(function(nm){ return PG.items.find(function(it){ return it.item_name===nm; }); }).filter(Boolean).slice(0,2);
    const heroW=areaW, heroH=400, heroX=areaX, heroY=cy;

    if(!items.length){
      pgFillRoundRect(ctx,heroX,heroY,heroW,heroH,20,'rgba(255,255,255,0.35)');
      ctx.font='600 24px Poppins,sans-serif'; ctx.fillStyle=P.ink; ctx.textAlign='center'; ctx.textBaseline='middle';
      ctx.fillText('\uD83D\uDC8E Select an item on the left', W/2, heroY+heroH/2, heroW-60);
    } else {
      const glow=ctx.createRadialGradient(W/2,heroY+heroH/2,20,W/2,heroY+heroH/2,heroW*0.55);
      glow.addColorStop(0,'rgba(255,255,255,0.45)'); glow.addColorStop(1,'rgba(255,255,255,0)');
      ctx.fillStyle=glow; ctx.fillRect(heroX,heroY,heroW,heroH);

      const n=items.length, gap=20, boxW=(heroW-gap*(n-1))/n;
      items.forEach(function(it,i){
        const bx=heroX+i*(boxW+gap);
        pgGetImg(it.item_image,function(img){
          const feat=pgFeatherContain(img,boxW,heroH,14);
          ctx.save();
          ctx.shadowColor='rgba(60,38,8,0.45)'; ctx.shadowBlur=36; ctx.shadowOffsetY=16;
          ctx.drawImage(feat.canvas,bx,heroY);
          ctx.restore();
        });
      });
    }
    cy = heroY+heroH+44;

    /* ---- product title — raised "3D model" gold lettering ---- */
    const heroForTitle = items[0];
    const titleTxt=(heroForTitle?heroForTitle.item_name:'DIAMOND JEWELLERY').toUpperCase();
    const titleSize = titleTxt.length>16 ? 38 : titleTxt.length>11 ? 46 : 54;
    const title3D=ctx.createLinearGradient(0,cy-titleSize/2,0,cy+titleSize/2);
    title3D.addColorStop(0,'#FFF3C0'); title3D.addColorStop(0.5,P.accent); title3D.addColorStop(1,P.accent2);
    pgDraw3DText(ctx,titleTxt,W/2,cy,'700 '+titleSize+'px "Cormorant Garamond","Playfair Display",serif',title3D,'#6E4A18',3,titleSize*0.16,areaW-40);
    cy += titleSize*0.62+18;

    /* ---- divider ---- */
    pgSilkDivider(ctx,W/2,cy,220,P.accent);
    cy += 36;

    /* ---- tagline ---- */
    const tagline=pgSilkTagline(heroForTitle?heroForTitle.item_name:'');
    pgDrawSpacedText(ctx,tagline,W/2,cy,'600 17px "Poppins",sans-serif',P.accent,2.4,areaW-60);
    cy += 46;

    /* =========================================================
       FOOTER BAND — date, gold/silver rate, address, phone,
       given an embossed / "3D plaque" edge treatment.
    ========================================================= */
    const footY=cy, footH=(H-40)-footY;
    const footGrad=ctx.createLinearGradient(areaX,footY,areaX,footY+footH);
    footGrad.addColorStop(0,P.accent2); footGrad.addColorStop(1,P.accent);
    ctx.save(); ctx.shadowColor='rgba(0,0,0,0.35)'; ctx.shadowBlur=16; ctx.shadowOffsetY=8;
    pgFillRoundRect(ctx,areaX,footY,areaW,footH,22,footGrad);
    ctx.restore();
    pgRoundRectPath(ctx,areaX,footY,areaW,footH,22); ctx.lineWidth=2; ctx.strokeStyle=P.leaf1; ctx.stroke();
    /* inner bevel: bright top-left hairline + dark bottom-right hairline = embossed plaque look */
    pgRoundRectPath(ctx,areaX+4,footY+4,areaW-8,footH-8,18); ctx.lineWidth=1; ctx.strokeStyle='rgba(255,255,255,0.30)'; ctx.stroke();

    let fy=footY+28;

    /* date */
    let dateStr=$('#pgPosterDate').val();
    let dateOut;
    if(dateStr){ const parts=dateStr.split('-'); dateOut = parts.length===3 ? (parts[2]+'-'+parts[1]+'-'+parts[0]) : dateStr; }
    else { const d=new Date(); dateOut=('0'+d.getDate()).slice(-2)+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+d.getFullYear(); }
    ctx.font='600 16px "Roboto Mono",monospace'; ctx.fillStyle='rgba(255,255,255,0.85)';
    ctx.fillText('\uD83D\uDCC5  '+dateOut, W/2, fy+12, areaW-60);
    fy += 34;

    /* gold / silver rate cards */
    const goldRate=$('#pgGoldRate').val()||$('#ljwLiveGold').val()||'0';
    const silverRate=$('#pgSilverRate').val()||$('#ljwLiveSilver').val()||'0';
    const rateH=108, rgap=14, rw=(areaW-30-rgap)/2, rx0=areaX+15;
    function silkRateCard(x,label,rate,isSilver){
      const cg=ctx.createLinearGradient(x,fy,x,fy+rateH);
      if(isSilver){ cg.addColorStop(0,'#FFFFFF'); cg.addColorStop(0.5,'#C9CDD2'); cg.addColorStop(1,'#8B9096'); }
      else { cg.addColorStop(0,'#FFF3C0'); cg.addColorStop(1,'#E9C246'); }
      ctx.save(); ctx.shadowColor='rgba(0,0,0,0.35)'; ctx.shadowBlur=10; ctx.shadowOffsetY=4;
      pgFillRoundRect(ctx,x,fy,rw,rateH,14,cg);
      ctx.restore();
      pgRoundRectPath(ctx,x,fy,rw,rateH,14); ctx.lineWidth=1.5; ctx.strokeStyle=P.leaf1; ctx.stroke();
      const textC = isSilver ? '#2E3237' : P.accent2;
      ctx.textAlign='center'; ctx.textBaseline='middle';
      ctx.font='800 14px Poppins,sans-serif'; ctx.fillStyle=textC;
      ctx.fillText(label, x+rw/2, fy+24, rw-20);
      ctx.font='800 27px Poppins,sans-serif';
      ctx.fillText('\u20B9'+Number(rate).toLocaleString('en-IN',{minimumFractionDigits:2}), x+rw/2, fy+58, rw-20);
      ctx.font='700 12px Poppins,sans-serif';
      ctx.fillText('PER GRAM', x+rw/2, fy+86, rw-20);
    }
    silkRateCard(rx0,'\u2726 GOLD RATE', goldRate, false);
    silkRateCard(rx0+rw+rgap,'\u2726 SILVER RATE', silverRate, true);
    fy += rateH+22;

    /* address */
    const addrFont='600 16px "Poppins",sans-serif';
    const addrText='\uD83D\uDCCD  '+(PG.settings.address||'Shop address here');
    const addrLines=pgWrapLines(ctx, addrText, addrFont, areaW-60);
    pgDrawWrapped(ctx,addrLines,W/2,fy+(addrLines.length-1)*11,addrFont,'#FFF3D6',22);
    fy += addrLines.length*22+22;

    /* phone / whatsapp */
    const phone=PG.settings.phone||'';
    const phoneText=phone.length===10 ? phone.slice(0,4)+' '+phone.slice(4,7)+' '+phone.slice(7) : phone;
    ctx.font='800 24px "Poppins",sans-serif';
    const textW=ctx.measureText(phoneText).width;
    const totalW=46+12+textW, startX=W/2-totalW/2, waY=fy+6;
    ctx.beginPath(); ctx.arc(startX+20,waY,20,0,Math.PI*2); ctx.fillStyle='#25D366'; ctx.fill();
    ctx.lineWidth=2; ctx.strokeStyle='#ffffff'; ctx.beginPath(); ctx.arc(startX+20,waY,20,0,Math.PI*2); ctx.stroke();
    ctx.fillStyle='#fff'; ctx.font='19px sans-serif'; ctx.textAlign='center'; ctx.textBaseline='middle'; ctx.fillText('\u260E',startX+20,waY+1);
    ctx.font='800 24px "Poppins",sans-serif'; ctx.fillStyle='#FFF3D6'; ctx.textAlign='left'; ctx.textBaseline='middle';
    ctx.fillText(phoneText, startX+44, waY+1);
  }

  /* ---- download / share ---- */
  function pgFileName(){ return 'LJW-Rate-Poster-'+new Date().toISOString().slice(0,10)+'.png'; }
  $('#pgDownloadBtn').on('click',function(){
    const canvas=document.getElementById('pgCanvas');
    const link=document.createElement('a');
    link.download=pgFileName(); link.href=canvas.toDataURL('image/png'); link.click();
    toast('⬇️ Poster downloaded','success');
  });
  $('#pgShareBtn').on('click',function(){
    const canvas=document.getElementById('pgCanvas');
    canvas.toBlob(function(blob){
      const file=new File([blob], pgFileName(), {type:'image/png'});
      if(navigator.canShare && navigator.canShare({files:[file]})){
        navigator.share({ files:[file], title: PG.settings.shop_name_en||'Rate Poster', text:(PG.settings.shop_name_en||'')+' - Today\'s Gold & Silver Rate' }).catch(function(){});
      } else {
        toast('📤 Indha browser-la direct share ஆகாது — download panni WhatsApp/Gallery-la irundhu share pannunga','info');
        $('#pgDownloadBtn').trigger('click');
      }
    },'image/png');
  });
  $('#pgWaBtn').on('click',function(){
    const num=($('#pgSendPhone').val()||'').replace(/[^0-9]/g,'');
    const canvas=document.getElementById('pgCanvas');
    canvas.toBlob(function(blob){
      const file=new File([blob], pgFileName(), {type:'image/png'});
      if(navigator.canShare && navigator.canShare({files:[file]})){
        navigator.share({ files:[file], text:'Today\'s Gold & Silver Rate — '+(PG.settings.shop_name_en||'') }).catch(function(){});
      } else {
        $('#pgDownloadBtn').trigger('click');
        const text=encodeURIComponent('Today\'s Gold & Silver Rate — '+(PG.settings.shop_name_en||'')+'. (Poster download aachu, attach panni anupunga)');
        const base = num ? 'https://wa.me/91'+num : 'https://wa.me/';
        window.open(base+'?text='+text,'_blank');
        toast('📥 Poster downloaded — WhatsApp la image-a manually attach pannunga (browser namba specific number-ku file auto-attach panna anumathikkathu)','info');
      }
    },'image/png');
  });

  /* ---- gold/silver rate + date (editable, defaults from Tab 1 live rate + today) ---- */
  function pgTodayISO(){
    const d=new Date();
    return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2);
  }
  function pgInitRateDate(force){
    if(force || $('#pgGoldRate').val()==='')   $('#pgGoldRate').val($('#ljwLiveGold').val()||'');
    if(force || $('#pgSilverRate').val()==='') $('#pgSilverRate').val($('#ljwLiveSilver').val()||'');
    if(!$('#pgPosterDate').val()) $('#pgPosterDate').val(pgTodayISO());
  }
  $('#pgGoldRate,#pgSilverRate,#pgPosterDate').on('input change',function(){ drawPoster(); });
  $(document).on('click','.ljw-tab[data-tab="tab6"]',function(){ pgInitRateDate(false); drawPoster(); });

  pgInitRateDate(true);
  pgBuildSwatches();
  loadPosterSettings();
  loadPosterItems();
  if(document.fonts && document.fonts.ready){ document.fonts.ready.then(function(){ drawPoster(); }); }
  setTimeout(drawPoster, 350);

  function t1Recalc(){
    const oldW=num('t1OldWeight'),oldP=num('t1OldPurity');
    const pure=oldW*(oldP/100);setVal('t1PureWeight',pure,3);
    const w916=pure>0?pure/0.916:0;setVal('t1W916',w916,3);
    const stone=num('t1StoneWeight');setVal('t1Net916',w916-stone,3);
    $('#t1AdvTbody tr').each(function(){
      const id=this.id.replace('t1Adv','');
      const amt=num('t1AdvAmt'+id),rate=num('t1AdvRate'+id);
      setVal('t1AdvGold'+id,rate>0?amt/rate:0,3);
    });
  }
  ['t1OldWeight','t1OldPurity','t1StoneWeight'].forEach(id=>$('#'+id).on('input',t1Recalc));
  $(document).on('input','#t1AdvTbody input',t1Recalc);

  let custTimer=null;
  $('#t1CustPhone').on('input',function(){
    this.value=this.value.replace(/\D/g,'').slice(0,10);
    const ok=this.value.length===10;
    $('#t1WaBtn').prop('disabled',!ok);
    clearTimeout(custTimer);
    if(!ok){$('#t1CustHistory').hide();t1RenderGoldCredits([]);return}
    const ph=this.value;
    custTimer=setTimeout(function(){
      $.post(AJAX,{action:'ljw_lookup_customer',nonce:NONCE,phone:ph},function(res){
        const $p=$('#t1CustHistory');
        if(!res.success){$p.hide();t1RenderGoldCredits([]);return}
        t1RenderGoldCredits(res.data.gold_credits||[]);
        if(!res.data.found){$p.hide();return}
        const d=res.data;
        let html='<span class="ch-title">'+(d.pending_total>0?'⚠️ ':'👤 ')+'Returning Customer — '+d.total_visits+' visit(s)</span>';
        if(d.pending_total>0) html+='<div>Pending: <strong>'+fmtM(d.pending_total)+'</strong></div>';
        if(d.recent&&d.recent.length){
          if(!$('#t1CustName').val())$('#t1CustName').val(d.recent[0].customer_name);
          if(!$('#t1CustVillage').val())$('#t1CustVillage').val(d.recent[0].customer_village);
        }
        $p.html(html).toggleClass('pending',d.pending_total>0).show();
      });
    },400);
  });

  // Renders the "customer has extra gold" banner (used by both Tab 1
  // and Tab 4) and lets staff apply part or all of it to the order
  // being created now. Applying reserves that weight against the
  // credit server-side (on Save) so it can't be double-used elsewhere.
  function ljwRenderGoldCredits(prefix, credits){
    const $b=$('#'+prefix+'GoldCredit');
    $('#'+prefix+'ApplyCreditId').val(0);
    $('#'+prefix+'ApplyCreditWeight').val(0);
    if(!credits||!credits.length){$b.hide().empty();return}
    let html='<span class="gc-title">✨ இந்த customer-ku extra gold credit இருக்கு!</span>';
    credits.forEach(function(c){
      html+=`<div class="gc-row" data-credit-id="${c.id}">
        <div class="gc-src">Bill <b>${c.source_bill_no}</b> — Available: <b>${(+c.remaining_weight).toFixed(3)} g</b> (~${fmtM(c.estimated_value)})</div>
        <div class="gc-amt-wrap">
          <input type="number" step="0.001" min="0" max="${c.remaining_weight}" value="${(+c.remaining_weight).toFixed(3)}" class="gc-amt-input">
          <span>g</span>
        </div>
        <button type="button" class="gc-apply-btn" data-id="${c.id}" data-max="${c.remaining_weight}" data-prefix="${prefix}">Use for this order</button>
      </div>`;
    });
    const phone=$('#'+prefix+'CustPhone').val()||'';
    html+=`<div style="margin-top:8px;text-align:right"><a href="?ljw_gold_credits=1&phone=${encodeURIComponent(phone)}" target="_blank" style="font-size:12px;color:#1F4B3F;font-weight:600">🕒 Full Gold Credit History →</a></div>`;
    $b.html(html).show();
  }
  function t1RenderGoldCredits(credits){ ljwRenderGoldCredits('t1',credits); }
  $(document).on('click','.ljw-gold-credit-banner .gc-apply-btn',function(){
    const $btn=$(this),$banner=$btn.closest('.ljw-gold-credit-banner'),prefix=$btn.data('prefix');
    const $row=$btn.closest('.gc-row'),id=$btn.data('id'),max=parseFloat($btn.data('max'))||0;
    let wt=parseFloat($row.find('.gc-amt-input').val())||0;
    if(wt<=0){toast('❌ Enter a valid gold weight','error');return}
    if(wt>max)wt=max;
    if($btn.hasClass('applied')){
      // un-apply
      $('#'+prefix+'ApplyCreditId').val(0);$('#'+prefix+'ApplyCreditWeight').val(0);
      $btn.removeClass('applied').text('Use for this order');
      $row.find('.gc-applied-note').remove();
      $row.find('.gc-amt-input').prop('disabled',false);
      if(prefix==='t4')t4Recalc();
      return;
    }
    // Only one credit can be applied per order.
    $banner.find('.gc-apply-btn').removeClass('applied').text('Use for this order');
    $banner.find('.gc-applied-note').remove();
    $banner.find('.gc-amt-input').prop('disabled',false);
    $('#'+prefix+'ApplyCreditId').val(id);
    $('#'+prefix+'ApplyCreditWeight').val(wt.toFixed(3));
    $btn.addClass('applied').text('✓ Applied — click to undo');
    $row.find('.gc-amt-input').prop('disabled',true);
    $row.append('<div class="gc-applied-note" style="flex-basis:100%">'+wt.toFixed(3)+' g will be taken from this credit for the current order.</div>');
    if(prefix==='t4')t4Recalc();
  });

  $('#t1WaBtn').on('click',function(){
    const ph=$('#t1CustPhone').val();if(ph.length!==10)return;
    const nm=$('#t1CustName').val()||'Sir/Madam';
    window.open('https://wa.me/91'+ph+'?text='+encodeURIComponent('வணக்கம் '+nm+'! 🙏\nLakshmanan Jewel Works\n☎ 94863 37947'),'_blank');
  });

  $('#t1AddAdvBtn').on('click',function(){
    t1AdvCount++;const id=t1AdvCount;
    $('#t1AdvTbody').append(`<tr id="t1Adv${id}">
      <td><input type="date" id="t1AdvDate${id}" value="${new Date().toISOString().split('T')[0]}"></td>
      <td><input type="number" step="0.01" id="t1AdvAmt${id}"></td>
      <td><input type="number" step="0.01" id="t1AdvRate${id}" value="${$('#ljwLiveGold').val()||''}"></td>
      <td><input type="text" id="t1AdvGold${id}" readonly value="0.000"></td>
      <td><select id="t1AdvMode${id}"><option>Cash</option><option>UPI / GPay</option><option>Bank Transfer</option><option>Cheque</option><option>Card</option></select></td>
      <td style="min-width:110px"><input type="text" id="t1AdvRef${id}" placeholder="Optional" style="width:100px"></td>
      <td style="text-align:center">
        <input type="hidden" id="t1AdvProof${id}" value="">
        <button type="button" class="ljw-item-img-btn ljw-generic-upload-btn" data-hidden="t1AdvProof${id}" data-thumbwrap="t1AdvProofWrap${id}" data-thumbimg="t1AdvProofImg${id}">📷 Optional</button>
        <div class="ljw-pay-proof-thumb" id="t1AdvProofWrap${id}" style="justify-content:center;margin-top:4px">
          <img id="t1AdvProofImg${id}" src="" class="ljw-lb-trigger">
          <button type="button" class="rm" data-clear="t1AdvProof${id}|t1AdvProofWrap${id}">✕</button>
        </div>
      </td>
      <td><input type="text" id="t1AdvNote${id}" placeholder="First advance" style="width:90px"></td>
      <td><button type="button" class="del-btn" data-target="t1Adv${id}">✕</button></td>
    </tr>`);
    $('#t1AdvEmpty').hide();
    t1Recalc();
  });
  $(document).on('click','.del-btn',function(){
    const t=$(this).data('target');if(t)$('#'+t).remove();
    if($('#t1AdvTbody tr').length===0)$('#t1AdvEmpty').show();
    t1Recalc();t3Recalc();t4Recalc();
  });

  let t1Saving=false;
  $('#t1SaveBtn').on('click',function(){
    const name=$('#t1CustName').val().trim();
    if(!name){toast('❌ Customer name required','error');return}
    if(t1Saving)return;t1Saving=true;
    const $btn=$(this);setBtnLoading($btn,true);
    $('#t1Success').removeClass('show');

    const advances=[];
    $('#t1AdvTbody tr').each(function(){
      const id=this.id.replace('t1Adv','');
      advances.push({
        date:$('#t1AdvDate'+id).val(),
        amount:num('t1AdvAmt'+id),
        rate:num('t1AdvRate'+id),
        payment_mode:$('#t1AdvMode'+id).val(),
        payment_ref_number:$('#t1AdvRef'+id).val(),
        payment_proof_image:$('#t1AdvProof'+id).val(),
        note:$('#t1AdvNote'+id).val()
      });
    });

    $.post(AJAX,{
      action:'ljw_save_new_bill',nonce:NONCE,
      custName:$('#t1CustName').val(),
      custPhone:$('#t1CustPhone').val(),
      custVillage:$('#t1CustVillage').val(),
      oldWeight:num('t1OldWeight'),
      oldPurity:num('t1OldPurity'),
      stoneWeight:num('t1StoneWeight'),
      billDate:$('#t1BillDate').val(),
      expectedDelivery:$('#t1ExpDelivery').val(),
      advances:JSON.stringify(advances),
      applyCreditId:num('t1ApplyCreditId'),
      applyCreditWeight:num('t1ApplyCreditWeight')
    },function(res){
      if(res.success){
        t1Saved=res.data;
        t1Saved._formCache={
          name:$('#t1CustName').val(),
          phone:$('#t1CustPhone').val(),
          oldWt:num('t1OldWeight'),
          oldPurity:num('t1OldPurity'),
          pureWt:$('#t1PureWeight').val(),
          w916:$('#t1W916').val(),
          stone:num('t1StoneWeight'),
          net916:$('#t1Net916').val(),
          advTotal:advances.reduce((s,a)=>s+(+a.amount||0),0),
          expDelivery:$('#t1ExpDelivery').val()
        };
        toast('✅ Bill saved to database!','success');
        if(res.data.applied_credit_weight>0){
          toast('✨ '+(+res.data.applied_credit_weight).toFixed(3)+'g extra gold credit applied to this order','success');
        }
        t1ShowSuccess(t1Saved);
        try{sessionStorage.setItem('ljwLastSaved_tab1',JSON.stringify(t1Saved));sessionStorage.setItem('ljwActiveTab','tab1')}catch(e){}
        setTimeout(function(){location.reload();},900);
      } else toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
    }).fail(function(){toast('❌ Network error','error')}).always(function(){
      t1Saving=false;setBtnLoading($btn,false);
    });
  });

  $('#t1BtnWA').on('click',function(){
    if(!t1Saved){toast('Save first','error');return}
    const c=t1Saved._formCache;
    if(!c.phone||c.phone.length!==10){toast('❌ Valid 10-digit phone required','error');return}
    const msg=`🙏 வணக்கம் ${c.name}!

*Lakshmanan Jewel Works*
📥 *Old Gold Receipt*

Bill No: ${t1Saved.bill_no}
Date: ${$('#t1BillDate').val()||new Date().toISOString().split('T')[0]}

🪙 *Old Gold Details:*
Old Weight: ${(+c.oldWt).toFixed(3)} g
Purity: ${(+c.oldPurity).toFixed(2)}%
Net 916: ${c.net916} g

${c.advTotal>0?`💰 *Advance Paid: ₹${(+c.advTotal).toFixed(2)}*\n`:''}${c.expDelivery?`📅 Expected Delivery: ${c.expDelivery}\n`:''}
🔍 View receipt:
${t1Saved.view_url}

Thank you! 🙏
Contact: 94863 37947`;
    window.open('https://wa.me/91'+c.phone+'?text='+encodeURIComponent(msg),'_blank');
  });

  function t1ShowSuccess(data){
    $('#t1SuccessBillNo').text(data.bill_no);
    $('#t1BtnPrint').attr('href',data.receipt_url);
    $('#t1BtnTag').attr('href',data.receipt_url.replace('ljw_receipt=1','ljw_tag=1'));
    $('#t1BtnView').attr('href',data.view_url);
    if(data.first_adv_url){
      $('#t1BtnAdvReceipt').attr('href',data.first_adv_url).show();
    } else {
      $('#t1BtnAdvReceipt').hide();
    }
    $('#t1Success').addClass('show');
  }

  $('#t1NewBillBtn').on('click',function(){
    if(!confirm('Clear form and start a new bill?'))return;
    $('#tab1 input:not(#ljwArea):not(#ljwLiveGold):not(#ljwLiveSilver), #tab1 select').val('');
    $('#t1CustName,#t1CustPhone,#t1CustVillage,#t1OldWeight,#t1OldPurity,#t1StoneWeight').val('');
    setVal('t1PureWeight',0,3);setVal('t1W916',0,3);setVal('t1Net916',0,3);
    $('#t1AdvTbody').empty();$('#t1AdvEmpty').show();
    $('#t1CustHistory').hide();$('#t1WaBtn').prop('disabled',true);
    t1RenderGoldCredits([]);
    $('#t1Success').removeClass('show');
    $('#t1BillDate').val(new Date().toISOString().split('T')[0]);
    t1Saved=null;
    try{sessionStorage.removeItem('ljwLastSaved_tab1')}catch(e){}
    $('html,body').animate({scrollTop:$('#tab1').offset().top-20},400);
  });

  function searchBills(query,$results,onSelect){
    $.post(AJAX,{action:'ljw_search_bills',nonce:NONCE,query:query},function(res){
      $results.empty();
      if(!res.success||!res.data.bills||!res.data.bills.length){
        $results.html('<div style="padding:10px;color:#8a7a5f;font-style:italic">No matching open bills found.</div>');
        return;
      }
      res.data.bills.forEach(function(b){
        const $card=$(`<div class="ljw-search-bill-card">
          <div class="sbc-top"><span class="sbc-no">${b.bill_no} <span class="sbc-phase sbc-phase-${b.bill_phase}">${b.bill_phase==='final'?'Final':'Old Gold'}</span></span><span class="sbc-date">${b.bill_date}</span></div>
          <div class="sbc-name">${b.customer_name} — ${b.customer_phone||''}</div>
          <div class="sbc-details">Old: ${(+b.old_weight).toFixed(3)}g | Net 916: ${(+b.net_916).toFixed(3)}g | Adv: ₹${(+b.advance_total).toFixed(2)}</div>
        </div>`);
        $card.on('click',function(){onSelect(b)});
        $results.append($card);
      });
    });
  }

  function t2ResetForm(){
    $('#t2AdvAmount').val('');$('#t2AdvNote').val('');setVal('t2AdvGold',0,3);
    $('#t2AdvRate').val($('#ljwLiveGold').val()||'');
    $('#t2AdvDate').val(new Date().toISOString().split('T')[0]);
    $('#t2PayMode').val('Cash');
    $('#t2PayRef').val('');$('#t2PayProof').val('');$('#t2PayProofWrap').removeClass('show');$('#t2PayProofStatus').text('');
  }

  function t2ExitEditMode(){
    t2EditingAdvId=null;
    $('#t2EditingNote').hide();
    $('#t2SaveBtnLabel').text('Save Advance Payment');
    $('#t2SaveBtnHint').text('Database la store aagum & advance receipt generate aagum');
    t2ResetForm();
  }

  function renderT2PrevAdvances(advances){
    const $tb=$('#t2PrevAdvTbody').empty();
    if(!advances||!advances.length){$('#t2PrevAdvCard').hide();return}
    advances.forEach(function(a){
      const $tr=$(`<tr data-id="${a.id}" style="border-top:1px solid #eee;font-size:12.5px">
        <td style="padding:6px">${a.adv_date||'—'}</td>
        <td style="padding:6px">${a.receipt_no||'—'}</td>
        <td style="padding:6px">₹${(+a.adv_amount).toFixed(2)}</td>
        <td style="padding:6px">₹${(+a.adv_rate).toFixed(2)}</td>
        <td style="padding:6px">${(+a.gold_bought).toFixed(3)}g</td>
        <td style="padding:6px">${a.payment_mode||'—'}</td>
        <td style="padding:6px;white-space:nowrap">
          <button type="button" class="t2AdvEditBtn" style="cursor:pointer;border:none;background:none;color:#2E86AB;font-size:12.5px">✏️ Edit</button>
          <button type="button" class="t2AdvDelBtn" style="cursor:pointer;border:none;background:none;color:#4A0E18;font-size:12.5px">🗑️</button>
        </td>
      </tr>`);
      $tr.data('adv',a);
      $tb.append($tr);
    });
    $('#t2PrevAdvCard').show();
  }

  $(document).on('click','.t2AdvEditBtn',function(){
    const a=$(this).closest('tr').data('adv');
    if(!a)return;
    t2EditingAdvId=a.id;
    $('#t2AdvDate').val(a.adv_date||'');
    $('#t2AdvAmount').val(a.adv_amount);
    $('#t2AdvRate').val(a.adv_rate);
    setVal('t2AdvGold',a.gold_bought,3);
    $('#t2PayMode').val(a.payment_mode||'Cash');
    $('#t2PayRef').val(a.payment_ref_number||'');
    $('#t2AdvNote').val(a.note||'');
    if(a.payment_proof_image){
      $('#t2PayProof').val(a.payment_proof_image);
      $('#t2PayProofImg').attr('src',a.payment_proof_image);
      $('#t2PayProofWrap').addClass('show');
    } else {
      $('#t2PayProof').val('');$('#t2PayProofWrap').removeClass('show');
    }
    $('#t2EditingRcpt').text(a.receipt_no||('#'+a.id));
    $('#t2EditingNote').show();
    $('#t2SaveBtnLabel').text('Update Advance Payment');
    $('#t2SaveBtnHint').text('Database la existing entry update aagum');
    $('html,body').animate({scrollTop:$('#t2EditingNote').offset().top-20},400);
  });

  $('#t2CancelEdit').on('click',function(){t2ExitEditMode()});

  $(document).on('click','.t2AdvDelBtn',function(){
    const $tr=$(this).closest('tr');
    const a=$tr.data('adv');
    if(!a)return;
    if(!confirm('Idha delete pannalama? — Receipt '+(a.receipt_no||a.id)))return;
    $.post(AJAX,{action:'ljw_delete_advance',nonce:NONCE,adv_id:a.id},function(res){
      if(res.success){
        toast('🗑️ Advance deleted from database','success');
        $tr.remove();
        if($('#t2PrevAdvTbody tr').length===0)$('#t2PrevAdvCard').hide();
        $('#t2BillInfo3').html('<b>Total Advance so far:</b> ₹'+(+res.data.adv_total).toFixed(2));
        if(t2SelBill)t2SelBill.advance_total=res.data.adv_total;
        if(t2EditingAdvId===a.id)t2ExitEditMode();
      } else toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
    }).fail(function(){toast('❌ Network error','error')});
  });

  function t2SelectBill(b){
    t2SelBill=b;
    t2ExitEditMode();
    $('#t2BillTitle').text(b.bill_no+' — '+b.customer_name);
    $('#t2BillInfo1').html('<b>Phone:</b> '+(b.customer_phone||'—'));
    $('#t2BillInfo2').html('<b>Old Gold:</b> '+(+b.old_weight).toFixed(3)+'g | <b>Net 916:</b> '+(+b.net_916).toFixed(3)+'g');
    $('#t2BillInfo3').html('<b>Total Advance so far:</b> ₹'+(+b.advance_total).toFixed(2));
    $('#t2SearchResults').empty();$('#t2SelectedBill').show();
    try{sessionStorage.setItem('ljwT2SelBill',JSON.stringify(b))}catch(e){}
    /* Pull the bill's already-saved advances from the database so old data is visible/editable */
    loadBillAdvances(b.id,function(data){
      renderT2PrevAdvances(data.advances||[]);
    });
  }

  $('#t2SearchBtn').on('click',function(){
    const q=$('#t2SearchInput').val().trim();
    if(q.length<2){toast('Type at least 2 chars','error');return}
    searchBills(q,$('#t2SearchResults'),function(b){
      $('#t2Success').removeClass('show');
      t2SelectBill(b);
    });
  });
  $('#t2ChangeBtn').on('click',function(){t2SelBill=null;t2ExitEditMode();$('#t2SelectedBill').hide();$('#t2PrevAdvCard').hide();$('#t2Success').removeClass('show');try{sessionStorage.removeItem('ljwLastSaved_tab2');sessionStorage.removeItem('ljwT2SelBill')}catch(e){}});

  function t2ShowSuccess(data){
    $('#t2SuccessRcptNo').text(data.receipt_no);
    $('#t2BtnPrint').attr('href',data.receipt_url);
    $('#t2BtnViewFullBill').attr('href',data.view_full_bill_url);
    $('#t2Success').addClass('show');
  }

  $('#t2AdvAmount,#t2AdvRate').on('input',function(){
    const amt=num('t2AdvAmount'),rate=num('t2AdvRate');
    setVal('t2AdvGold',rate>0?amt/rate:0,3);
  });

  let t2Saving=false;
  $('#t2SaveAdvBtn').on('click',function(){
    if(!t2SelBill){toast('❌ Select a bill first','error');return}
    const amt=num('t2AdvAmount');
    if(amt<=0){toast('❌ Amount must be > 0','error');return}
    if(t2Saving)return;t2Saving=true;
    const $btn=$(this);setBtnLoading($btn,true);
    $('#t2Success').removeClass('show');

    const isEdit=!!t2EditingAdvId;
    const postData={
      action:isEdit?'ljw_update_advance':'ljw_add_advance',nonce:NONCE,
      bill_id:t2SelBill.id,
      advDate:$('#t2AdvDate').val(),
      advAmount:amt,
      advRate:num('t2AdvRate'),
      paymentMode:$('#t2PayMode').val(),
      paymentRefNumber:$('#t2PayRef').val(),
      paymentProofImage:$('#t2PayProof').val(),
      advNote:$('#t2AdvNote').val()
    };
    if(isEdit)postData.adv_id=t2EditingAdvId;

    $.post(AJAX,postData,function(res){
      if(res.success){
        t2Saved=res.data;
        t2Saved._formCache={
          customer:t2SelBill.customer_name,
          phone:t2SelBill.customer_phone,
          amount:amt,
          rate:num('t2AdvRate'),
          gold:res.data.gold_bought,
          mode:$('#t2PayMode').val(),
          date:$('#t2AdvDate').val(),
          billNo:t2SelBill.bill_no,
          newTotal:res.data.adv_total
        };
        t2Saved.view_full_bill_url='?ljw_bill='+t2SelBill.id;
        toast(isEdit?'✅ Advance updated in database!':'✅ Advance saved to database!','success');
        $('#t2BillInfo3').html('<b>Total Advance:</b> ₹'+(+res.data.adv_total).toFixed(2)+' | <b>Gold bought:</b> '+(+res.data.adv_gold).toFixed(3)+'g');
        t2SelBill.advance_total=res.data.adv_total;
        try{sessionStorage.setItem('ljwT2SelBill',JSON.stringify(t2SelBill))}catch(e){}
        t2ShowSuccess(t2Saved);
        /* Refresh the previously-saved list from the database so it reflects the edit/add immediately */
        loadBillAdvances(t2SelBill.id,function(data){renderT2PrevAdvances(data.advances||[])});
        if(isEdit)t2ExitEditMode();
        try{sessionStorage.setItem('ljwLastSaved_tab2',JSON.stringify(t2Saved));sessionStorage.setItem('ljwActiveTab','tab2')}catch(e){}
        setTimeout(function(){location.reload();},900);
      } else toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
    }).fail(function(){toast('❌ Network error','error')}).always(function(){
      t2Saving=false;setBtnLoading($btn,false);
    });
  });

  $('#t2BtnWA').on('click',function(){
    if(!t2Saved){toast('Save first','error');return}
    const c=t2Saved._formCache;
    if(!c.phone||c.phone.length!==10){toast('❌ Valid phone required','error');return}
    const msg=`🙏 வணக்கம் ${c.customer}!

*Lakshmanan Jewel Works*
💰 *Advance Payment Receipt*

Receipt No: ${t2Saved.receipt_no}
Bill No: ${c.billNo}
Date: ${c.date}

*✓ Amount Received: ₹${(+c.amount).toFixed(2)}*
Payment Mode: ${c.mode}
Gold Bought: ${(+c.gold).toFixed(3)} g

📊 *Overall Status:*
Total Advances So Far: ₹${(+c.newTotal).toFixed(2)}

🔍 View receipt:
${t2Saved.view_url}

Thank you! 🙏
Contact: 94863 37947`;
    window.open('https://wa.me/91'+c.phone+'?text='+encodeURIComponent(msg),'_blank');
  });

  $('#t2AddMoreBtn').on('click',function(){
    $('#t2Success').removeClass('show');
    try{sessionStorage.removeItem('ljwLastSaved_tab2')}catch(e){}
    $('#t2AdvAmount').val('');$('#t2AdvNote').val('');setVal('t2AdvGold',0,3);
    $('#t2AdvDate').val(new Date().toISOString().split('T')[0]);
    $('#t2PayRef').val('');$('#t2PayProof').val('');$('#t2PayProofWrap').removeClass('show');$('#t2PayProofStatus').text('');
    if(t2SelBill&&t2Saved) t2SelBill.advance_total=t2Saved.adv_total;
    $('html,body').animate({scrollTop:$('#t2SelectedBill').offset().top-20},400);
  });

  function loadBillAdvances(billId,cb){
    $.post(AJAX,{action:'ljw_load_bill',nonce:NONCE,bill_id:billId},function(res){if(res.success&&cb)cb(res.data)});
  }

  $('#t3SearchBtn').on('click',function(){
    const q=$('#t3SearchInput').val().trim();
    if(q.length<2){toast('Type at least 2 chars','error');return}
    searchBills(q,$('#t3SearchResults'),function(b){
      t3SelBill=b;
      $('#t3BillTitle').text(b.bill_no+' — '+b.customer_name);
      $('#t3BillInfo1').html('<b>Phone:</b> '+(b.customer_phone||'—'));
      $('#t3BillInfo2').html('<b>Old Gold:</b> '+(+b.old_weight).toFixed(3)+'g | <b>Net 916:</b> '+(+b.net_916).toFixed(3)+'g'+((+b.applied_credit_weight||0)>0?' | <b>✨ Extra Credit:</b> '+(+b.applied_credit_weight).toFixed(3)+'g':''));
      $('#t3BillInfo3').html('<b>Total Advance:</b> ₹'+(+b.advance_total).toFixed(2));
      $('#t3BillInfo4').html('<b>Status:</b> '+(b.order_status||'received'));
      $('#t3SearchResults').empty();$('#t3SelectedBill').show();
      $('#t3GoldRate').val($('#ljwLiveGold').val()||'');
      $('#t3SumName').text(b.customer_name);
      $('#t3SumOldGold').text((+b.net_916).toFixed(3)+' g');
      $('#t3Success').removeClass('show');
      /* Clear out any rows left from a previously selected bill before loading this one */
      $('#t3ItemsTbody').empty();t3ItemCount=0;
      loadBillAdvances(b.id,function(data){
        let advGold=0;if(data.advances)data.advances.forEach(a=>advGold+=parseFloat(a.gold_bought||0));
        t3SelBill._advGold=advGold;
        $('#t3BillInfo3').html('<b>Total Advance:</b> ₹'+(+b.advance_total).toFixed(2)+' | <b>Gold:</b> '+advGold.toFixed(3)+'g');

        /* Items already saved to the database for this bill (a previous Final Bill save) —
           repopulate the table with them so the user is editing real old data, not starting blank */
        if(data.items && data.items.length){
          $('#t3ItemsTbody').empty();t3ItemCount=0;
          data.items.forEach(function(it){ t3AddItemRow(it); });
          if(parseFloat(data.bill.gold_rate_final)>0) $('#t3GoldRate').val(data.bill.gold_rate_final);
          if(data.bill.work_charge_mode) $('#t3WorkChargeMode').val(data.bill.work_charge_mode);
          if(data.bill.work_charge_gold_source) $('#t3WcGoldSource').val(data.bill.work_charge_gold_source);
          $('#t3WcPaidDirect').prop('checked', !!parseInt(data.bill.work_charge_paid_direct||0));
          toast('📋 Already saved '+data.items.length+' item(s) loaded — edit & Save to update','success');
        }
        t3Recalc();
      });
    });
  });
  $('#t3ChangeBtn').on('click',function(){t3SelBill=null;$('#t3SelectedBill').hide();$('#t3ItemsTbody').empty();t3ItemCount=0;$('#t3DiscountAmt').val('0');});

  const ITEM_TYPES=['Chain','Kamal','Ring','Bangles','Necklace','Malai','Kappu','Thodu','Jimikki','Ottiyanam','Bracelet','Pendant','Nose Pin','Anklet','Other'];

  function itemImgCellHtml(prefix,id){
    return `<td class="ljw-item-img-cell">
        <input type="hidden" id="${prefix}IImg${id}" value="">
        <img id="${prefix}IImgThumb${id}" class="ljw-item-img-thumb ljw-lb-trigger" style="display:none">
        <div class="ljw-item-img-placeholder" id="${prefix}IImgPh${id}">📷</div>
        <button type="button" class="ljw-item-img-btn ljw-generic-upload-btn" data-hidden="${prefix}IImg${id}" data-thumbimg="${prefix}IImgThumb${id}" data-placeholder="${prefix}IImgPh${id}" data-itemimage="1" data-itemname="${prefix}IName${id}" data-badge="${prefix}IImgBadge${id}">Set</button>
        <span class="ljw-item-master-badge" id="${prefix}IImgBadge${id}" style="display:none">✓ saved</span>
      </td>`;
  }

  /* Separate "Testing Photo" cell — e.g. purity/acid-test photo of the actual piece,
     kept distinct from the item's design photo. Not linked to Item Master reuse,
     since a testing photo is specific to this one item on this one bill. */
  function itemTestImgCellHtml(prefix,id){
    return `<td class="ljw-item-img-cell">
        <input type="hidden" id="${prefix}ITestImg${id}" value="">
        <img id="${prefix}ITestImgThumb${id}" class="ljw-item-img-thumb ljw-lb-trigger" style="display:none">
        <div class="ljw-item-img-placeholder" id="${prefix}ITestImgPh${id}">🧪</div>
        <button type="button" class="ljw-item-img-btn ljw-generic-upload-btn" data-hidden="${prefix}ITestImg${id}" data-thumbimg="${prefix}ITestImgThumb${id}" data-placeholder="${prefix}ITestImgPh${id}">Set</button>
      </td>`;
  }

  /* Adds one item row to Tab 3's items table. Pass `prefill` (an object with the same
     shape as a ljw_bill_items DB row: item_name, item_weight, stone_weight, wastage_pct,
     discount_pct, work_charge, item_image, item_test_image) to repopulate a row with
     data already saved in the database — used when reopening a bill for editing. */
  function t3AddItemRow(prefill){
    t3ItemCount++;const id=t3ItemCount;
    $('#t3ItemsTbody').append(`<tr id="t3Item${id}">
      ${itemImgCellHtml('t3',id)}
      ${itemTestImgCellHtml('t3',id)}
      <td><input type="text" list="ljwItemMasterList" id="t3IName${id}" placeholder="Item name" style="min-width:100px"></td>
      <td><input type="number" step="0.001" id="t3IWeight${id}" style="width:70px"></td>
      <td><input type="number" step="0.001" id="t3IStone${id}" value="0" style="width:65px"></td>
      <td><input type="text" id="t3INet${id}" readonly value="0.000" style="width:65px"></td>
      <td><input type="number" step="0.01" id="t3IWastPct${id}" style="width:55px"></td>
      <td><input type="text" id="t3IWastG${id}" readonly value="0.000" style="width:60px"></td>
      <td><input type="number" step="0.01" id="t3IDiscPct${id}" value="0" style="width:55px"></td>
      <td><input type="text" id="t3IFinalW${id}" readonly value="0.000" style="width:65px"></td>
      <td><input type="text" id="t3IGoldAmt${id}" readonly value="0.00" style="width:80px"></td>
      <td><input type="number" step="0.01" id="t3IWork${id}" style="width:70px"></td>
      <td><input type="text" id="t3ITotal${id}" readonly value="0.00" style="width:85px"></td>
      <td><button type="button" class="del-btn" data-target="t3Item${id}">✕</button></td>
    </tr>`);
    if(prefill){
      $('#t3IName'+id).val(prefill.item_name||'');
      $('#t3IWeight'+id).val(prefill.item_weight||0);
      $('#t3IStone'+id).val(prefill.stone_weight||0);
      $('#t3IWastPct'+id).val(prefill.wastage_pct||0);
      $('#t3IDiscPct'+id).val(prefill.discount_pct||0);
      $('#t3IWork'+id).val(prefill.work_charge||0);
      if(prefill.item_image){
        $('#t3IImg'+id).val(prefill.item_image);
        $('#t3IImgThumb'+id).attr('src',prefill.item_image).show();
        $('#t3IImgPh'+id).hide();
      }
      if(prefill.item_test_image){
        $('#t3ITestImg'+id).val(prefill.item_test_image);
        $('#t3ITestImgThumb'+id).attr('src',prefill.item_test_image).show();
        $('#t3ITestImgPh'+id).hide();
      }
    }
    t3Recalc();
  }

  $('#t3AddItemBtn').on('click',function(){ t3AddItemRow(null); });

  function t3Recalc(){
    const rate=num('t3GoldRate');
    const wcMode=$('#t3WorkChargeMode').val()||'cash';
    const wcGoldSource=$('#t3WcGoldSource').val()||'old_advance';
    $('#t3WcGoldSourceRow').toggle(wcMode==='gold');
    let tw=0,ts=0,twast=0,tfin=0,tgold=0,twork=0,tall=0;
    $('#t3ItemsTbody tr').each(function(){
      const id=this.id.replace('t3Item','');
      const w=num('t3IWeight'+id),stone=num('t3IStone'+id),wp=num('t3IWastPct'+id),dp=num('t3IDiscPct'+id),wc=num('t3IWork'+id);
      const net=w-stone;
      const wastG=net*(wp/100);
      const bd=net+wastG;
      const fin=bd*(1-dp/100);
      const gAmt=fin*rate;
      // Cash mode: work charge added to item total, same as before.
      // Gold mode: work charge NOT added here — it's recovered further down
      // by deducting an equivalent gold weight from Old Gold + Advance Gold.
      const iTot=(wcMode==='gold')?gAmt:(gAmt+wc);
      setVal('t3INet'+id,net,3);
      setVal('t3IWastG'+id,wastG,3);
      setVal('t3IFinalW'+id,fin,3);
      setVal('t3IGoldAmt'+id,gAmt,2);
      setVal('t3ITotal'+id,iTot,2);
      tw+=w;ts+=stone;twast+=wastG;tfin+=fin;tgold+=gAmt;twork+=wc;tall+=iTot;
    });
    $('#t3TotWeight').text(fmtW(tw));
    $('#t3TotStone').text(fmtW(ts));
    $('#t3TotWastage').text(fmtW(twast));
    $('#t3TotFinalWt').text(fmtW(tfin));
    $('#t3TotGoldAmt').text(fmtM(tgold));
    $('#t3TotWork').text(fmtM(twork));
    $('#t3GrandTotal').text(fmtM(tall));

    const itemCount=$('#t3ItemsTbody tr').length;
    $('#t3SumItems').text(itemCount);
    $('#t3SumRate').text(fmtM(rate)+'/g');
    $('#t3SumGoldAmt').text(fmtM(tgold));
    $('#t3SumWork').text(fmtM(twork));
    $('#t3SumTotal').text(fmtM(tall));

    // Defensive re-sync: always keep Customer name in the live Final
    // Statement matching the selected bill, even if the DOM span was ever
    // cleared/overwritten elsewhere. Without this the panel can show "—"
    // even though a bill is selected.
    if(t3SelBill && t3SelBill.customer_name){
      $('#t3SumName').text(t3SelBill.customer_name);
    }

    let oldGoldNet=0,cashAdvGold=0,creditGold=0;
    if(t3SelBill){
      oldGoldNet=parseFloat(t3SelBill.net_916)||0;
      if(t3SelBill._advGold!==undefined) cashAdvGold=t3SelBill._advGold;
      creditGold=parseFloat(t3SelBill.applied_credit_weight)||0;
    }
    $('#t3SumOldGold').text(fmtW(oldGoldNet));
    if(creditGold>0){
      $('#t3SumCreditRow').show();
      $('#t3SumCredit').text(fmtW(creditGold));
    } else {
      $('#t3SumCreditRow').hide();
    }
    let advGold=oldGoldNet+cashAdvGold+creditGold;

    // Work charge in Gold mode: convert total work charge (₹) to gold weight
    // at today's rate, then take that weight off whichever source was
    // selected — 'old_advance' (Old Gold + Advance Gold, as before) or
    // 'item_gold' (the finished items' own gold, which reduces tall/Grand
    // Total directly instead).
    let wcGoldWt=0;
    if(wcMode==='gold' && rate>0 && twork>0){
      if(wcGoldSource==='item_gold'){
        const availItemWt=rate>0?(tgold/rate):0;
        wcGoldWt=Math.min(twork/rate, availItemWt);
        tall-=wcGoldWt*rate;
        $('#t3GrandTotal').text(fmtM(tall));
        $('#t3SumTotal').text(fmtM(tall));
      } else {
        wcGoldWt=Math.min(twork/rate, advGold);
        advGold-=wcGoldWt;
      }
      $('#t3WcGoldRow').show();
      $('#t3SumWcGold').text(fmtW(wcGoldWt)+' (₹'+fmtM(wcGoldWt*rate)+') — '+(wcGoldSource==='item_gold'?'Item-oda own Gold-la irundhu':'Old Gold + Advance-la irundhu'));
    } else {
      $('#t3WcGoldRow').hide();
    }

    const advValue=advGold*rate;
    $('#t3SumAdvance').text(fmtM(advValue)+' (Old Gold '+fmtW(oldGoldNet)+' + Advance '+fmtW(cashAdvGold)+(creditGold>0?' + Extra Credit '+fmtW(creditGold):'')+(wcGoldWt>0 && wcGoldSource!=='item_gold'?' − Work Charge '+fmtW(wcGoldWt):'')+' = '+fmtW(advGold)+' × '+fmtM(rate)+')');
    const discAmt=num('t3DiscountAmt');

    // Work Charge Paid Direct: only offered in cash mode. When checked, the
    // work charge already collected in cash/UPI is kept out of the balance
    // — and, so the Grand Total figure itself isn't misleading, it's also
    // subtracted from the Grand Total shown here (customer already gave
    // that amount, so it shouldn't still look "owed" in the total).
    $('#t3WcPaidDirectRow').toggle(wcMode==='cash' && twork>0);
    const wcPaidDirect=(wcMode==='cash' && twork>0 && $('#t3WcPaidDirect').is(':checked'))?twork:0;
    if(wcPaidDirect>0){
      const tallShown=tall-wcPaidDirect;
      $('#t3GrandTotal').text(fmtM(tallShown));
      $('#t3SumTotal').text(fmtM(tallShown));
    }

    const bal=tall-advValue-discAmt-wcPaidDirect;
    if(bal>=0){
      $('#t3BalLabel').text('Balance to Collect / மீதி');
      $('#t3SumBalance').text(fmtM(bal));
      $('#t3ExcessDirectRow').hide();
      $('#t3ExcessModeNone').prop('checked',true);
    } else {
      $('#t3ExcessDirectRow').show();
      const t3ExMode=$('input[name=t3ExcessMode]:checked').val()||'none';
      // Excess amount converted to its gold-weight equivalent at today's
      // rate — shown live here now, not only after Save/Print.
      const excessGoldWt = rate>0 ? Math.abs(bal)/rate : 0;
      const excessWtHtml = ' <small style="font-size:11px;opacity:.85;display:block">🪙 Gold-equivalent: '+fmtW(excessGoldWt)+'</small>';
      if(t3ExMode!=='none'){
        const t3ModeLabel = t3ExMode==='gold' ? '🪙 gold-a direct kudutheachu' : '💵 cash/UPI-la direct kudutheachu';
        $('#t3BalLabel').text('🤝 Excess Paid Direct — Settled / மீதி இல்லை');
        $('#t3SumBalance').html(fmtM(Math.abs(bal))+' <small style="font-size:11px;opacity:.85;display:block">'+t3ModeLabel+' — balance ₹0.00, no Gold Credit saved</small>');
      } else {
        $('#t3BalLabel').text('Excess Advance (→ saved as Gold Credit)');
        $('#t3SumBalance').html(fmtM(Math.abs(bal))+excessWtHtml);
      }
    }
  }
  $(document).on('input','#t3ItemsTbody input, #t3ItemsTbody select, #t3GoldRate, #t3DiscountAmt',t3Recalc);
  $(document).on('change','#t3WorkChargeMode, #t3WcGoldSource, #t3WcPaidDirect, input[name=t3ExcessMode]',t3Recalc);

  let t3Saving=false;
  $('#t3SaveFinalBtn').on('click',function(){
    if(!t3SelBill){toast('❌ Select a bill first','error');return}
    const rate=num('t3GoldRate');
    if(rate<=0){toast('❌ Gold rate required','error');return}
    const items=[];
    $('#t3ItemsTbody tr').each(function(){
      const id=this.id.replace('t3Item','');
      const name=$('#t3IName'+id).val();
      const weight=num('t3IWeight'+id);
      if(!name||weight<=0)return;
      items.push({
        name:name,weight:weight,stone_weight:num('t3IStone'+id),
        wastage_pct:num('t3IWastPct'+id),discount_pct:num('t3IDiscPct'+id),
        work_charge:num('t3IWork'+id),note:'',
        image_url:$('#t3IImg'+id).val(),
        test_image_url:$('#t3ITestImg'+id).val()
      });
    });
    if(!items.length){toast('❌ Add at least one item','error');return}
    if(t3Saving)return;t3Saving=true;
    const $btn=$(this);setBtnLoading($btn,true);
    $('#t3Success').removeClass('show');
    $('#t3BtnDelivered').show().prop('disabled',false).text('✅ Mark as Delivered');
    $('#t3DeliveredDone').hide();

    const t3ExModeSave=$('input[name=t3ExcessMode]:checked').val()||'none';
    const t3WcModeSave=$('#t3WorkChargeMode').val()||'cash';
    const t3WcPaidDirectSave=(t3WcModeSave==='cash' && $('#t3WcPaidDirect').is(':checked'))?1:0;
    $.post(AJAX,{action:'ljw_save_final_bill',nonce:NONCE,bill_id:t3SelBill.id,goldRateFinal:rate,discountAmount:num('t3DiscountAmt'),workChargeMode:t3WcModeSave,workChargeGoldSource:$('#t3WcGoldSource').val()||'old_advance',workChargePaidDirect:t3WcPaidDirectSave,excessPaidDirect:t3ExModeSave!=='none'?1:0,excessPaidDirectMode:t3ExModeSave!=='none'?t3ExModeSave:'cash',items:JSON.stringify(items)},function(res){
      if(res.success){
        t3Saved=res.data;
        t3Saved._formCache={
          customer:t3SelBill.customer_name,
          phone:t3SelBill.customer_phone,
          itemCount:items.length,
          rate:rate,
          net916:t3SelBill.net_916,
          advTotal:t3SelBill.advance_total
        };
        toast('✅ Final bill saved to database!','success');
        $('#t3SuccessBillNo').text(res.data.bill_no);
        if(res.data.excess_paid_direct){
          const t3ModeTxt = res.data.excess_paid_direct_mode==='gold' ? '🪙 Gold-a' : '💵 Cash/UPI-la';
          $('#t3SuccessMsg').html('🎉 Complete <strong>Final Bill Statement</strong> ready!<br>Grand Total: <strong>'+fmtM(res.data.grand_total)+'</strong> | 🤝 Excess <strong>'+fmtM(res.data.excess_paid_direct_amount)+'</strong> ('+t3ModeTxt+') already paid direct — Balance: <strong>₹0.00</strong>');
        } else {
          const t3WcNote=res.data.work_charge_paid_direct?(' | 💵 Work Charge <strong>'+fmtM(res.data.work_charge_paid_direct_amount)+'</strong> already cash/UPI-la vaangitainga'):'';
          $('#t3SuccessMsg').html('🎉 Complete <strong>Final Bill Statement</strong> ready!<br>Grand Total: <strong>'+fmtM(res.data.grand_total)+'</strong> | Balance: <strong>'+fmtM(Math.abs(res.data.balance))+'</strong>'+t3WcNote);
        }
        $('#t3BtnPrint').attr('href',res.data.view_url);
        $('#t3BtnView').attr('href',res.data.view_url);
        $('#t3Success').addClass('show');
        scrollToPanel('t3Success');
      } else toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
    }).fail(function(){toast('❌ Network error','error')}).always(function(){
      t3Saving=false;setBtnLoading($btn,false);
    });
  });

  $('#t3BtnWA').on('click',function(){
    if(!t3Saved){toast('Save first','error');return}
    const c=t3Saved._formCache;
    if(!c.phone||c.phone.length!==10){toast('❌ Valid phone required','error');return}
    const msg=`🙏 வணக்கம் ${c.customer}!

*Lakshmanan Jewel Works*
📋 *Final Bill Statement*

Bill No: ${t3Saved.bill_no}

🪙 Old Gold Net 916: ${(+c.net916).toFixed(3)} g
💍 Total Items: ${c.itemCount}
💵 Gold Rate: ₹${(+c.rate).toFixed(2)}/g

💰 Total Advance Paid: ₹${(+c.advTotal).toFixed(2)}

*GRAND TOTAL: ₹${(+t3Saved.grand_total).toFixed(2)}*
${(+t3Saved.discount_amount||0)>0?'🏷️ Discount Given: ₹'+(+t3Saved.discount_amount).toFixed(2):''}
*${t3Saved.balance>=0?'Balance to Pay':'Excess Advance'}: ₹${Math.abs(+t3Saved.balance).toFixed(2)}*

🔍 View complete statement:
${t3Saved.view_url}

Thank you for choosing us! 🙏
Contact: 94863 37947`;
    window.open('https://wa.me/91'+c.phone+'?text='+encodeURIComponent(msg),'_blank');
  });

  let t3Delivering=false;
  $('#t3BtnDelivered').on('click',function(){
    if(!t3Saved){toast('Save first','error');return}
    if(t3Delivering)return;
    if(!confirm('இந்த ஆர்டரை Delivered ஆக மாற்றவா? / Mark this order as Delivered?'))return;
    t3Delivering=true;
    const $btn=$(this);$btn.prop('disabled',true).text('Updating...');
    $.post(AJAX,{action:'ljw_mark_delivered',nonce:NONCE,bill_id:t3Saved.bill_id},function(res){
      if(res.success){
        toast('✅ '+(res.data.msg||'Marked as Delivered'),'success');
        $('#t3DeliveredTime').text(res.data.delivered_at_display);
        $('#t3BtnDelivered').hide();
        $('#t3DeliveredDone').show();
        ljwCelebrate('Delivered! 🎊','Order successfully marked as delivered');
      } else {
        toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
        $btn.prop('disabled',false).text('✅ Mark as Delivered');
      }
    }).fail(function(){
      toast('❌ Network error','error');
      $btn.prop('disabled',false).text('✅ Mark as Delivered');
    }).always(function(){t3Delivering=false});
  });

  /* ========== TAB 4: NEW SALE (Cash -> Multi-Item Direct Purchase) ========== */
  $('#t4CustPhone').on('input',function(){
    this.value=this.value.replace(/\D/g,'').slice(0,10);
    const ok=this.value.length===10;
    $('#t4WaBtn').prop('disabled',!ok);
    clearTimeout(custTimer4);
    if(!ok){$('#t4CustHistory').hide();ljwRenderGoldCredits('t4',[]);return}
    const ph=this.value;
    custTimer4=setTimeout(function(){
      $.post(AJAX,{action:'ljw_lookup_customer',nonce:NONCE,phone:ph},function(res){
        const $p=$('#t4CustHistory');
        if(!res.success){$p.hide();ljwRenderGoldCredits('t4',[]);return}
        ljwRenderGoldCredits('t4',res.data.gold_credits||[]);
        if(!res.data.found){$p.hide();return}
        const d=res.data;
        let html='<span class="ch-title">'+(d.pending_total>0?'⚠️ ':'👤 ')+'Returning Customer — '+d.total_visits+' visit(s)</span>';
        if(d.pending_total>0) html+='<div>Pending: <strong>'+fmtM(d.pending_total)+'</strong></div>';
        if(d.recent&&d.recent.length){
          if(!$('#t4CustName').val())$('#t4CustName').val(d.recent[0].customer_name);
          if(!$('#t4CustVillage').val())$('#t4CustVillage').val(d.recent[0].customer_village);
        }
        $p.html(html).toggleClass('pending',d.pending_total>0).show();
      });
    },400);
  });
  $('#t4WaBtn').on('click',function(){
    const ph=$('#t4CustPhone').val();if(ph.length!==10)return;
    const nm=$('#t4CustName').val()||'Sir/Madam';
    window.open('https://wa.me/91'+ph+'?text='+encodeURIComponent('வணக்கம் '+nm+'! 🙏\nLakshmanan Jewel Works\n☎ 94863 37947'),'_blank');
  });

  $('#t4AddItemBtn').on('click',function(){
    t4ItemCount++;const id=t4ItemCount;
    $('#t4ItemsTbody').append(`<tr id="t4Item${id}">
      ${itemImgCellHtml('t4',id)}
      ${itemTestImgCellHtml('t4',id)}
      <td><input type="text" list="ljwItemMasterList" id="t4IName${id}" placeholder="Item name" style="min-width:100px"></td>
      <td><input type="number" step="0.001" id="t4IWeight${id}" style="width:70px"></td>
      <td><input type="number" step="0.001" id="t4IStone${id}" value="0" style="width:65px"></td>
      <td><input type="text" id="t4INet${id}" readonly value="0.000" style="width:65px"></td>
      <td><input type="number" step="0.01" id="t4IWastPct${id}" style="width:55px"></td>
      <td><input type="text" id="t4IWastG${id}" readonly value="0.000" style="width:60px"></td>
      <td><input type="number" step="0.01" id="t4IDiscPct${id}" value="0" style="width:55px"></td>
      <td><input type="text" id="t4IFinalW${id}" readonly value="0.000" style="width:65px"></td>
      <td><input type="text" id="t4IGoldAmt${id}" readonly value="0.00" style="width:80px"></td>
      <td><input type="number" step="0.01" id="t4IWork${id}" style="width:70px"></td>
      <td><input type="text" id="t4ITotal${id}" readonly value="0.00" style="width:85px"></td>
      <td><button type="button" class="del-btn" data-target="t4Item${id}">✕</button></td>
    </tr>`);
    t4Recalc();
  });

  function t4Recalc(){
    const rate=num('t4GoldRate');
    const amtRecv=num('t4AmountReceived');
    setVal('t4BudgetGold',rate>0?amtRecv/rate:0,3);
    const creditWt=num('t4ApplyCreditWeight');
    const wcGoldSource=$('#t4WcGoldSource').val()||'old_advance';
    const wcModeSel=$('#t4WorkChargeMode').val()||'cash';
    $('#t4WcGoldSourceRow').toggle(wcModeSel==='gold');
    // Gold mode via 'item_gold' source works on its own. Via the default
    // 'old_advance' source it still needs an actual gold credit applied to
    // this sale — a direct cash sale otherwise has no other gold to deduct from.
    const wcMode=(wcModeSel==='gold' && (wcGoldSource==='item_gold' || creditWt>0))?'gold':'cash';
    let tw=0,ts=0,twast=0,tfin=0,tgold=0,twork=0,tall=0;
    $('#t4ItemsTbody tr').each(function(){
      const id=this.id.replace('t4Item','');
      const w=num('t4IWeight'+id),stone=num('t4IStone'+id),wp=num('t4IWastPct'+id),dp=num('t4IDiscPct'+id),wc=num('t4IWork'+id);
      const net=w-stone;
      const wastG=net*(wp/100);
      const bd=net+wastG;
      const fin=bd*(1-dp/100);
      const gAmt=fin*rate;
      const iTot=(wcMode==='gold')?gAmt:(gAmt+wc);
      setVal('t4INet'+id,net,3);
      setVal('t4IWastG'+id,wastG,3);
      setVal('t4IFinalW'+id,fin,3);
      setVal('t4IGoldAmt'+id,gAmt,2);
      setVal('t4ITotal'+id,iTot,2);
      tw+=w;ts+=stone;twast+=wastG;tfin+=fin;tgold+=gAmt;twork+=wc;tall+=iTot;
    });
    $('#t4TotWeight').text(fmtW(tw));
    $('#t4TotStone').text(fmtW(ts));
    $('#t4TotWastage').text(fmtW(twast));
    $('#t4TotFinalWt').text(fmtW(tfin));
    $('#t4TotGoldAmt').text(fmtM(tgold));
    $('#t4TotWork').text(fmtM(twork));
    $('#t4GrandTotal').text(fmtM(tall));

    const itemCount=$('#t4ItemsTbody tr').length;
    $('#t4SumName').text($('#t4CustName').val()||'—');
    $('#t4SumItems').text(itemCount);
    $('#t4SumRate').text(fmtM(rate)+'/g');
    $('#t4SumGoldAmt').text(fmtM(tgold));
    $('#t4SumWork').text(fmtM(twork));
    $('#t4SumTotal').text(fmtM(tall));
    $('#t4SumReceived').text(fmtM(amtRecv));

    const discAmt=num('t4DiscountAmt');
    let effectiveCreditWt=creditWt;
    let wcGoldWt=0;
    if(wcMode==='gold' && rate>0 && twork>0){
      if(wcGoldSource==='item_gold'){
        const availItemWt=rate>0?(tgold/rate):0;
        wcGoldWt=Math.min(twork/rate, availItemWt);
        tall-=wcGoldWt*rate;
        $('#t4GrandTotal').text(fmtM(tall));
        $('#t4SumTotal').text(fmtM(tall));
      } else {
        wcGoldWt=Math.min(twork/rate, creditWt);
        effectiveCreditWt=creditWt-wcGoldWt;
      }
      $('#t4WcGoldRow').show();
      $('#t4SumWcGold').text(fmtW(wcGoldWt)+' (₹'+fmtM(wcGoldWt*rate)+') — '+(wcGoldSource==='item_gold'?'Item-oda own Gold-la irundhu':'Extra Gold Credit-la irundhu'));
    } else {
      $('#t4WcGoldRow').hide();
    }
    const creditVal=effectiveCreditWt*rate;

    // Work Charge Paid Direct: only offered in cash mode.
    $('#t4WcPaidDirectRow').toggle(wcMode==='cash' && twork>0);
    const wcPaidDirect=(wcMode==='cash' && twork>0 && $('#t4WcPaidDirect').is(':checked'))?twork:0;

    const bal=tall-amtRecv-creditVal-discAmt-wcPaidDirect;
    if(bal>=0){
      $('#t4BalLabel').text('Balance to Collect / மீதி');
      $('#t4SumBalance').text(fmtM(bal));
      $('#t4ExcessDirectRow').hide();
      $('#t4ExcessModeNone').prop('checked',true);
    } else {
      $('#t4ExcessDirectRow').show();
      const t4ExMode=$('input[name=t4ExcessMode]:checked').val()||'none';
      if(t4ExMode!=='none'){
        const t4ModeLabel = t4ExMode==='gold' ? '🪙 gold-a direct kudutheachu' : '💵 cash/UPI-la direct kudutheachu';
        $('#t4BalLabel').text('🤝 Excess Paid Direct — Settled / மீதி இல்லை');
        $('#t4SumBalance').html(fmtM(Math.abs(bal))+' <small style="font-size:11px;opacity:.85;display:block">'+t4ModeLabel+' — balance ₹0.00, no Gold Credit saved</small>');
      } else {
        $('#t4BalLabel').text('Excess Amount (→ saved as Gold Credit)');
        $('#t4SumBalance').text(fmtM(Math.abs(bal)));
      }
    }
  }
  $(document).on('input','#t4ItemsTbody input, #t4ItemsTbody select, #t4GoldRate, #t4AmountReceived, #t4CustName, #t4DiscountAmt',t4Recalc);
  $(document).on('change','#t4WorkChargeMode, #t4WcGoldSource, #t4WcPaidDirect, input[name=t4ExcessMode]',t4Recalc);

  let t4Saving=false;
  $('#t4SaveBtn').on('click',function(){
    const name=$('#t4CustName').val().trim();
    if(!name){toast('❌ Customer name required','error');return}
    const rate=num('t4GoldRate');
    if(rate<=0){toast('❌ Gold rate required','error');return}
    const items=[];
    $('#t4ItemsTbody tr').each(function(){
      const id=this.id.replace('t4Item','');
      const nm=$('#t4IName'+id).val();
      const weight=num('t4IWeight'+id);
      if(!nm||weight<=0)return;
      items.push({
        name:nm,weight:weight,stone_weight:num('t4IStone'+id),
        wastage_pct:num('t4IWastPct'+id),discount_pct:num('t4IDiscPct'+id),
        work_charge:num('t4IWork'+id),note:'',
        image_url:$('#t4IImg'+id).val(),
        test_image_url:$('#t4ITestImg'+id).val()
      });
    });
    if(!items.length){toast('❌ Add at least one item (chain, kamal, etc.)','error');return}
    if(t4Saving)return;t4Saving=true;
    const $btn=$(this);setBtnLoading($btn,true);
    $('#t4Success').removeClass('show');
    $('#t4BtnDelivered').show().prop('disabled',false).text('✅ Mark as Delivered');
    $('#t4DeliveredDone').hide();

    $.post(AJAX,{
      action:'ljw_save_direct_bill',nonce:NONCE,
      custName:name,
      custPhone:$('#t4CustPhone').val(),
      custVillage:$('#t4CustVillage').val(),
      billDate:$('#t4BillDate').val(),
      goldRate:rate,
      amountReceived:num('t4AmountReceived'),
      discountAmount:num('t4DiscountAmt'),
      paymentMode:$('#t4PayMode').val(),
      paymentRefNumber:$('#t4PayRef').val(),
      paymentProofImage:$('#t4PayProof').val(),
      items:JSON.stringify(items),
      applyCreditId:num('t4ApplyCreditId'),
      applyCreditWeight:num('t4ApplyCreditWeight'),
      workChargeMode:$('#t4WorkChargeMode').val()||'cash',
      workChargeGoldSource:$('#t4WcGoldSource').val()||'old_advance',
      workChargePaidDirect:(($('#t4WorkChargeMode').val()||'cash')==='cash' && $('#t4WcPaidDirect').is(':checked'))?1:0,
      excessPaidDirect:(function(){return $('input[name=t4ExcessMode]:checked').val()!=='none'?1:0;})(),
      excessPaidDirectMode:(function(){const m=$('input[name=t4ExcessMode]:checked').val();return m!=='none'?m:'cash';})()
    },function(res){
      if(res.success){
        t4Saved=res.data;
        t4Saved._formCache={
          customer:name,
          phone:$('#t4CustPhone').val(),
          itemCount:items.length,
          rate:rate,
          received:num('t4AmountReceived')
        };
        toast('✅ New sale bill saved to database!','success');
        if(res.data.applied_credit_weight>0){
          toast('✨ '+(+res.data.applied_credit_weight).toFixed(3)+'g extra gold credit applied to this order','success');
        }
        $('#t4SuccessBillNo').text(res.data.bill_no);
        if(res.data.excess_paid_direct){
          const t4ModeTxt = res.data.excess_paid_direct_mode==='gold' ? '🪙 Gold-a' : '💵 Cash/UPI-la';
          t4Saved.success_msg='🎉 <strong>New Sale Bill</strong> ready!<br>Grand Total: <strong>'+fmtM(res.data.grand_total)+'</strong> | 🤝 Excess <strong>'+fmtM(res.data.excess_paid_direct_amount)+'</strong> ('+t4ModeTxt+') already paid direct — Balance: <strong>₹0.00</strong>';
        } else {
          const t4WcNote=res.data.work_charge_paid_direct?(' | 💵 Work Charge <strong>'+fmtM(res.data.work_charge_paid_direct_amount)+'</strong> already cash/UPI-la vaangitainga'):'';
          t4Saved.success_msg='🎉 <strong>New Sale Bill</strong> ready!<br>Grand Total: <strong>'+fmtM(res.data.grand_total)+'</strong> | '+(res.data.balance>=0?'Balance':'Excess')+': <strong>'+fmtM(Math.abs(res.data.balance))+'</strong>'+t4WcNote;
        }
        t4ShowSuccess(t4Saved);
        try{sessionStorage.setItem('ljwLastSaved_tab4',JSON.stringify(t4Saved));sessionStorage.setItem('ljwActiveTab','tab4')}catch(e){}
        setTimeout(function(){location.reload();},900);
      } else toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
    }).fail(function(){toast('❌ Network error','error')}).always(function(){
      t4Saving=false;setBtnLoading($btn,false);
    });
  });

  $('#t4BtnWA').on('click',function(){
    if(!t4Saved){toast('Save first','error');return}
    const c=t4Saved._formCache;
    if(!c.phone||c.phone.length!==10){toast('❌ Valid phone required','error');return}
    const msg=`🙏 வணக்கம் ${c.customer}!

*Lakshmanan Jewel Works*
💎 *New Sale Bill*

Bill No: ${t4Saved.bill_no}

💍 Total Items: ${c.itemCount}
💵 Gold Rate: ₹${(+c.rate).toFixed(2)}/g
💰 Amount Received: ₹${(+c.received).toFixed(2)}

*GRAND TOTAL: ₹${(+t4Saved.grand_total).toFixed(2)}*
${(+t4Saved.discount_amount||0)>0?'🏷️ Discount Given: ₹'+(+t4Saved.discount_amount).toFixed(2):''}
*${t4Saved.balance>=0?'Balance to Pay':'Excess Amount'}: ₹${Math.abs(+t4Saved.balance).toFixed(2)}*

🔍 View bill:
${t4Saved.view_url}

Thank you for choosing us! 🙏
Contact: 94863 37947`;
    window.open('https://wa.me/91'+c.phone+'?text='+encodeURIComponent(msg),'_blank');
  });

  function t4ShowSuccess(data){
    $('#t4SuccessBillNo').text(data.bill_no);
    $('#t4SuccessMsg').html(data.success_msg||'');
    $('#t4BtnPrint').attr('href',data.view_url);
    $('#t4BtnView').attr('href',data.view_url);
    $('#t4BtnTag').attr('href',data.tag_url);
    $('#t4Success').addClass('show');
  }

  let t4Delivering=false;
  $('#t4BtnDelivered').on('click',function(){
    if(!t4Saved){toast('Save first','error');return}
    if(t4Delivering)return;
    if(!confirm('இந்த ஆர்டரை Delivered ஆக மாற்றவா? / Mark this order as Delivered?'))return;
    t4Delivering=true;
    const $btn=$(this);$btn.prop('disabled',true).text('Updating...');
    $.post(AJAX,{action:'ljw_mark_delivered',nonce:NONCE,bill_id:t4Saved.bill_id},function(res){
      if(res.success){
        toast('✅ '+(res.data.msg||'Marked as Delivered'),'success');
        $('#t4DeliveredTime').text(res.data.delivered_at_display);
        $('#t4BtnDelivered').hide();
        $('#t4DeliveredDone').show();
        try{sessionStorage.removeItem('ljwLastSaved_tab4')}catch(e){}
        ljwCelebrate('Delivered! 🎊','Order successfully marked as delivered');
      } else {
        toast('❌ Error: '+(res.data?.msg||'Failed'),'error');
        $btn.prop('disabled',false).text('✅ Mark as Delivered');
      }
    }).fail(function(){
      toast('❌ Network error','error');
      $btn.prop('disabled',false).text('✅ Mark as Delivered');
    }).always(function(){t4Delivering=false});
  });

  $('#t4NewBtn').on('click',function(){
    if(!confirm('Clear form and start a new sale?'))return;
    $('#t4CustName,#t4CustPhone,#t4CustVillage,#t4AmountReceived').val('');
    $('#t4DiscountAmt').val('0');
    setVal('t4BudgetGold',0,3);
    $('#t4ItemsTbody').empty();
    $('#t4PayRef').val('');$('#t4PayProof').val('');$('#t4PayProofWrap').removeClass('show');$('#t4PayProofStatus').text('');$('#t4PayMode').val('Cash');
    $('#t4CustHistory').hide();$('#t4WaBtn').prop('disabled',true);
    ljwRenderGoldCredits('t4',[]);
    $('#t4Success').removeClass('show');
    $('#t4BillDate').val(new Date().toISOString().split('T')[0]);
    t4Saved=null;
    t4Recalc();
    try{sessionStorage.removeItem('ljwLastSaved_tab4')}catch(e){}
    $('html,body').animate({scrollTop:$('#tab4').offset().top-20},400);
  });

  $('#t1BillDate').val(new Date().toISOString().split('T')[0]);
  $('#t4BillDate').val(new Date().toISOString().split('T')[0]);

  /* =========================================================
     TAB 5: CUSTOMER FULL DETAIL SEARCH
  ========================================================= */
  function escHtml(s){return (s==null?'':String(s)).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
  const T5_STATUS = {
    received:{label:'Old Gold Received',color:'#6E7B8B'},
    advance_phase:{label:'Advance Collection',color:'#2E86AB'},
    in_progress:{label:'Making In Progress',color:'#B8860B'},
    quality_check:{label:'Quality Check',color:'#6B4C9A'},
    ready:{label:'Ready for Delivery',color:'#1F4B3F'},
    delivered:{label:'Delivered & Settled',color:'#4A0E18'}
  };
  const T5_PHASE = {old_gold:'Old Gold / Advance',final:'Final Billed',direct:'Direct Sale'};

  $('#t5Phone').on('input',function(){this.value=this.value.replace(/\D/g,'').slice(0,10)});

  function t5RenderBill(b){
    const st = T5_STATUS[b.order_status] || T5_STATUS.received;
    let rows = '';
    if (b.items && b.items.length) {
      b.items.forEach(function(it){
        rows += '<tr>'
          + '<td class="it-name">'+escHtml(it.item_name)+'</td>'
          + '<td>'+fmtW(it.item_weight)+'</td>'
          + '<td>'+fmtW(it.final_weight)+'</td>'
          + '<td>'+fmtM(it.item_total)+'</td>'
          + '</tr>';
      });
    }
    const itemsHtml = b.items && b.items.length
      ? '<table class="ljw-cp-items-table"><thead><tr><th>Item</th><th>Weight</th><th>Final Wt</th><th>Amount</th></tr></thead><tbody>'+rows+'</tbody></table>'
      : '<div class="ljw-cp-noitems">No items billed yet for this bill (still in old-gold / advance stage).</div>';

    const bal = parseFloat(b.balance_amount||0);
    const balHtml = bal > 0.004
      ? '<span>Balance: <span class="bal-due">'+fmtM(bal)+'</span></span>'
      : '<span>Balance: <span class="bal-clear">✔ Fully Paid</span></span>';

    return '<div class="ljw-cp-bill">'
      + '<div class="ljw-cp-bill-head">'
        + '<div class="cbh-left">'
          + '<span class="cbh-no">'+escHtml(b.bill_no)+'</span>'
          + '<span class="cbh-date">'+escHtml(b.bill_date||'')+'</span>'
          + '<span class="cbh-status" style="background:'+st.color+'">'+st.label+'</span>'
          + '<span class="cbh-date">'+(T5_PHASE[b.bill_phase]||b.bill_phase)+'</span>'
        + '</div>'
        + '<a class="cbh-link" href="'+b.view_url+'" target="_blank">📋 View Full Bill →</a>'
      + '</div>'
      + itemsHtml
      + '<div class="ljw-cp-bill-foot">'
        + '<span>Grand Total: <b>'+fmtM(b.grand_total)+'</b></span>'
        + '<span>Advance Paid: <b>'+fmtM(b.advance_total)+'</b></span>'
        + balHtml
      + '</div>'
    + '</div>';
  }

  function t5RenderCredit(c){
    let usageHtml = '';
    if (c.usage && c.usage.length) {
      usageHtml = '<div class="ljw-gc-usage-title">📜 Excess Amount Used In:</div>'
        + c.usage.map(function(u){
            return '<div class="ljw-gc-usage-row">'
              + '<a href="'+u.view_url+'" target="_blank">Bill '+escHtml(u.used_bill_no)+'</a>'
              + '<span class="ljw-gc-usage-date">'+fmtDT(u.used_at)+'</span>'
              + '<span class="ljw-gc-usage-wt">'+fmtW(u.weight_used)+'</span>'
            + '</div>';
          }).join('');
    } else {
      usageHtml = '<div class="ljw-gc-usage-empty">இன்னும் use பண்ணல — Available for next order</div>';
    }
    const statusBadge = c.status === 'active'
      ? '<span class="ljw-gc-badge active">Active</span>'
      : '<span class="ljw-gc-badge used">Fully Used</span>';
    return '<div class="ljw-gc-card">'
      + '<div class="ljw-gc-head">'
        + '<span>💰 Excess/Credit from Bill <a href="'+c.source_view_url+'" target="_blank">'+escHtml(c.source_bill_no)+'</a></span>'
        + statusBadge
      + '</div>'
      + '<div class="ljw-gc-meta">Created: '+fmtDT(c.created_at)+' &nbsp;|&nbsp; Total: '+fmtW(c.credit_weight)+' ('+fmtM(c.credit_value)+') &nbsp;|&nbsp; Remaining: '+fmtW(c.remaining_weight)+'</div>'
      + usageHtml
    + '</div>';
  }

  function t5RenderProfile(d){
    let billsHtml = '';
    (d.bills||[]).forEach(function(b){ billsHtml += t5RenderBill(b); });

    let creditsHtml = '';
    if (d.gold_credits && d.gold_credits.length) {
      creditsHtml = '<h3 class="ljw-cp-section-title">✨ Gold Credit / Excess Amount History</h3>'
        + '<div class="ljw-cp-credits">' + d.gold_credits.map(t5RenderCredit).join('') + '</div>';
    }

    const dueClass = d.balance_sum > 0.004 ? 'due' : 'clear';

    const html = '<div class="ljw-cp">'
      + '<div class="ljw-cp-head">'
        + '<div class="ljw-cp-id">'
          + '<div class="cp-name">👤 '+escHtml(d.customer_name)+'</div>'
          + '<div class="cp-sub">'
            + '<span>📞 '+escHtml(d.customer_phone||'—')+'</span>'
            + (d.customer_village ? '<span>📍 '+escHtml(d.customer_village)+'</span>' : '')
          + '</div>'
        + '</div>'
      + '</div>'
      + '<div class="ljw-cp-stats">'
        + '<div class="ljw-cp-stat"><div class="cs-lbl">Total Bills</div><div class="cs-val">'+d.total_bills+'</div></div>'
        + '<div class="ljw-cp-stat"><div class="cs-lbl">Total Items</div><div class="cs-val">'+d.total_items+'</div></div>'
        + '<div class="ljw-cp-stat"><div class="cs-lbl">Total Weight</div><div class="cs-val">'+fmtW(d.total_weight)+'</div></div>'
        + '<div class="ljw-cp-stat '+dueClass+'"><div class="cs-lbl">Balance Due</div><div class="cs-val">'+fmtM(d.balance_sum)+'</div></div>'
      + '</div>'
      + creditsHtml
      + '<div class="ljw-cp-bills">'+billsHtml+'</div>'
    + '</div>';

    $('#t5Results').html(html);
  }

  function t5Search(){
    const name = $('#t5Name').val().trim();
    const phone = $('#t5Phone').val().trim();
    if (!name && !phone) { toast('❌ Peru or phone number podunga','error'); return; }
    if (phone && phone.length !== 10) { toast('❌ Phone number 10 digits irukkanum','error'); return; }

    $('#t5Results').html('<div class="ljw-t5-loading">🔎 Searching...</div>');
    $.post(AJAX,{action:'ljw_customer_full_profile',nonce:NONCE,name:name,phone:phone},function(res){
      if (!res.success) { $('#t5Results').html('<div class="ljw-t5-empty">❌ '+(res.data?.msg||'Error searching')+'</div>'); return; }
      if (!res.data.found) { $('#t5Results').html('<div class="ljw-t5-empty">😕 Indha peru / phone number-ku bill edhuvum illa.</div>'); return; }
      t5RenderProfile(res.data);
    }).fail(function(){
      $('#t5Results').html('<div class="ljw-t5-empty">❌ Network error — try again</div>');
    });
  }

  $('#t5SearchBtn').on('click',t5Search);
  $('#t5Name,#t5Phone').on('keypress',function(e){ if (e.which === 13) { e.preventDefault(); t5Search(); } });

  /* ========== TAB 5: ALL CUSTOMERS LIST (button -> modal -> click row -> search) ========== */
  let T5_ALL_CUSTOMERS = null; // cached after first load

  function t5RenderCustRow(c){
    const subParts = [];
    subParts.push('📞 '+escHtml(c.customer_phone||'—'));
    if (c.customer_village) subParts.push('📍 '+escHtml(c.customer_village));
    const n = parseInt(c.bill_count||0,10);
    return '<div class="ljw-t5cust-row" data-name="'+escHtml(c.customer_name||'')+'" data-phone="'+escHtml(c.customer_phone||'')+'">'
      + '<div>'
        + '<div class="cr-name">👤 '+escHtml(c.customer_name||'—')+'</div>'
        + '<div class="cr-sub">'+subParts.join(' &nbsp;·&nbsp; ')+'</div>'
      + '</div>'
      + '<span class="cr-count">'+n+' bill'+(n===1?'':'s')+'</span>'
    + '</div>';
  }

  function t5RenderCustList(list){
    if (!list || !list.length) { $('#t5CustListWrap').html('<div class="ljw-t5-empty">😕 Customer edhuvum illa.</div>'); return; }
    let html = '';
    list.forEach(function(c){ html += t5RenderCustRow(c); });
    $('#t5CustListWrap').html(html);
  }

  function t5LoadAllCustomers(){
    $('#t5CustListWrap').html('<div class="ljw-t5-loading">🔎 Loading customers...</div>');
    $.post(AJAX,{action:'ljw_get_all_customers',nonce:NONCE},function(res){
      if (!res.success) { $('#t5CustListWrap').html('<div class="ljw-t5-empty">❌ '+(res.data?.msg||'Load failed')+'</div>'); return; }
      T5_ALL_CUSTOMERS = res.data.customers || [];
      t5RenderCustList(T5_ALL_CUSTOMERS);
    }).fail(function(){
      $('#t5CustListWrap').html('<div class="ljw-t5-empty">❌ Network error — try again</div>');
    });
  }

  $('#t5AllCustBtn').on('click',function(){
    $('#t5CustFilter').val('');
    $('#ljwT5CustModal').addClass('show');
    t5LoadAllCustomers();
  });
  $('#ljwT5CustClose').on('click',function(){ $('#ljwT5CustModal').removeClass('show'); });
  $('#ljwT5CustModal').on('click',function(e){ if (e.target === this) $(this).removeClass('show'); });

  $('#t5CustFilter').on('input',function(){
    const q = $(this).val().trim().toLowerCase();
    if (!T5_ALL_CUSTOMERS) return;
    if (!q) { t5RenderCustList(T5_ALL_CUSTOMERS); return; }
    const filtered = T5_ALL_CUSTOMERS.filter(function(c){
      return (c.customer_name||'').toLowerCase().indexOf(q) !== -1
        || (c.customer_phone||'').toLowerCase().indexOf(q) !== -1
        || (c.customer_village||'').toLowerCase().indexOf(q) !== -1;
    });
    t5RenderCustList(filtered);
  });

  $(document).on('click','.ljw-t5cust-row',function(){
    const name = $(this).data('name');
    const phone = $(this).data('phone');
    $('#t5Name').val(name);
    $('#t5Phone').val(phone);
    $('#ljwT5CustModal').removeClass('show');
    t5Search();
  });
});
</script>
    <?php
    return ob_get_clean();
}

/* =========================================================
   ADMIN MENU
========================================================= */
add_action('admin_menu', function () {
    add_menu_page('LJW Bills','LJW Bills','manage_options','ljw-bills','ljw_admin_page','dashicons-clipboard',30);
});
add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_ljw-bills') return;
    wp_enqueue_script('ljw-html5-qrcode','https://unpkg.com/html5-qrcode',[],LJW_VER,true);
});

function ljw_export_bills_csv() {
    if (!current_user_can('manage_options')) wp_die('Not allowed');
    global $wpdb;
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}ljw_bills ORDER BY created_at DESC");
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=ljw-bills-'.date('Ymd-His').'.csv');
    $out = fopen('php://output','w');
    fputcsv($out, ['Bill No','Phase','Date','Customer','Phone','Village','Old Wt','Purity%','Net 916','Grand Total','Advance','Discount','Balance','Status','Delivered At']);
    foreach ($rows as $b) {
        fputcsv($out, [$b->bill_no,$b->bill_phase,$b->bill_date,$b->customer_name,$b->customer_phone,$b->customer_village,$b->old_weight,$b->old_purity,$b->net_916,$b->grand_total,$b->advance_total,($b->discount_amount ?? 0),$b->balance_amount,$b->order_status,$b->delivered_at]);
    }
    fclose($out);
}

function ljw_admin_page() {
    if (!current_user_can('manage_options')) wp_die('Not allowed');
    global $wpdb;
    $bills_tbl = $wpdb->prefix.'ljw_bills';
    $adv_tbl   = $wpdb->prefix.'ljw_advances';

    if (isset($_GET['ljw_export']) && $_GET['ljw_export']==='1') {
        check_admin_referer('ljw_export_bills'); ljw_export_bills_csv(); exit;
    }
    if (isset($_GET['ljw_delete'])) {
        $del_id = intval($_GET['ljw_delete']);
        check_admin_referer('ljw_delete_bill_'.$del_id);
        $wpdb->delete($bills_tbl,['id'=>$del_id],['%d']);
        $wpdb->delete($adv_tbl,['bill_id'=>$del_id],['%d']);
        $wpdb->delete($wpdb->prefix.'ljw_bill_items',['bill_id'=>$del_id],['%d']);
        echo '<div class="notice notice-success is-dismissible"><p>Bill deleted.</p></div>';
    }

    $total_bills = (int)$wpdb->get_var("SELECT COUNT(*) FROM $bills_tbl");
    $total_revenue = (float)$wpdb->get_var("SELECT COALESCE(SUM(grand_total),0) FROM $bills_tbl WHERE bill_phase='final'");
    $total_pending = (float)$wpdb->get_var("SELECT COALESCE(SUM(balance_amount),0) FROM $bills_tbl WHERE balance_amount>0");
    $today_count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $bills_tbl WHERE bill_date=%s",current_time('Y-m-d')));
    $open_orders = (int)$wpdb->get_var("SELECT COUNT(*) FROM $bills_tbl WHERE order_status NOT IN ('delivered','settled')");

    $search = isset($_GET['ljw_search']) ? sanitize_text_field($_GET['ljw_search']) : '';
    $date_from = isset($_GET['ljw_from']) ? sanitize_text_field($_GET['ljw_from']) : '';
    $date_to = isset($_GET['ljw_to']) ? sanitize_text_field($_GET['ljw_to']) : '';
    $phase_f = isset($_GET['ljw_phase']) ? sanitize_text_field($_GET['ljw_phase']) : '';

    $where=[];$params=[];
    if ($search!=='') {$like='%'.$wpdb->esc_like($search).'%';$where[]='(customer_name LIKE %s OR customer_phone LIKE %s OR bill_no LIKE %s)';$params[]=$like;$params[]=$like;$params[]=$like;}
    if ($date_from!=='') {$where[]='bill_date >= %s';$params[]=$date_from;}
    if ($date_to!=='') {$where[]='bill_date <= %s';$params[]=$date_to;}
    if ($phase_f!=='') {$where[]='bill_phase = %s';$params[]=$phase_f;}
    $where_sql = $where ? 'WHERE '.implode(' AND ',$where) : '';
    $sql = "SELECT * FROM $bills_tbl $where_sql ORDER BY created_at DESC LIMIT 200";
    $rows = $params ? $wpdb->get_results($wpdb->prepare($sql,$params)) : $wpdb->get_results($sql);
    $export_url = wp_nonce_url(admin_url('admin.php?page=ljw-bills&ljw_export=1'),'ljw_export_bills');
    $statuses = ljw_order_statuses();
    $admin_nonce = wp_create_nonce('ljw_admin_nonce');
    ?>
<div class="wrap">
  <h1>Lakshmanan Jewel Works - Bill Management <span style="font-size:14px;color:#666">v<?php echo LJW_VER; ?></span></h1>
  <p>Use shortcode <code>[ljw_billing]</code> on any page.</p>

  <div style="display:flex;gap:14px;flex-wrap:wrap;margin:18px 0">
    <div style="flex:1;min-width:150px;background:#4A0E18;color:#F8F1DE;border-radius:10px;padding:16px 18px">
      <div style="font-size:11px;opacity:.8;text-transform:uppercase">Total Bills</div>
      <div style="font-size:26px;font-weight:700;color:#E4C567"><?php echo $total_bills; ?></div>
    </div>
    <div style="flex:1;min-width:150px;background:#1F4B3F;color:#F8F1DE;border-radius:10px;padding:16px 18px">
      <div style="font-size:11px;opacity:.8;text-transform:uppercase">Revenue</div>
      <div style="font-size:26px;font-weight:700;color:#E4C567"><?php echo ljw_money($total_revenue); ?></div>
    </div>
    <div style="flex:1;min-width:150px;background:#B23A2E;color:#fff;border-radius:10px;padding:16px 18px">
      <div style="font-size:11px;opacity:.8;text-transform:uppercase">Pending</div>
      <div style="font-size:26px;font-weight:700"><?php echo ljw_money($total_pending); ?></div>
    </div>
    <div style="flex:1;min-width:150px;background:#B8860B;color:#fff;border-radius:10px;padding:16px 18px">
      <div style="font-size:11px;opacity:.8;text-transform:uppercase">Open Orders</div>
      <div style="font-size:26px;font-weight:700"><?php echo $open_orders; ?></div>
    </div>
    <div style="flex:1;min-width:150px;background:#2E86AB;color:#fff;border-radius:10px;padding:16px 18px">
      <div style="font-size:11px;opacity:.8;text-transform:uppercase">Today</div>
      <div style="font-size:26px;font-weight:700"><?php echo $today_count; ?></div>
    </div>
  </div>

  <div style="margin-bottom:14px">
    <button type="button" id="ljwOpenScanner" class="button button-primary" style="background:#6E1423;border-color:#4A0E18">📷 Scan Order QR</button>
  </div>

  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px;background:#fff;padding:14px;border:1px solid #dcdcde;border-radius:8px">
    <input type="hidden" name="page" value="ljw-bills">
    <div><label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Search</label><input type="text" name="ljw_search" value="<?php echo esc_attr($search); ?>" placeholder="Name/Phone/Bill" style="min-width:200px"></div>
    <div><label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">From</label><input type="date" name="ljw_from" value="<?php echo esc_attr($date_from); ?>"></div>
    <div><label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">To</label><input type="date" name="ljw_to" value="<?php echo esc_attr($date_to); ?>"></div>
    <div><label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Phase</label><select name="ljw_phase"><option value="">All</option><option value="old_gold" <?php selected($phase_f,'old_gold'); ?>>Old Gold</option><option value="final" <?php selected($phase_f,'final'); ?>>Final</option><option value="direct" <?php selected($phase_f,'direct'); ?>>New Sale (Direct)</option></select></div>
    <div><button type="submit" class="button button-primary">Filter</button> <a href="<?php echo esc_url(admin_url('admin.php?page=ljw-bills')); ?>" class="button">Reset</a> <a href="<?php echo esc_url($export_url); ?>" class="button">⬇ CSV</a></div>
  </form>

  <table class="widefat striped">
    <thead><tr><th>Bill No</th><th>Phase</th><th>Date</th><th>Customer</th><th>Phone</th><th>Old Gold</th><th>Status</th><th>Total</th><th>Balance</th><th>Actions</th></tr></thead>
    <tbody>
      <?php if ($rows) : foreach ($rows as $b) :
        $del_url = wp_nonce_url(admin_url('admin.php?page=ljw-bills&ljw_delete='.(int)$b->id),'ljw_delete_bill_'.(int)$b->id);
        $cur_st = $b->order_status ?: 'received';
      ?>
        <tr>
          <td><strong><?php echo esc_html($b->bill_no); ?></strong></td>
          <td><span style="padding:2px 8px;border-radius:12px;font-size:10px;font-weight:600;color:#fff;background:<?php echo $b->bill_phase==='final'?'#1F4B3F':($b->bill_phase==='direct'?'#B8860B':'#6E7B8B'); ?>"><?php echo $b->bill_phase==='final'?'📋 Final':($b->bill_phase==='direct'?'💎 New Sale':'📥 Receipt'); ?></span></td>
          <td><?php echo esc_html($b->bill_date); ?></td>
          <td><?php echo esc_html($b->customer_name); ?></td>
          <td><?php echo esc_html($b->customer_phone); ?></td>
          <td><?php echo $b->bill_phase==='direct' ? '—' : ljw_weight($b->old_weight); ?></td>
          <td>
            <select class="ljw-status-select" data-bill-id="<?php echo (int)$b->id; ?>" style="border-left:4px solid <?php echo esc_attr($statuses[$cur_st]['color'] ?? '#999'); ?>">
              <?php foreach ($statuses as $sk=>$sm) : ?>
                <option value="<?php echo esc_attr($sk); ?>" <?php selected($cur_st,$sk); ?>><?php echo esc_html($sm['icon'].' '.$sm['label']); ?></option>
              <?php endforeach; ?>
            </select>
            <span class="ljw-status-saved" style="display:none;color:#1F4B3F;font-size:11px">✓</span>
            <?php if ($b->delivered_at) : ?>
              <div style="font-size:10px;color:#1F4B3F;margin-top:3px">🎉 Delivered: <?php echo esc_html(date_i18n('d M Y, h:i A', strtotime($b->delivered_at))); ?></div>
            <?php endif; ?>
          </td>
          <td><?php echo in_array($b->bill_phase, ['final','direct'], true) ? ljw_money($b->grand_total) : '—'; ?></td>
          <td<?php if ((float)$b->balance_amount>0) echo ' style="color:#B23A2E;font-weight:700"'; ?>><?php echo ljw_money($b->balance_amount); ?></td>
          <td>
            <a href="<?php echo esc_url(ljw_bill_url((int)$b->id)); ?>" target="_blank" class="button button-small">📋</a>
            <a href="<?php echo esc_url(ljw_bill_url((int)$b->id,'receipt')); ?>" target="_blank" class="button button-small">📥</a>
            <a href="<?php echo esc_url(ljw_bill_url((int)$b->id,'tag')); ?>" target="_blank" class="button button-small">🏷️</a>
            <a href="<?php echo esc_url($del_url); ?>" class="button button-small" onclick="return confirm('Delete permanently?')" style="color:#B23A2E">🗑</a>
          </td>
        </tr>
      <?php endforeach; else : ?>
        <tr><td colspan="10">No bills found.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<div id="ljwScannerModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:100000;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:12px;padding:20px;width:360px;max-width:92vw">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px"><strong>📷 Scan Order QR</strong><button type="button" id="ljwCloseScanner" class="button">✕</button></div>
    <div id="ljwQrReader" style="width:100%"></div>
    <div id="ljwScanResult" style="margin-top:12px"></div>
  </div>
</div>

<script>
jQuery(function($){
  const ADMIN_NONCE=<?php echo wp_json_encode($admin_nonce); ?>;
  const STATUS_LABELS=<?php echo wp_json_encode($statuses); ?>;

  $(document).on('change','.ljw-status-select',function(){
    const $sel=$(this),billId=$sel.data('bill-id'),status=$sel.val(),$saved=$sel.siblings('.ljw-status-saved');
    $.post(ajaxurl,{action:'ljw_update_order_status',nonce:ADMIN_NONCE,bill_id:billId,status:status},function(res){
      if(res.success){$sel.css('border-left-color',STATUS_LABELS[status]?.color||'#999');$saved.stop(true,true).show().delay(1500).fadeOut(400)}
      else alert('Error: '+(res.data?.msg||'Failed'));
    });
  });

  let qrScanner=null;
  function stopScanner(){if(qrScanner){qrScanner.stop().then(()=>qrScanner.clear()).catch(()=>{});qrScanner=null}}

  $('#ljwOpenScanner').on('click',function(){
    $('#ljwScannerModal').css('display','flex');$('#ljwScanResult').empty();
    if(typeof Html5Qrcode==='undefined'){$('#ljwScanResult').html('<p style="color:#B23A2E">QR library not loaded.</p>');return}
    qrScanner=new Html5Qrcode('ljwQrReader');
    qrScanner.start({facingMode:'environment'},{fps:10,qrbox:220},function(text){stopScanner();handleScannedUrl(text)},function(){}).catch(function(err){$('#ljwScanResult').html('<p style="color:#B23A2E">Camera error: '+err+'</p>')});
  });
  $('#ljwCloseScanner').on('click',function(){stopScanner();$('#ljwScannerModal').hide()});

  function handleScannedUrl(text){
    let billId=null;
    try{const u=new URL(text);billId=u.searchParams.get('ljw_bill')}catch(e){const m=text.match(/ljw_bill=(\d+)/);if(m)billId=m[1]}
    if(!billId){$('#ljwScanResult').html('<p style="color:#B23A2E">Not a valid order QR.</p>');return}
    $.post(ajaxurl,{action:'ljw_lookup_bill_by_id',nonce:ADMIN_NONCE,bill_id:billId},function(res){
      if(!res.success){$('#ljwScanResult').html('<p style="color:#B23A2E">'+(res.data?.msg||'Not found')+'</p>');return}
      const b=res.data.bill;
      let opts='';Object.keys(STATUS_LABELS).forEach(k=>{opts+='<option value="'+k+'" '+(k===b.order_status?'selected':'')+'>'+STATUS_LABELS[k].icon+' '+STATUS_LABELS[k].label+'</option>'});
      $('#ljwScanResult').html('<div style="background:#fbf3d9;border:1px solid #e4c567;border-radius:8px;padding:12px"><div style="font-weight:700">'+b.bill_no+' — '+b.customer_name+'</div><div style="font-size:12px;color:#555;margin-bottom:8px">Phase: '+(b.bill_phase||'old_gold')+'</div><select id="ljwScanSel" style="width:100%;margin-bottom:8px">'+opts+'</select><button type="button" id="ljwScanUpd" class="button button-primary" style="width:100%">Update Status</button></div>');
      $('#ljwScanUpd').on('click',function(){
        $.post(ajaxurl,{action:'ljw_update_order_status',nonce:ADMIN_NONCE,bill_id:billId,status:$('#ljwScanSel').val()},function(r){
          if(r.success) $('#ljwScanResult').append('<p style="color:#1F4B3F;font-weight:600">✓ '+r.data.msg+'</p>');
          else $('#ljwScanResult').append('<p style="color:#B23A2E">'+(r.data?.msg||'Failed')+'</p>');
        });
      });
    });
  }
});
</script>
    <?php
}