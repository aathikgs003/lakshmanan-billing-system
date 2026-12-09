import mongoose from 'mongoose';

const advanceSchema = new mongoose.Schema(
  {
    billId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, index: true },
    billNo: { type: String, required: true, index: true },
    receiptNo: { type: String, default: '', index: true },
    advDate: { type: String, default: null },
    advAmount: { type: Number, required: true, default: 0 },
    advRate: { type: Number, default: 0 },
    goldBought: { type: Number, default: 0 },
    paymentMode: { type: String, default: 'Cash' },
    paymentRefNumber: { type: String, default: '' },
    paymentProofImage: { type: String, default: '' },
    note: { type: String, default: '' },
  },
  { timestamps: true }
);

export default mongoose.model('Advance', advanceSchema);
