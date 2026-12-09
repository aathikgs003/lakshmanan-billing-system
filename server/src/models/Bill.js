import mongoose from 'mongoose';

const billSchema = new mongoose.Schema(
  {
    billNo: { type: String, required: true, unique: true, trim: true },
    billPhase: { type: String, enum: ['old_gold', 'final', 'direct'], default: 'old_gold' },

    customerName: { type: String, required: true, trim: true },
    customerPhone: { type: String, default: '', trim: true, index: true },
    customerVillage: { type: String, default: '', trim: true },

    // Old gold exchange details
    oldWeight: { type: Number, default: 0 },
    oldPurity: { type: Number, default: 0 },
    pureWeight: { type: Number, default: 0 },
    weight916: { type: Number, default: 0 },
    stoneWeight: { type: Number, default: 0 },
    net916: { type: Number, default: 0 },

    // Aggregated item totals
    itemsTotalWeight: { type: Number, default: 0 },
    itemsTotalStone: { type: Number, default: 0 },
    itemsTotalWastageWeight: { type: Number, default: 0 },
    itemsTotalFinalWeight: { type: Number, default: 0 },
    itemsTotalGoldAmount: { type: Number, default: 0 },
    itemsTotalWorkCharge: { type: Number, default: 0 },
    itemsTotalAmount: { type: Number, default: 0 },

    // Work charge options
    workChargeMode: { type: String, enum: ['cash', 'gold'], default: 'cash' },
    workChargeGoldWeight: { type: Number, default: 0 },
    workChargeGoldSource: { type: String, enum: ['old_advance', 'item_gold'], default: 'old_advance' },
    workChargePaidDirect: { type: Boolean, default: false },
    workChargePaidDirectAmount: { type: Number, default: 0 },

    // Final settlement numbers
    goldRateFinal: { type: Number, default: 0 },
    grandTotal: { type: Number, default: 0 },
    advanceTotal: { type: Number, default: 0 },
    advanceGoldWeight: { type: Number, default: 0 },
    advanceValueToday: { type: Number, default: 0 },
    discountAmount: { type: Number, default: 0 },
    balanceAmount: { type: Number, default: 0 },

    // Excess direct payout
    excessPaidDirect: { type: Boolean, default: false },
    excessPaidDirectAmount: { type: Number, default: 0 },
    excessPaidDirectMode: { type: String, enum: ['cash', 'gold'], default: 'cash' },

    // Applied gold credit from earlier bill
    appliedCreditId: { type: mongoose.Schema.Types.ObjectId, ref: 'GoldCredit', default: null },
    appliedCreditWeight: { type: Number, default: 0 },

    // Payment details (for direct sale)
    paymentMode: { type: String, default: 'Cash' },
    paymentRefNumber: { type: String, default: '' },
    paymentProofImage: { type: String, default: '' },

    // Order status & dates
    orderStatus: {
      type: String,
      enum: ['received', 'advance_phase', 'in_progress', 'quality_check', 'ready', 'delivered', 'settled'],
      default: 'received',
      index: true,
    },
    expectedDelivery: { type: String, default: null },
    billDate: { type: String, default: () => new Date().toISOString().slice(0, 10) },
    finalBillDate: { type: String, default: null },
    deliveredAt: { type: Date, default: null },
    settledAt: { type: Date, default: null },
  },
  { timestamps: true }
);

export default mongoose.model('Bill', billSchema);
