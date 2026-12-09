import Setting from '../models/Setting.js';

const POSTER_KEY = 'ljw_poster_settings';

const DEFAULT_POSTER_SETTINGS = {
  shop_name_ta: 'லெட்சுமணன் ஜுவல் ஒர்க்ஸ்',
  shop_name_en: 'LAKSHMANAN JEWEL WORKS',
  address: 'Chithambara Nadar Street, Avudayanoor.',
  phone: '9486337947',
};

export async function getPosterSettings(_req, res) {
  try {
    const doc = await Setting.findOne({ key: POSTER_KEY });
    return res.json({
      success: true,
      ...DEFAULT_POSTER_SETTINGS,
      ...(doc?.value || {}),
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function savePosterSettings(req, res) {
  try {
    const data = {
      shop_name_ta: String(req.body.shop_name_ta || '').trim(),
      shop_name_en: String(req.body.shop_name_en || '').trim(),
      address: String(req.body.address || '').trim(),
      phone: String(req.body.phone || '').replace(/[^0-9]/g, ''),
    };
    await Setting.findOneAndUpdate(
      { key: POSTER_KEY },
      { key: POSTER_KEY, value: data },
      { upsert: true, new: true }
    );
    return res.json({ success: true, msg: 'Poster details saved', settings: data });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
