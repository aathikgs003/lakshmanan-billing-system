import mongoose from 'mongoose';

const rateSchema = new mongoose.Schema(
  {
    metalType: { type: String, enum: ['gold', 'silver'], required: true, index: true },
    rate: { type: Number, required: true, min: 0.01 },
    area: { type: String, default: 'Madurai', trim: true },
  },
  { timestamps: { createdAt: 'updatedAt', updatedAt: false } }
);

rateSchema.index({ metalType: 1, updatedAt: -1 });

export default mongoose.model('Rate', rateSchema);
