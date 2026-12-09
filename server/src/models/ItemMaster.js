import mongoose from 'mongoose';

const itemMasterSchema = new mongoose.Schema(
  {
    itemName: { type: String, required: true, unique: true, trim: true },
    itemImage: { type: String, default: '' },
  },
  { timestamps: true }
);

export default mongoose.model('ItemMaster', itemMasterSchema);
