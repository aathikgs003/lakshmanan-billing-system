import mongoose from 'mongoose';

const goldCreditReturnSchema = new mongoose.Schema(
  {
    creditId: { type: mongoose.Schema.Types.ObjectId, ref: 'GoldCredit', required: true, index: true },
    sourceBillId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, index: true },
    weightReturned: { type: Number, required: true, default: 0 },
    amountReturned: { type: Number, required: true, default: 0 },
    returnMode: { type: String, enum: ['cash', 'gold'], default: 'cash' },
    note: { type: String, default: '' },
  },
  { timestamps: true }
);

export default mongoose.model('GoldCreditReturn', goldCreditReturnSchema);
