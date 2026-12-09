import mongoose from 'mongoose';

const billItemSchema = new mongoose.Schema(
  {
    billId: { type: mongoose.Schema.Types.ObjectId, ref: 'Bill', required: true, index: true },
    billNo: { type: String, required: true, index: true },
    itemName: { type: String, required: true, trim: true },
    itemWeight: { type: Number, required: true, default: 0 },
    stoneWeight: { type: Number, default: 0 },
    netWeight: { type: Number, default: 0 },
    wastagePct: { type: Number, default: 0 },
    wastageWeight: { type: Number, default: 0 },
    finalWeight: { type: Number, default: 0 },
    goldRate: { type: Number, default: 0 },
    goldAmount: { type: Number, default: 0 },
    workCharge: { type: Number, default: 0 },
    itemTotal: { type: Number, default: 0 },
    discountPct: { type: Number, default: 0 },
    itemImage: { type: String, default: '' },
    itemTestImage: { type: String, default: '' },
    note: { type: String, default: '' },
  },
  { timestamps: true }
);

export default mongoose.model('BillItem', billItemSchema);
