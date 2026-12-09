import Bill from '../models/Bill.js';
import GoldCredit from '../models/GoldCredit.js';
import GoldCreditUsage from '../models/GoldCreditUsage.js';
import { returnGoldCredit } from '../services/goldCreditService.js';

export async function getGoldCreditsHistory(req, res) {
  try {
    const phoneFilter = String(req.query.phone || '').replace(/[^0-9]/g, '');

    const creditFilter = phoneFilter ? { customerPhone: phoneFilter } : {};
    const credits = await GoldCredit.find(creditFilter).sort({ createdAt: -1 });

    const creditIds = credits.map((c) => c._id);
    const usages = await GoldCreditUsage.find({ creditId: { $in: creditIds } }).sort({ createdAt: -1 });
    const creditById = new Map(credits.map((c) => [c._id.toString(), c]));

    const directFilter = {
      excessPaidDirect: true,
      excessPaidDirectAmount: { $gt: 0.004 },
      ...(phoneFilter ? { customerPhone: phoneFilter } : {}),
    };
    const directPaid = await Bill.find(directFilter).sort({ updatedAt: -1 });

    const customersMap = new Map();
    const touch = (phone, name) => {
      const p = String(phone || '').trim() || '(no phone)';
      if (!customersMap.has(p)) {
        customersMap.set(p, { phone: p, name: name || 'Unknown Customer', events: [], activeRemainingG: 0 });
      }
      const entry = customersMap.get(p);
      if (name) entry.name = name;
      return entry;
    };

    for (const r of credits) {
      const c = touch(r.customerPhone, r.customerName);
      c.events.push({
        date: r.createdAt,
        type: 'credit_earned',
        label: '✨ Extra Gold Credit earned',
        detail: `From Bill ${r.sourceBillNo} — ${Number(r.creditWeight).toFixed(3)} g (₹${Number(r.creditValue).toFixed(2)} @ ₹${Number(r.rateUsed).toFixed(2)}/g)`,
        bill_id: r.sourceBillId.toString(),
        bill_no: r.sourceBillNo,
        status: r.status,
        credit_id: r._id.toString(),
        remaining: Number(r.remainingWeight),
      });
      if (r.status === 'active') c.activeRemainingG += Number(r.remainingWeight) || 0;
    }

    for (const u of usages) {
      const parent = creditById.get(u.creditId.toString());
      if (!parent) continue;
      const c = touch(parent.customerPhone, parent.customerName);
      c.events.push({
        date: u.createdAt,
        type: 'credit_used',
        label: '🪙 Gold Credit used',
        detail: `${Number(u.weightUsed).toFixed(3)} g used on Bill ${u.usedBillNo} (originally from Bill ${parent.sourceBillNo})`,
        bill_id: u.usedBillId.toString(),
        bill_no: u.usedBillNo,
        status: '',
      });
    }

    for (const b of directPaid) {
      const c = touch(b.customerPhone, b.customerName);
      const exMode = b.excessPaidDirectMode || 'cash';
      c.events.push({
        date: b.updatedAt || b.createdAt,
        type: 'paid_direct',
        label:
          exMode === 'gold'
            ? '🪙 Excess paid direct (Gold, in hand)'
            : '🤝 Excess paid direct (Cash/UPI, in hand)',
        detail: `Bill ${b.billNo} — ₹${Number(b.excessPaidDirectAmount).toFixed(2)} given directly to customer as ${
          exMode === 'gold' ? 'gold' : 'cash/UPI'
        }, no Gold Credit saved`,
        bill_id: b._id.toString(),
        bill_no: b.billNo,
        status: '',
      });
    }

    const customers = Array.from(customersMap.values()).map((c) => {
      c.events.sort((a, b) => new Date(b.date) - new Date(a.date));
      return c;
    });
    customers.sort((a, b) => new Date(b.events[0]?.date || 0) - new Date(a.events[0]?.date || 0));

    return res.json({ success: true, customers });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function returnGoldCreditHandler(req, res) {
  try {
    const creditId = req.params.id || req.body.credit_id;
    const { weight, mode, note } = req.body;
    const result = await returnGoldCredit(creditId, weight, mode, note);
    return res.json({
      success: true,
      weight_returned: result.weightReturned,
      amount_returned: result.amountReturned,
      remaining_weight: result.remainingWeight,
      status: result.status,
    });
  } catch (err) {
    return res.status(400).json({ success: false, msg: err.message });
  }
}
