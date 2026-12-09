import ItemMaster from '../models/ItemMaster.js';

export async function getItemMaster(_req, res) {
  try {
    const items = await ItemMaster.find().sort({ itemName: 1 });
    return res.json({
      success: true,
      items: items.map((i) => ({
        id: i._id.toString(),
        item_name: i.itemName,
        item_image: i.itemImage,
      })),
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function saveItemMasterItem(req, res) {
  try {
    const itemName = String(req.body.item_name ?? req.body.itemName ?? '').trim();
    const itemImage = String(req.body.item_image ?? req.body.itemImage ?? '').trim();

    if (!itemName) return res.status(400).json({ success: false, msg: 'Item name required' });
    if (!itemImage) return res.status(400).json({ success: false, msg: 'Image required' });

    const existing = await ItemMaster.findOne({ itemName });
    if (existing) {
      existing.itemImage = itemImage;
      await existing.save();
      return res.json({
        success: true,
        msg: 'Item photo updated',
        id: existing._id.toString(),
        item_name: existing.itemName,
        item_image: existing.itemImage,
      });
    }

    const created = await ItemMaster.create({ itemName, itemImage });
    return res.json({
      success: true,
      msg: 'Item photo saved for future bills',
      id: created._id.toString(),
      item_name: created.itemName,
      item_image: created.itemImage,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function deleteItemMasterItem(req, res) {
  try {
    const { id } = req.params;
    await ItemMaster.findByIdAndDelete(id);
    return res.json({ success: true, msg: 'Item removed from master list' });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
