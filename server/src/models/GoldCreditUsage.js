import mongoose from 'mongoose';

const goldCreditUsageSchema = new mongoose.Schema(
  {
    creditId: { type: mongoose.Schema.Types.ObjectId, ref: 'GoldCredit', required: true, index: true },
    sourceBillId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true },
    usedBillId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, index: true },
    usedBillNo: { type: String, required: true },
    weightUsed: { type: Number, required: true, default: 0 },
  },
  { timestamps: true }
);

export default mongoose.model('GoldCreditUsage', goldCreditUsageSchema);
