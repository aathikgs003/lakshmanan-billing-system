import Bill from '../models/Bill.js';
import BillItem from '../models/BillItem.js';
import Advance from '../models/Advance.js';
import GoldCredit from '../models/GoldCredit.js';
import GoldCreditUsage from '../models/GoldCreditUsage.js';
import { getActiveGoldCredits } from '../services/goldCreditService.js';

export async function lookupCustomer(req, res) {
  try {
    const phone = String(req.query.phone || req.body?.phone || '').trim();
    if (phone.length !== 10) {
      return res.status(400).json({ success: false, msg: 'Invalid phone' });
    }

    const [totalVisits, goldCredits] = await Promise.all([
      Bill.countDocuments({ customerPhone: phone }),
      getActiveGoldCredits(phone),
    ]);

    if (totalVisits === 0) {
      return res.json({ success: true, found: false, gold_credits: goldCredits });
    }

    const [pendingAgg, recent] = await Promise.all([
      Bill.aggregate([
        { $match: { customerPhone: phone, balanceAmount: { $gt: 0 } } },
        { $group: { _id: null, total: { $sum: '$balanceAmount' } } },
      ]),
      Bill.find({ customerPhone: phone })
        .sort({ createdAt: -1 })
        .limit(5)
        .select('billNo billPhase billDate customerName customerVillage grandTotal balanceAmount orderStatus'),
    ]);

    return res.json({
      success: true,
      found: true,
      total_visits: totalVisits,
      pending_total: pendingAgg[0]?.total || 0,
      recent,
      gold_credits: goldCredits,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function getCustomerFullProfile(req, res) {
  try {
    const phone = String(req.query.phone || req.body?.phone || '').trim();
    const name = String(req.query.name || req.body?.name || '').trim();

    if (!phone && !name) {
      return res.status(400).json({ success: false, msg: 'Customer name or phone number required' });
    }

    const filter = {};
    if (phone) filter.customerPhone = phone;
    if (name) filter.customerName = new RegExp(name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i');

    const bills = await Bill.find(filter).sort({ createdAt: -1 });
    if (bills.length === 0) {
      return res.json({ success: true, found: false });
    }

    const billIds = bills.map((b) => b._id);
    const [allItems, allAdvances] = await Promise.all([
      BillItem.find({ billId: { $in: billIds } }).sort({ createdAt: 1 }),
      Advance.find({ billId: { $in: billIds } }).sort({ createdAt: 1 }),
    ]);

    const itemsByBill = new Map();
    for (const it of allItems) {
      const k = it.billId.toString();
      if (!itemsByBill.has(k)) itemsByBill.set(k, []);
      itemsByBill.get(k).push(it);
    }

    const advByBill = new Map();
    for (const a of allAdvances) {
      const k = a.billId.toString();
      if (!advByBill.has(k)) advByBill.set(k, []);
      advByBill.get(k).push(a);
    }

    let grandSum = 0;
    let advanceSum = 0;
    let balanceSum = 0;
    let itemCount = 0;
    let weightSum = 0;

    const outBills = bills.map((b) => {
      const bItems = itemsByBill.get(b._id.toString()) || [];
      const bAdvs = advByBill.get(b._id.toString()) || [];
      grandSum += Number(b.grandTotal) || 0;
      advanceSum += Number(b.advanceTotal) || 0;
      balanceSum += Number(b.balanceAmount) || 0;
      itemCount += bItems.length;
      for (const it of bItems) weightSum += Number(it.finalWeight) || 0;

      return {
        id: b._id.toString(),
        bill_no: b.billNo,
        bill_phase: b.billPhase,
        bill_date: b.billDate,
        final_bill_date: b.finalBillDate,
        order_status: b.orderStatus,
        customer_village: b.customerVillage,
        old_weight: b.oldWeight,
        net_916: b.net916,
        items_total_final_weight: b.itemsTotalFinalWeight,
        grand_total: b.grandTotal,
        advance_total: b.advanceTotal,
        balance_amount: b.balanceAmount,
        items: bItems,
        advances: bAdvs,
      };
    });

    const custPhoneForCredits = bills[0].customerPhone;
    const outCredits = [];
    if (custPhoneForCredits) {
      const credits = await GoldCredit.find({ customerPhone: custPhoneForCredits }).sort({ createdAt: -1 });
      const creditIds = credits.map((c) => c._id);
      const usages = await GoldCreditUsage.find({ creditId: { $in: creditIds } }).sort({ createdAt: 1 });
      const usageByCredit = new Map();
      for (const u of usages) {
        const k = u.creditId.toString();
        if (!usageByCredit.has(k)) usageByCredit.set(k, []);
        usageByCredit.get(k).push({
          used_bill_id: u.usedBillId.toString(),
          used_bill_no: u.usedBillNo,
          weight_used: Number(u.weightUsed),
          used_at: u.createdAt,
        });
      }
      for (const c of credits) {
        outCredits.push({
          id: c._id.toString(),
          source_bill_id: c.sourceBillId.toString(),
          source_bill_no: c.sourceBillNo,
          credit_weight: Number(c.creditWeight),
          credit_value: Number(c.creditValue),
          used_weight: Number(c.usedWeight),
          returned_weight: Number(c.returnedWeight),
          remaining_weight: Number(c.remainingWeight),
          status: c.status,
          created_at: c.createdAt,
          usage: usageByCredit.get(c._id.toString()) || [],
        });
      }
    }

    return res.json({
      success: true,
      found: true,
      customer_name: bills[0].customerName,
      customer_phone: bills[0].customerPhone,
      customer_village: bills[0].customerVillage,
      total_bills: bills.length,
      total_items: itemCount,
      total_weight: weightSum,
      grand_total_sum: grandSum,
      advance_sum: advanceSum,
      balance_sum: balanceSum,
      bills: outBills,
      gold_credits: outCredits,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function getAllCustomers(_req, res) {
  try {
    const customers = await Bill.aggregate([
      { $match: { customerPhone: { $ne: '' } } },
      { $sort: { createdAt: -1 } },
      {
        $group: {
          _id: '$customerPhone',
          customer_phone: { $first: '$customerPhone' },
          customer_name: { $first: '$customerName' },
          customer_village: { $first: '$customerVillage' },
          bill_count: { $sum: 1 },
          last_bill_at: { $first: '$createdAt' },
        },
      },
      { $sort: { customer_name: 1 } },
    ]);

    return res.json({ success: true, customers });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
