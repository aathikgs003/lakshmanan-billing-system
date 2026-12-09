import Advance from '../models/Advance.js';
import Bill from '../models/Bill.js';
import { todayISO } from '../utils/calculations.js';
import { syncGoldCreditForBill } from '../services/goldCreditService.js';

async function recalcBillAdvances(bill) {
  const advances = await Advance.find({ billId: bill._id });
  const newAt = advances.reduce((sum, a) => sum + (Number(a.advAmount) || 0), 0);
  const newAg = advances.reduce((sum, a) => sum + (Number(a.goldBought) || 0), 0);

  bill.advanceTotal = newAt;
  bill.advanceGoldWeight = newAg;

  if (bill.billPhase === 'final' && Number(bill.goldRateFinal) > 0) {
    const ag = newAg + (Number(bill.net916) || 0) + (Number(bill.appliedCreditWeight) || 0);
    const av = ag * Number(bill.goldRateFinal);
    bill.advanceValueToday = av;
    bill.balanceAmount = Number(bill.grandTotal) - av - (Number(bill.discountAmount) || 0);
  }
  await bill.save();

  if (bill.billPhase === 'final' && Number(bill.goldRateFinal) > 0) {
    await syncGoldCreditForBill(
      bill._id,
      bill.billNo,
      bill.customerPhone,
      bill.customerName,
      bill.balanceAmount,
      bill.goldRateFinal
    );
  }
  return { newAt, newAg };
}

export async function getAdvanceById(req, res) {
  try {
    const adv = await Advance.findById(req.params.id);
    if (!adv) return res.status(404).json({ success: false, msg: 'Advance not found' });
    const bill = await Bill.findById(adv.billId);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });
    const allAdvances = await Advance.find({ billId: bill._id });
    const totalAdvSum = allAdvances.reduce((s, a) => s + (Number(a.advAmount) || 0), 0);
    const totalAdvGold = allAdvances.reduce((s, a) => s + (Number(a.goldBought) || 0), 0);

    return res.json({ success: true, advance: adv, bill, totalAdvSum, totalAdvGold });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function addAdvance(req, res) {
  try {
    const billId = req.body.bill_id || req.params.billId;
    const bill = await Bill.findById(billId);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    const amt = Number(req.body.advAmount) || 0;
    if (amt <= 0) return res.status(400).json({ success: false, msg: 'Amount must be > 0' });
    const rate = Number(req.body.advRate) || 0;
    const gb = rate > 0 ? amt / rate : 0;

    const advCount = await Advance.countDocuments({ billId: bill._id });
    const receiptNo = `${bill.billNo}-A${String(advCount + 1).padStart(2, '0')}`;

    const adv = await Advance.create({
      billId: bill._id,
      billNo: bill.billNo,
      receiptNo,
      advDate: req.body.advDate || todayISO(),
      advAmount: amt,
      advRate: rate,
      goldBought: gb,
      paymentMode: req.body.paymentMode || 'Cash',
      paymentRefNumber: req.body.paymentRefNumber || '',
      paymentProofImage: req.body.paymentProofImage || '',
      note: req.body.advNote || '',
    });

    if (bill.orderStatus === 'received') {
      bill.orderStatus = 'advance_phase';
    }
    const { newAt, newAg } = await recalcBillAdvances(bill);

    return res.json({
      success: true,
      msg: `Advance ₹${amt.toFixed(2)} added!`,
      adv_id: adv._id.toString(),
      receipt_no: receiptNo,
      adv_total: newAt,
      adv_gold: newAg,
      gold_bought: gb,
      advance: adv,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function updateAdvance(req, res) {
  try {
    const adv = await Advance.findById(req.params.id);
    if (!adv) return res.status(404).json({ success: false, msg: 'Advance not found' });
    const bill = await Bill.findById(adv.billId);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    const amt = Number(req.body.advAmount) || 0;
    if (amt <= 0) return res.status(400).json({ success: false, msg: 'Amount must be > 0' });
    const rate = Number(req.body.advRate) || 0;
    const gb = rate > 0 ? amt / rate : 0;

    adv.advDate = req.body.advDate || todayISO();
    adv.advAmount = amt;
    adv.advRate = rate;
    adv.goldBought = gb;
    adv.paymentMode = req.body.paymentMode || 'Cash';
    adv.paymentRefNumber = req.body.paymentRefNumber || '';
    adv.paymentProofImage = req.body.paymentProofImage || '';
    adv.note = req.body.advNote || '';
    await adv.save();

    const { newAt, newAg } = await recalcBillAdvances(bill);

    return res.json({
      success: true,
      msg: 'Advance updated in database!',
      adv_id: adv._id.toString(),
      receipt_no: adv.receiptNo,
      adv_total: newAt,
      adv_gold: newAg,
      gold_bought: gb,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function deleteAdvance(req, res) {
  try {
    const adv = await Advance.findById(req.params.id);
    if (!adv) return res.status(404).json({ success: false, msg: 'Advance not found' });
    const bill = await Bill.findById(adv.billId);

    await adv.deleteOne();

    let newAt = 0;
    let newAg = 0;
    if (bill) {
      const resTotals = await recalcBillAdvances(bill);
      newAt = resTotals.newAt;
      newAg = resTotals.newAg;
      if (newAt <= 0 && bill.orderStatus === 'advance_phase') {
        bill.orderStatus = 'received';
        await bill.save();
      }
    }

    return res.json({
      success: true,
      msg: 'Advance deleted from database',
      adv_total: newAt,
      adv_gold: newAg,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
