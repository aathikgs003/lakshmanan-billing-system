import GoldCredit from '../models/GoldCredit.js';
import GoldCreditUsage from '../models/GoldCreditUsage.js';
import GoldCreditReturn from '../models/GoldCreditReturn.js';
import { round2, round3 } from '../utils/calculations.js';

/**
 * Active (usable) gold credits for a phone number, oldest first.
 */
export async function getActiveGoldCredits(phone) {
  const cleanPhone = String(phone || '').trim();
  if (!cleanPhone) return [];

  const rows = await GoldCredit.find({
    customerPhone: cleanPhone,
    status: 'active',
    remainingWeight: { $gt: 0.0009 },
  }).sort({ createdAt: 1 });

  return rows.map((r) => ({
    id: r._id.toString(),
    sourceBillId: r.sourceBillId.toString(),
    sourceBillNo: r.sourceBillNo,
    remainingWeight: Number(r.remainingWeight),
    rateUsed: Number(r.rateUsed),
    estimatedValue: Number(r.remainingWeight) * Number(r.rateUsed),
    createdAt: r.createdAt,
  }));
}

/**
 * Keep a bill's gold-credit record in sync with its current balanceAmount.
 * One credit document per sourceBillId so re-finalising safely adjusts
 * the existing credit without losing track of already-used/returned weight.
 */
export async function syncGoldCreditForBill(billId, billNo, phone, name, balanceAmount, goldRate) {
  const bal = Number(balanceAmount) || 0;
  const gr = Number(goldRate) || 0;
  const excessValue = bal < 0 ? Math.abs(bal) : 0;
  const excessWeight = gr > 0 && excessValue > 0 ? round3(excessValue / gr) : 0;

  const existing = await GoldCredit.findOne({ sourceBillId: billId });
  if (!existing) {
    if (excessWeight <= 0) return null;
    return GoldCredit.create({
      sourceBillId: billId,
      sourceBillNo: billNo,
      customerPhone: phone || '',
      customerName: name || '',
      creditWeight: excessWeight,
      creditValue: excessValue,
      rateUsed: gr,
      usedWeight: 0,
      returnedWeight: 0,
      remainingWeight: excessWeight,
      status: 'active',
    });
  }

  const usedWeight = Number(existing.usedWeight) || 0;
  const returnedWeight = Number(existing.returnedWeight) || 0;
  const newRemaining = Math.max(0, round3(excessWeight - usedWeight - returnedWeight));
  const status = newRemaining > 0.0009 ? 'active' : usedWeight > 0 ? 'used' : returnedWeight > 0 ? 'returned' : 'cancelled';

  existing.customerPhone = phone || '';
  existing.customerName = name || '';
  existing.creditWeight = excessWeight;
  existing.creditValue = excessValue;
  existing.rateUsed = gr;
  existing.remainingWeight = newRemaining;
  existing.status = status;
  await existing.save();
  return existing;
}

/**
 * Apply (consume) a gold credit onto a newly created bill.
 */
export async function applyGoldCredit(creditId, phone, requestedWeight, usedBillId, usedBillNo) {
  const reqWt = Number(requestedWeight) || 0;
  if (!creditId || reqWt <= 0) return 0;

  const credit = await GoldCredit.findOne({
    _id: creditId,
    customerPhone: String(phone || '').trim(),
    status: 'active',
  });
  if (!credit || Number(credit.remainingWeight) <= 0.0009) return 0;

  const actual = round3(Math.min(reqWt, Number(credit.remainingWeight)));
  if (actual <= 0) return 0;

  credit.usedWeight = round3(Number(credit.usedWeight) + actual);
  credit.remainingWeight = Math.max(0, round3(Number(credit.remainingWeight) - actual));
  credit.status = credit.remainingWeight > 0.0009 ? 'active' : 'used';
  await credit.save();

  await GoldCreditUsage.create({
    creditId: credit._id,
    sourceBillId: credit.sourceBillId,
    usedBillId,
    usedBillNo,
    weightUsed: actual,
  });

  return actual;
}

/**
 * Return gold credit directly to customer (cash or physical gold).
 */
export async function returnGoldCredit(creditId, weight, mode = 'cash', note = '') {
  const wt = Number(weight) || 0;
  if (wt <= 0) throw new Error('Valid weight is required');

  const credit = await GoldCredit.findById(creditId);
  if (!credit) throw new Error('Gold credit not found');
  if (Number(credit.remainingWeight) <= 0.0009) {
    throw new Error('No remaining balance in this gold credit');
  }

  const actual = round3(Math.min(wt, Number(credit.remainingWeight)));
  if (actual <= 0) throw new Error('Invalid weight');

  const amount = round2(actual * Number(credit.rateUsed));
  credit.returnedWeight = round3(Number(credit.returnedWeight) + actual);
  credit.remainingWeight = Math.max(0, round3(Number(credit.remainingWeight) - actual));
  credit.status = credit.remainingWeight > 0.0009 ? credit.status : 'returned';
  await credit.save();

  const returnMode = mode === 'gold' ? 'gold' : 'cash';
  await GoldCreditReturn.create({
    creditId: credit._id,
    sourceBillId: credit.sourceBillId,
    weightReturned: actual,
    amountReturned: amount,
    returnMode,
    note: note || '',
  });

  return {
    weightReturned: actual,
    amountReturned: amount,
    remainingWeight: credit.remainingWeight,
    status: credit.status,
  };
}
