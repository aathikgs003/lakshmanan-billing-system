import mongoose from 'mongoose';

const balancePaymentSchema = new mongoose.Schema(
  {
    billId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, index: true },
    billNo: { type: String, required: true, index: true },
    receiptNo: { type: String, default: '' },
    paymentDate: { type: String, default: null },
    amount: { type: Number, default: 0 },
    discountAmount: { type: Number, default: 0 },
    paymentMode: { type: String, default: 'Cash' },
    paymentRefNumber: { type: String, default: '' },
    paymentProofImage: { type: String, default: '' },
    note: { type: String, default: '' },
  },
  { timestamps: true }
);

export default mongoose.model('BalancePayment', balancePaymentSchema);
