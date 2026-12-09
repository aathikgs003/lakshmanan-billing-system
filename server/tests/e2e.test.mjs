import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import dotenv from 'dotenv';
import mongoose from 'mongoose';

dotenv.config({ path: new URL('../.env', import.meta.url) });

import app from '../src/app.js';
import { connectDB } from '../src/config/db.js';
import { ensureDefaultAdmin } from '../src/seed.js';
import Bill from '../src/models/Bill.js';
import Advance from '../src/models/Advance.js';
import BillItem from '../src/models/BillItem.js';
import BalancePayment from '../src/models/BalancePayment.js';
import GoldCredit from '../src/models/GoldCredit.js';
import GoldCreditUsage from '../src/models/GoldCreditUsage.js';
import GoldCreditReturn from '../src/models/GoldCreditReturn.js';
import Rate from '../src/models/Rate.js';
import ItemMaster from '../src/models/ItemMaster.js';

let server;
let baseUrl;
let staffToken;
const testPhone = '9998887776';
const createdBillIds = [];

async function apiReq(method, path, body = null, token = null) {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers.Authorization = `Bearer ${token}`;
  const res = await fetch(`${baseUrl}${path}`, {
    method,
    headers,
    body: body ? JSON.stringify(body) : undefined,
  });
  const text = await res.text();
  let data = text;
  try {
    data = JSON.parse(text);
  } catch {
    // plain text (e.g. CSV)
  }
  return { status: res.status, data };
}

test.before(async () => {
  await connectDB();
  await ensureDefaultAdmin();
  server = http.createServer(app);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const addr = server.address();
  baseUrl = `http://127.0.0.1:${addr.port}/api`;
});

test.after(async () => {
  // Clean up test data
  if (createdBillIds.length > 0) {
    await Bill.deleteMany({ _id: { $in: createdBillIds } });
    await Advance.deleteMany({ billId: { $in: createdBillIds } });
    await BillItem.deleteMany({ billId: { $in: createdBillIds } });
    await BalancePayment.deleteMany({ billId: { $in: createdBillIds } });
    const credits = await GoldCredit.find({ sourceBillId: { $in: createdBillIds } });
    const creditIds = credits.map((c) => c._id);
    await GoldCreditUsage.deleteMany({ creditId: { $in: creditIds } });
    await GoldCreditReturn.deleteMany({ creditId: { $in: creditIds } });
    await GoldCredit.deleteMany({ _id: { $in: creditIds } });
  }
  await ItemMaster.deleteMany({ itemName: 'E2E Test Chain' });
  await Rate.deleteMany({ area: 'E2E-Test' });

  if (server) await new Promise((resolve) => server.close(resolve));
  await mongoose.disconnect();
});

test('1. Health & Staff Authentication', async () => {
  const h = await apiReq('GET', '/health');
  assert.equal(h.status, 200);
  assert.equal(h.data.success, true);

  const badLogin = await apiReq('POST', '/auth/login', { username: 'admin', password: 'wrong' });
  assert.equal(badLogin.status, 401);

  const unauthAdmin = await apiReq('GET', '/admin/dashboard');
  assert.equal(unauthAdmin.status, 401);

  const login = await apiReq('POST', '/auth/login', {
    username: process.env.ADMIN_USERNAME || 'admin',
    password: process.env.ADMIN_PASSWORD || 'admin123',
  });
  assert.equal(login.status, 200);
  assert.ok(login.data.token);
  staffToken = login.data.token;

  const me = await apiReq('GET', '/auth/me', null, staffToken);
  assert.equal(me.status, 200);
  assert.equal(me.data.user.role, 'admin');
});

test('2. Rates, Poster Settings & Item Master', async () => {
  const r1 = await apiReq('POST', '/rates', { metal: 'gold', rate: 7500, area: 'E2E-Test' });
  assert.equal(r1.status, 200);
  const r2 = await apiReq('POST', '/rates', { metal: 'silver', rate: 95, area: 'E2E-Test' });
  assert.equal(r2.status, 200);

  const rates = await apiReq('GET', '/rates');
  assert.equal(rates.status, 200);
  assert.equal(rates.data.gold.rate, 7500);
  assert.equal(rates.data.silver.rate, 95);

  const ps = await apiReq('GET', '/poster/settings');
  assert.equal(ps.status, 200);
  assert.ok(ps.data.shop_name_en);

  const imSave = await apiReq('POST', '/item-master', {
    item_name: 'E2E Test Chain',
    item_image: '/uploads/ljw-orders/test.png',
  });
  assert.equal(imSave.status, 200);
  const imId = imSave.data.id;

  const imList = await apiReq('GET', '/item-master');
  assert.ok(imList.data.items.some((i) => i.id === imId));

  const imDel = await apiReq('DELETE', `/item-master/${imId}`, null, staffToken);
  assert.equal(imDel.status, 200);
});

test('3. Old Gold Receipt -> Advances -> Final Billing -> Delivery -> Balance Payments', async () => {
  // Phase 1: New Bill
  const nb = await apiReq('POST', '/bills/new', {
    custName: 'E2E Customer One',
    custPhone: testPhone,
    custVillage: 'Avudayanoor',
    oldWeight: 10,
    oldPurity: 91.6,
    stoneWeight: 0.5,
    advances: [{ date: '2026-12-09', amount: 15000, rate: 7500, payment_mode: 'Cash' }],
  });
  assert.equal(nb.status, 200);
  const billId = nb.data.bill_id;
  createdBillIds.push(billId);

  let billRes = await apiReq('GET', `/bills/${billId}`);
  assert.equal(billRes.status, 200);
  assert.ok(Math.abs(billRes.data.bill.pureWeight - 9.16) < 0.001);
  assert.ok(Math.abs(billRes.data.bill.weight916 - 10) < 0.001);
  assert.ok(Math.abs(billRes.data.bill.net916 - 9.5) < 0.001);
  assert.equal(billRes.data.bill.advanceTotal, 15000);
  assert.ok(Math.abs(billRes.data.bill.advanceGoldWeight - 2) < 0.001);
  assert.equal(billRes.data.bill.orderStatus, 'advance_phase');

  // Phase 2: Add, Update, Delete Advance
  const addAdv = await apiReq('POST', '/advances', {
    bill_id: billId,
    advAmount: 7500,
    advRate: 7500,
    paymentMode: 'UPI',
  });
  assert.equal(addAdv.status, 200);
  assert.equal(addAdv.data.adv_total, 22500);
  const adv2Id = addAdv.data.adv_id;

  const updAdv = await apiReq('PUT', `/advances/${adv2Id}`, {
    advAmount: 11250,
    advRate: 7500,
    paymentMode: 'UPI',
  });
  assert.equal(updAdv.status, 200);
  assert.equal(updAdv.data.adv_total, 26250);

  const delAdv = await apiReq('DELETE', `/advances/${adv2Id}`);
  assert.equal(delAdv.status, 200);
  assert.equal(delAdv.data.adv_total, 15000);

  // Phase 3: Final Billing (Cash Mode)
  const fin = await apiReq('POST', `/bills/${billId}/final`, {
    goldRateFinal: 8000,
    workChargeMode: 'cash',
    discountAmount: 1000,
    items: [
      {
        name: 'Necklace',
        weight: 15,
        stone_weight: 1,
        wastage_pct: 10,
        discount_pct: 0,
        work_charge: 5000,
      },
    ],
  });
  assert.equal(fin.status, 200);
  assert.ok(Math.abs(fin.data.grand_total - 128200) < 0.01);
  assert.ok(Math.abs(fin.data.balance - 35200) < 0.01);

  // Mark Delivered (balance pending -> 'delivered')
  const deliv = await apiReq('POST', `/bills/${billId}/deliver`, null, staffToken);
  assert.equal(deliv.status, 200);
  assert.equal(deliv.data.order_status, 'delivered');

  // Partial Balance Payment (20000 + 200 discount = 20200 reduction -> 15000 left)
  const bp1 = await apiReq(
    'POST',
    '/balance-payments',
    { bill_id: billId, amount: 20000, discountAmount: 200, paymentMode: 'Cash' },
    staffToken
  );
  assert.equal(bp1.status, 200);
  assert.ok(Math.abs(bp1.data.new_balance - 15000) < 0.01);
  assert.equal(bp1.data.settled, false);

  // Final Balance Payment (15000 -> 0 -> 'settled')
  const bp2 = await apiReq(
    'POST',
    '/balance-payments',
    { bill_id: billId, amount: 15000, paymentMode: 'UPI' },
    staffToken
  );
  assert.equal(bp2.status, 200);
  assert.ok(Math.abs(bp2.data.new_balance) < 0.01);
  assert.equal(bp2.data.settled, true);

  // Delete 2nd Balance Payment -> reverts to 'delivered' with 15000 balance
  const bpDel = await apiReq('DELETE', `/balance-payments/${bp2.data.payment_id}`, null, staffToken);
  assert.equal(bpDel.status, 200);

  billRes = await apiReq('GET', `/bills/${billId}`);
  assert.equal(billRes.data.bill.orderStatus, 'delivered');
  assert.ok(Math.abs(billRes.data.bill.balanceAmount - 15000) < 0.01);
});

test('4. Gold Credit Creation, Direct Sale Application & Credit Return', async () => {
  // Bill with 20g old gold
  const nb = await apiReq('POST', '/bills/new', {
    custName: 'E2E Credit Customer',
    custPhone: testPhone,
    oldWeight: 20,
    oldPurity: 91.6,
    stoneWeight: 0,
  });
  assert.equal(nb.status, 200);
  const srcBillId = nb.data.bill_id;
  createdBillIds.push(srcBillId);

  // Finalize with 10g item + 10% wastage (11g = 88000) + 8000 work charge in gold mode (1g from old_advance)
  const fin = await apiReq('POST', `/bills/${srcBillId}/final`, {
    goldRateFinal: 8000,
    workChargeMode: 'gold',
    workChargeGoldSource: 'old_advance',
    items: [{ name: 'Bangle', weight: 10, stone_weight: 0, wastage_pct: 10, discount_pct: 0, work_charge: 8000 }],
  });
  assert.equal(fin.status, 200);
  assert.ok(Math.abs(fin.data.balance - -64000) < 0.01);
  assert.ok(Math.abs(fin.data.excess_gold_saved - 8.0) < 0.001);

  // Customer lookup should show active 8.000g credit
  const lookup = await apiReq('GET', `/customers/lookup?phone=${testPhone}`);
  assert.equal(lookup.status, 200);
  assert.equal(lookup.data.found, true);
  assert.ok(lookup.data.gold_credits.length >= 1);
  const credit = lookup.data.gold_credits.find((c) => c.sourceBillId === srcBillId);
  assert.ok(credit);
  assert.ok(Math.abs(credit.remainingWeight - 8.0) < 0.001);

  // Direct sale applying 3.000g of credit + item_gold work charge
  const direct = await apiReq('POST', '/bills/direct', {
    custName: 'E2E Credit Customer',
    custPhone: testPhone,
    goldRate: 8000,
    amountReceived: 12000,
    workChargeMode: 'gold',
    workChargeGoldSource: 'item_gold',
    applyCreditId: credit.id,
    applyCreditWeight: 3.0,
    items: [{ name: 'Ring', weight: 5, stone_weight: 0, wastage_pct: 0, discount_pct: 0, work_charge: 4000 }],
  });
  assert.equal(direct.status, 200);
  createdBillIds.push(direct.data.bill_id);
  assert.ok(Math.abs(direct.data.grand_total - 36000) < 0.01);
  assert.ok(Math.abs(direct.data.balance) < 0.01);

  // Return 2.000g of remaining 5.000g credit
  const ret = await apiReq(
    'POST',
    `/gold-credits/${credit.id}/return`,
    { weight: 2.0, mode: 'cash', note: 'E2E return' },
    staffToken
  );
  assert.equal(ret.status, 200);
  assert.ok(Math.abs(ret.data.remaining_weight - 3.0) < 0.001);
  assert.ok(Math.abs(ret.data.amount_returned - 16000) < 0.01);
});

test('5. Customer Profile, Gold Credits History, Admin Dashboard & CSV Export', async () => {
  const prof = await apiReq('GET', `/customers/profile?phone=${testPhone}`);
  assert.equal(prof.status, 200);
  assert.equal(prof.data.found, true);
  assert.ok(prof.data.total_bills >= 3);

  const allCust = await apiReq('GET', '/customers');
  assert.equal(allCust.status, 200);
  assert.ok(allCust.data.customers.some((c) => c.customer_phone === testPhone));

  const gcHist = await apiReq('GET', `/gold-credits?phone=${testPhone}`);
  assert.equal(gcHist.status, 200);
  assert.ok(gcHist.data.customers.length >= 1);

  const dash = await apiReq('GET', '/admin/dashboard', null, staffToken);
  assert.equal(dash.status, 200);
  assert.ok(dash.data.kpis.totalBills >= 3);

  const csv = await apiReq('GET', '/admin/export-csv', null, staffToken);
  assert.equal(csv.status, 200);
  assert.ok(typeof csv.data === 'string' && csv.data.includes('Bill No,Phase,Date'));
});
