import Rate from '../models/Rate.js';

export async function getRates(_req, res) {
  try {
    const [gold, silver] = await Promise.all([
      Rate.findOne({ metalType: 'gold' }).sort({ updatedAt: -1 }),
      Rate.findOne({ metalType: 'silver' }).sort({ updatedAt: -1 }),
    ]);
    return res.json({ success: true, gold, silver });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function saveRate(req, res) {
  try {
    const metal = String(req.body.metal || '').trim().toLowerCase();
    const rate = Number(req.body.rate) || 0;
    const area = String(req.body.area || 'Madurai').trim() || 'Madurai';

    if (!['gold', 'silver'].includes(metal) || rate <= 0) {
      return res.status(400).json({ success: false, msg: 'Invalid metal or rate' });
    }

    const doc = await Rate.create({ metalType: metal, rate, area });
    const timeStr = new Date(doc.updatedAt).toLocaleString('en-IN', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: true,
    });
    return res.json({
      success: true,
      msg: `${metal.charAt(0).toUpperCase() + metal.slice(1)} rate saved`,
      time: timeStr,
      rate: doc,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
