import BalancePayment from '../models/BalancePayment.js';
import Bill from '../models/Bill.js';
import { todayISO } from '../utils/calculations.js';

export async function addBalancePayment(req, res) {
  try {
    const billId = req.body.bill_id || req.params.billId;
    const bill = await Bill.findById(billId);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    let amt = Number(req.body.amount) || 0;
    let disc = Number(req.body.discountAmount) || 0;
    if (amt <= 0 && disc <= 0) {
      return res.status(400).json({ success: false, msg: 'Enter an amount received and/or a discount' });
    }
    if (amt < 0) amt = 0;
    if (disc < 0) disc = 0;

    const curBal = Number(bill.balanceAmount) || 0;
    if (curBal <= 0.004) {
      return res.status(400).json({ success: false, msg: 'This bill has no pending balance' });
    }
    const totalReduction = amt + disc;
    if (totalReduction > curBal + 0.004) {
      return res.status(400).json({
        success: false,
        msg: `Amount + Discount cannot exceed pending balance of ₹${curBal.toFixed(2)}`,
      });
    }

    const payCount = await BalancePayment.countDocuments({ billId: bill._id });
    const receiptNo = `${bill.billNo}-BP${String(payCount + 1).padStart(2, '0')}`;

    const payment = await BalancePayment.create({
      billId: bill._id,
      billNo: bill.billNo,
      receiptNo,
      paymentDate: req.body.paymentDate || todayISO(),
      amount: amt,
      discountAmount: disc,
      paymentMode: req.body.paymentMode || 'Cash',
      paymentRefNumber: req.body.paymentRefNumber || '',
      paymentProofImage: req.body.paymentProofImage || '',
      note: req.body.note || '',
    });

    const newBal = curBal - totalReduction;
    bill.balanceAmount = newBal;
    if (disc > 0) bill.discountAmount = (Number(bill.discountAmount) || 0) + disc;

    let nowSettled = false;
    if (newBal <= 0.004 && bill.orderStatus === 'delivered') {
      bill.orderStatus = 'settled';
      bill.settledAt = new Date();
      nowSettled = true;
    }
    await bill.save();

    const msg =
      disc > 0
        ? `✅ Recorded: ₹${amt.toFixed(2)} received + ₹${disc.toFixed(2)} discount!`
        : `✅ Balance payment of ₹${amt.toFixed(2)} recorded!`;

    return res.json({
      success: true,
      msg,
      payment_id: payment._id.toString(),
      receipt_no: receiptNo,
      new_balance: newBal,
      discount_amount: disc,
      settled: nowSettled,
      settled_at: nowSettled ? bill.settledAt : null,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function deleteBalancePayment(req, res) {
  try {
    const pay = await BalancePayment.findById(req.params.id);
    if (!pay) return res.status(404).json({ success: false, msg: 'Payment not found' });

    const bill = await Bill.findById(pay.billId);
    await pay.deleteOne();

    if (bill) {
      const payDisc = Number(pay.discountAmount) || 0;
      const newBal = (Number(bill.balanceAmount) || 0) + (Number(pay.amount) || 0) + payDisc;
      bill.balanceAmount = newBal;
      if (payDisc > 0) {
        bill.discountAmount = Math.max(0, (Number(bill.discountAmount) || 0) - payDisc);
      }
      if (bill.orderStatus === 'settled' && newBal > 0.004) {
        bill.orderStatus = 'delivered';
        bill.settledAt = null;
      }
      await bill.save();
    }

    return res.json({ success: true, msg: 'Balance payment deleted from database' });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
