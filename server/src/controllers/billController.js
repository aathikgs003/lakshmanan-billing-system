import Bill from '../models/Bill.js';
import Advance from '../models/Advance.js';
import BillItem from '../models/BillItem.js';
import BalancePayment from '../models/BalancePayment.js';
import GoldCredit from '../models/GoldCredit.js';
import GoldCreditUsage from '../models/GoldCreditUsage.js';
import GoldCreditReturn from '../models/GoldCreditReturn.js';
import {
  ORDER_STATUSES,
  calculateBillItems,
  calculateOldGold,
  generateUniqueBillNo,
  round3,
  todayISO,
} from '../utils/calculations.js';
import { applyGoldCredit, syncGoldCreditForBill } from '../services/goldCreditService.js';

export async function searchBills(req, res) {
  try {
    const q = String(req.query.query || req.body?.query || '').trim();
    if (q.length < 2) {
      return res.status(400).json({ success: false, msg: 'Type at least 2 chars' });
    }
    const regex = new RegExp(q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i');
    const bills = await Bill.find({
      $or: [{ customerName: regex }, { customerPhone: regex }, { billNo: regex }],
      orderStatus: { $nin: ['delivered', 'settled'] },
      billPhase: { $ne: 'direct' },
    })
      .sort({ createdAt: -1 })
      .limit(10)
      .select(
        'billNo billPhase customerName customerPhone customerVillage oldWeight net916 goldRateFinal grandTotal advanceTotal balanceAmount orderStatus billDate appliedCreditId appliedCreditWeight'
      );

    return res.json({ success: true, bills });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function getBillById(req, res) {
  try {
    const { id } = req.params;
    const bill = await Bill.findById(id);
    if (!bill) {
      return res.status(404).json({ success: false, msg: 'Bill not found' });
    }
    const [advances, items, balancePayments, goldCredit] = await Promise.all([
      Advance.find({ billId: bill._id }).sort({ createdAt: 1 }),
      BillItem.find({ billId: bill._id }).sort({ createdAt: 1 }),
      BalancePayment.find({ billId: bill._id }).sort({ createdAt: 1 }),
      GoldCredit.findOne({ sourceBillId: bill._id }),
    ]);

    let creditDetails = null;
    if (goldCredit) {
      const [usages, returns] = await Promise.all([
        GoldCreditUsage.find({ creditId: goldCredit._id }).sort({ createdAt: 1 }),
        GoldCreditReturn.find({ creditId: goldCredit._id }).sort({ createdAt: 1 }),
      ]);
      creditDetails = { ...goldCredit.toObject(), usages, returns };
    }

    return res.json({
      success: true,
      bill,
      advances,
      items,
      balancePayments,
      goldCredit: creditDetails,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function saveNewBill(req, res) {
  try {
    const custName = String(req.body.custName || '').trim();
    if (!custName) return res.status(400).json({ success: false, msg: 'Customer name required' });

    const custPhone = String(req.body.custPhone || '').trim();
    const custVillage = String(req.body.custVillage || '').trim();
    const expectedDelivery = req.body.expectedDelivery ? String(req.body.expectedDelivery).trim() : null;
    const billDate = String(req.body.billDate || todayISO()).trim() || todayISO();

    const oldGold = calculateOldGold(req.body.oldWeight, req.body.oldPurity, req.body.stoneWeight);
    const billNo = await generateUniqueBillNo();

    const bill = await Bill.create({
      billNo,
      billPhase: 'old_gold',
      customerName: custName,
      customerPhone: custPhone,
      customerVillage: custVillage,
      ...oldGold,
      orderStatus: 'received',
      expectedDelivery,
      billDate,
    });

    const rawAdvances = Array.isArray(req.body.advances) ? req.body.advances : [];
    let advTotal = 0;
    let advGold = 0;
    let firstAdvId = null;
    let advCount = 1;

    for (const a of rawAdvances) {
      const amt = Number(a.amount) || 0;
      if (amt <= 0) continue;
      const rate = Number(a.rate) || 0;
      const gb = rate > 0 ? amt / rate : 0;
      advTotal += amt;
      advGold += gb;

      const receiptNo = `${billNo}-A${String(advCount).padStart(2, '0')}`;
      advCount += 1;

      const advDoc = await Advance.create({
        billId: bill._id,
        billNo,
        receiptNo,
        advDate: a.date || billDate,
        advAmount: amt,
        advRate: rate,
        goldBought: gb,
        paymentMode: a.payment_mode || a.paymentMode || 'Cash',
        paymentRefNumber: a.payment_ref_number || a.paymentRefNumber || '',
        paymentProofImage: a.payment_proof_image || a.paymentProofImage || '',
        note: a.note || '',
      });
      if (!firstAdvId) firstAdvId = advDoc._id.toString();
    }

    bill.advanceTotal = advTotal;
    bill.advanceGoldWeight = advGold;
    bill.orderStatus = advTotal > 0 ? 'advance_phase' : 'received';

    let appliedCreditWeight = 0;
    const applyCreditId = req.body.applyCreditId || null;
    const applyCreditWeight = Number(req.body.applyCreditWeight) || 0;
    if (applyCreditId && applyCreditWeight > 0 && custPhone) {
      appliedCreditWeight = await applyGoldCredit(applyCreditId, custPhone, applyCreditWeight, bill._id, billNo);
      if (appliedCreditWeight > 0) {
        bill.appliedCreditId = applyCreditId;
        bill.appliedCreditWeight = appliedCreditWeight;
      }
    }

    await bill.save();

    return res.json({
      success: true,
      msg: 'Bill created!',
      bill_id: bill._id.toString(),
      bill_no: billNo,
      applied_credit_weight: appliedCreditWeight,
      first_adv_id: firstAdvId,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function saveDirectBill(req, res) {
  try {
    const custName = String(req.body.custName || '').trim();
    if (!custName) return res.status(400).json({ success: false, msg: 'Customer name required' });

    const gr = Number(req.body.goldRate) || 0;
    if (gr <= 0) return res.status(400).json({ success: false, msg: 'Gold rate required' });

    const rawItems = Array.isArray(req.body.items) ? req.body.items : [];
    if (rawItems.length === 0) return res.status(400).json({ success: false, msg: 'At least one item required' });

    const custPhone = String(req.body.custPhone || '').trim();
    const custVillage = String(req.body.custVillage || '').trim();
    const amtReceived = Number(req.body.amountReceived) || 0;
    const discountAmount = Number(req.body.discountAmount) || 0;

    let wcMode = String(req.body.workChargeMode || 'cash');
    if (!['cash', 'gold'].includes(wcMode)) wcMode = 'cash';

    let wcGoldSource = String(req.body.workChargeGoldSource || 'old_advance');
    if (!['old_advance', 'item_gold'].includes(wcGoldSource)) wcGoldSource = 'old_advance';

    const wcPaidDirect = Boolean(req.body.workChargePaidDirect);
    const applyCreditId = req.body.applyCreditId || null;
    const applyCreditWeight = Number(req.body.applyCreditWeight) || 0;

    let effectiveWcMode = 'cash';
    if (wcMode === 'gold') {
      if (wcGoldSource === 'item_gold' || (applyCreditId && applyCreditWeight > 0)) {
        effectiveWcMode = 'gold';
      }
    }

    const excessPaidDirect = Boolean(req.body.excessPaidDirect);
    const excessPaidMode = req.body.excessPaidDirectMode === 'gold' ? 'gold' : 'cash';

    const { items, totals } = calculateBillItems(rawItems, gr, effectiveWcMode);
    if (items.length === 0) {
      return res.status(400).json({ success: false, msg: 'At least one valid item required' });
    }

    const billNo = await generateUniqueBillNo();
    const bill = await Bill.create({
      billNo,
      billPhase: 'direct',
      customerName: custName,
      customerPhone: custPhone,
      customerVillage: custVillage,
      orderStatus: 'in_progress',
      billDate: String(req.body.billDate || todayISO()).trim() || todayISO(),
      finalBillDate: todayISO(),
      goldRateFinal: gr,
      paymentMode: req.body.paymentMode || 'Cash',
      paymentRefNumber: req.body.paymentRefNumber || '',
      paymentProofImage: req.body.paymentProofImage || '',
    });

    await BillItem.insertMany(items.map((it) => ({ ...it, billId: bill._id, billNo })));

    let appliedCreditWeight = 0;
    let appliedCreditValue = 0;
    if (applyCreditId && applyCreditWeight > 0 && custPhone) {
      appliedCreditWeight = await applyGoldCredit(applyCreditId, custPhone, applyCreditWeight, bill._id, billNo);
      appliedCreditValue = appliedCreditWeight * gr;
    }

    let tia = totals.totalAmount;
    let wcGoldWeight = 0;
    if (effectiveWcMode === 'gold' && gr > 0 && totals.totalWorkCharge > 0) {
      if (wcGoldSource === 'item_gold') {
        const availableItemWt = totals.totalGoldAmount / gr;
        wcGoldWeight = Math.min(totals.totalWorkCharge / gr, availableItemWt);
        tia -= wcGoldWeight * gr;
      } else if (appliedCreditWeight > 0) {
        wcGoldWeight = Math.min(totals.totalWorkCharge / gr, appliedCreditWeight);
        appliedCreditValue -= wcGoldWeight * gr;
      }
    }

    const wcPaidDirectAmt =
      effectiveWcMode === 'cash' && wcPaidDirect && totals.totalWorkCharge > 0 ? totals.totalWorkCharge : 0;

    const bal = tia - amtReceived - appliedCreditValue - discountAmount - wcPaidDirectAmt;
    let excessPaidAmt = 0;
    let finalBal = bal;
    if (excessPaidDirect && bal < 0) {
      excessPaidAmt = Math.abs(bal);
      finalBal = 0;
    }
    const excessPaidGoldWeight =
      excessPaidAmt > 0 && excessPaidMode === 'gold' && gr > 0 ? round3(excessPaidAmt / gr) : 0;

    Object.assign(bill, {
      itemsTotalWeight: totals.totalWeight,
      itemsTotalStone: totals.totalStone,
      itemsTotalWastageWeight: totals.totalWastageWeight,
      itemsTotalFinalWeight: totals.totalFinalWeight,
      itemsTotalGoldAmount: totals.totalGoldAmount,
      itemsTotalWorkCharge: totals.totalWorkCharge,
      itemsTotalAmount: tia,
      workChargeMode: effectiveWcMode,
      workChargeGoldWeight: wcGoldWeight,
      workChargeGoldSource: wcGoldSource,
      workChargePaidDirect: wcPaidDirectAmt > 0,
      workChargePaidDirectAmount: wcPaidDirectAmt,
      grandTotal: tia,
      advanceTotal: amtReceived,
      advanceGoldWeight: gr > 0 ? amtReceived / gr : 0,
      advanceValueToday: amtReceived + appliedCreditValue,
      appliedCreditId: applyCreditId || null,
      appliedCreditWeight,
      discountAmount,
      balanceAmount: finalBal,
      excessPaidDirect: excessPaidAmt > 0,
      excessPaidDirectAmount: excessPaidAmt,
      excessPaidDirectMode: excessPaidAmt > 0 ? excessPaidMode : 'cash',
      orderStatus: finalBal <= 0 ? 'ready' : 'in_progress',
    });
    await bill.save();

    await syncGoldCreditForBill(bill._id, billNo, custPhone, custName, excessPaidAmt > 0 ? 0 : bal, gr);

    return res.json({
      success: true,
      msg: `Sale bill saved! ${items.length} item(s).`,
      bill_id: bill._id.toString(),
      bill_no: billNo,
      grand_total: tia,
      amount_received: amtReceived,
      discount_amount: discountAmount,
      applied_credit_weight: appliedCreditWeight,
      work_charge_mode: effectiveWcMode,
      work_charge_gold_weight: wcGoldWeight,
      work_charge_gold_source: wcGoldSource,
      work_charge_paid_direct: wcPaidDirectAmt > 0,
      work_charge_paid_direct_amount: wcPaidDirectAmt,
      balance: finalBal,
      excess_paid_direct: excessPaidAmt > 0,
      excess_paid_direct_amount: excessPaidAmt,
      excess_paid_direct_mode: excessPaidAmt > 0 ? excessPaidMode : '',
      excess_paid_direct_gold_weight: excessPaidGoldWeight,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function saveFinalBill(req, res) {
  try {
    const billId = req.body.bill_id || req.params.id;
    const bill = await Bill.findById(billId);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    const gr = Number(req.body.goldRateFinal) || 0;
    if (gr <= 0) return res.status(400).json({ success: false, msg: 'Gold rate required' });

    const rawItems = Array.isArray(req.body.items) ? req.body.items : [];
    if (rawItems.length === 0) return res.status(400).json({ success: false, msg: 'At least one item required' });

    const discountAmount = Number(req.body.discountAmount) || 0;
    const wcMode = req.body.workChargeMode === 'gold' ? 'gold' : 'cash';
    const wcGoldSource = req.body.workChargeGoldSource === 'item_gold' ? 'item_gold' : 'old_advance';
    const wcPaidDirect = Boolean(req.body.workChargePaidDirect);
    const excessPaidDirect = Boolean(req.body.excessPaidDirect);
    const excessPaidMode = req.body.excessPaidDirectMode === 'gold' ? 'gold' : 'cash';

    const { items, totals } = calculateBillItems(rawItems, gr, wcMode);
    if (items.length === 0) {
      return res.status(400).json({ success: false, msg: 'At least one valid item required' });
    }

    await BillItem.deleteMany({ billId: bill._id });
    await BillItem.insertMany(items.map((it) => ({ ...it, billId: bill._id, billNo: bill.billNo })));

    const advances = await Advance.find({ billId: bill._id });
    const cashAdvGold = advances.reduce((acc, a) => acc + (Number(a.goldBought) || 0), 0);
    const oldGoldNet = Number(bill.net916) || 0;
    const creditGold = Number(bill.appliedCreditWeight) || 0;
    let ag = cashAdvGold + oldGoldNet + creditGold;

    let tia = totals.totalAmount;
    let wcGoldWeight = 0;
    if (wcMode === 'gold' && gr > 0 && totals.totalWorkCharge > 0) {
      if (wcGoldSource === 'item_gold') {
        const availableItemWt = totals.totalGoldAmount / gr;
        wcGoldWeight = Math.min(totals.totalWorkCharge / gr, availableItemWt);
        tia -= wcGoldWeight * gr;
      } else {
        wcGoldWeight = Math.min(totals.totalWorkCharge / gr, ag);
        ag -= wcGoldWeight;
      }
    }

    const av = ag * gr;
    const wcPaidDirectAmt =
      wcMode === 'cash' && wcPaidDirect && totals.totalWorkCharge > 0 ? totals.totalWorkCharge : 0;

    const bal = tia - av - discountAmount - wcPaidDirectAmt;
    let excessPaidAmt = 0;
    let finalBal = bal;
    if (excessPaidDirect && bal < 0) {
      excessPaidAmt = Math.abs(bal);
      finalBal = 0;
    }
    const excessPaidGoldWeight =
      excessPaidAmt > 0 && excessPaidMode === 'gold' && gr > 0 ? round3(excessPaidAmt / gr) : 0;

    Object.assign(bill, {
      billPhase: 'final',
      itemsTotalWeight: totals.totalWeight,
      itemsTotalStone: totals.totalStone,
      itemsTotalWastageWeight: totals.totalWastageWeight,
      itemsTotalFinalWeight: totals.totalFinalWeight,
      itemsTotalGoldAmount: totals.totalGoldAmount,
      itemsTotalWorkCharge: totals.totalWorkCharge,
      itemsTotalAmount: tia,
      workChargeMode: wcMode,
      workChargeGoldWeight: wcGoldWeight,
      workChargeGoldSource: wcGoldSource,
      workChargePaidDirect: wcPaidDirectAmt > 0,
      workChargePaidDirectAmount: wcPaidDirectAmt,
      goldRateFinal: gr,
      grandTotal: tia,
      advanceValueToday: av,
      discountAmount,
      balanceAmount: finalBal,
      excessPaidDirect: excessPaidAmt > 0,
      excessPaidDirectAmount: excessPaidAmt,
      excessPaidDirectMode: excessPaidAmt > 0 ? excessPaidMode : 'cash',
      finalBillDate: todayISO(),
      orderStatus: 'ready',
    });
    await bill.save();

    await syncGoldCreditForBill(
      bill._id,
      bill.billNo,
      bill.customerPhone,
      bill.customerName,
      excessPaidAmt > 0 ? 0 : bal,
      gr
    );

    return res.json({
      success: true,
      msg: `Final bill saved! ${items.length} items.`,
      bill_id: bill._id.toString(),
      bill_no: bill.billNo,
      grand_total: tia,
      discount_amount: discountAmount,
      work_charge_mode: wcMode,
      work_charge_gold_weight: wcGoldWeight,
      work_charge_gold_source: wcGoldSource,
      work_charge_paid_direct: wcPaidDirectAmt > 0,
      work_charge_paid_direct_amount: wcPaidDirectAmt,
      balance: finalBal,
      credit_gold_applied: creditGold,
      excess_paid_direct: excessPaidAmt > 0,
      excess_paid_direct_amount: excessPaidAmt,
      excess_paid_direct_mode: excessPaidAmt > 0 ? excessPaidMode : '',
      excess_paid_direct_gold_weight: excessPaidGoldWeight,
      excess_gold_saved: excessPaidAmt <= 0 && bal < 0 && gr > 0 ? round3(Math.abs(bal) / gr) : 0,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function updateOrderStatus(req, res) {
  try {
    const { id } = req.params;
    const status = String(req.body.status || '');
    if (!ORDER_STATUSES[status]) {
      return res.status(400).json({ success: false, msg: 'Invalid order status' });
    }
    const bill = await Bill.findById(id);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    const now = new Date();
    bill.orderStatus = status;
    if (status === 'delivered' && !bill.deliveredAt) {
      bill.deliveredAt = now;
    }
    if (status === 'settled') {
      if (!bill.deliveredAt) bill.deliveredAt = now;
      if (!bill.settledAt) bill.settledAt = now;
    }
    await bill.save();

    return res.json({
      success: true,
      msg: `Status: ${ORDER_STATUSES[status].label}`,
      label: ORDER_STATUSES[status].label,
      bill,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function markDelivered(req, res) {
  try {
    const { id } = req.params;
    const bill = await Bill.findById(id);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    if (['delivered', 'settled'].includes(bill.orderStatus) && bill.deliveredAt) {
      return res.json({
        success: true,
        msg: 'Already marked Delivered',
        already: true,
        order_status: bill.orderStatus,
        delivered_at: bill.deliveredAt,
        settled_at: bill.settledAt,
      });
    }

    const now = new Date();
    const fullySettledNow = Number(bill.balanceAmount) <= 0.004;
    bill.orderStatus = fullySettledNow ? 'settled' : 'delivered';
    bill.deliveredAt = now;
    if (fullySettledNow) bill.settledAt = now;
    await bill.save();

    return res.json({
      success: true,
      msg: fullySettledNow ? '🎉 Order Delivered & Fully Settled!' : '🎉 Order marked as Delivered!',
      already: false,
      order_status: bill.orderStatus,
      delivered_at: bill.deliveredAt,
      settled_at: bill.settledAt,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
