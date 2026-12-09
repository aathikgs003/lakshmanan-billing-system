import mongoose from 'mongoose';

const goldCreditSchema = new mongoose.Schema(
  {
    sourceBillId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, unique: true },
    sourceBillNo: { type: String, required: true },
    customerPhone: { type: String, default: '', index: true },
    customerName: { type: String, default: '' },
    creditWeight: { type: Number, default: 0 },
    creditValue: { type: Number, default: 0 },
    rateUsed: { type: Number, default: 0 },
    usedWeight: { type: Number, default: 0 },
    returnedWeight: { type: Number, default: 0 },
    remainingWeight: { type: Number, default: 0 },
    status: {
      type: String,
      enum: ['active', 'used', 'returned', 'cancelled'],
      default: 'active',
      index: true,
    },
  },
  { timestamps: true }
);

export default mongoose.model('GoldCredit', goldCreditSchema);
