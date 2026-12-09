import Bill from '../models/Bill.js';

export const ORDER_STATUSES = {
  received: { label: 'Old Gold Received', color: '#6E7B8B', icon: '📥' },
  advance_phase: { label: 'Advance Collection', color: '#2E86AB', icon: '💰' },
  in_progress: { label: 'Making In Progress', color: '#B8860B', icon: '🛠️' },
  quality_check: { label: 'Quality Check', color: '#6B4C9A', icon: '🔍' },
  ready: { label: 'Ready for Delivery', color: '#1F4B3F', icon: '✅' },
  delivered: { label: 'Delivered', color: '#4A0E18', icon: '🎉' },
  settled: { label: 'Delivered & Fully Settled', color: '#0F5132', icon: '💯' },
};

export function round3(n) {
  return Math.round((Number(n) || 0) * 1000) / 1000;
}

export function round2(n) {
  return Math.round((Number(n) || 0) * 100) / 100;
}

export function todayISO() {
  const now = new Date();
  const offset = now.getTimezoneOffset() * 60000;
  return new Date(now.getTime() - offset).toISOString().slice(0, 10);
}

/**
 * Generate a unique LJW bill number: LJWYYYYMMDDxxxx
 */
export async function generateUniqueBillNo() {
  const datePart = todayISO().replace(/-/g, '');
  let billNo = '';
  let exists = true;
  while (exists) {
    const rand = Math.floor(1000 + Math.random() * 9000);
    billNo = `LJW${datePart}${rand}`;
    const found = await Bill.exists({ billNo });
    exists = Boolean(found);
  }
  return billNo;
}

/**
 * Old gold conversion:
 * pureWeight = oldWeight * (oldPurity / 100)
 * weight916  = pureWeight / 0.916
 * net916     = weight916 - stoneWeight
 */
export function calculateOldGold(oldWeight, oldPurity, stoneWeight) {
  const ow = Number(oldWeight) || 0;
  const op = Number(oldPurity) || 0;
  const sw = Number(stoneWeight) || 0;
  const pureWeight = ow * (op / 100);
  const weight916 = pureWeight > 0 ? pureWeight / 0.916 : 0;
  const net916 = weight916 - sw;
  return { oldWeight: ow, oldPurity: op, pureWeight, weight916, stoneWeight: sw, net916 };
}

/**
 * Shared item line calculation engine (stone deducted before wastage).
 */
export function calculateBillItems(rawItems, goldRate, effectiveWcMode) {
  const gr = Number(goldRate) || 0;
  const parsed = [];
  let totalWeight = 0;
  let totalStone = 0;
  let totalWastageWeight = 0;
  let totalFinalWeight = 0;
  let totalGoldAmount = 0;
  let totalWorkCharge = 0;
  let totalAmount = 0;

  for (const item of rawItems) {
    const iw = Number(item.weight ?? item.itemWeight) || 0;
    if (iw <= 0) continue;

    const isw = Number(item.stone_weight ?? item.stoneWeight) || 0;
    const wp = Number(item.wastage_pct ?? item.wastagePct) || 0;
    const dp = Number(item.discount_pct ?? item.discountPct) || 0;
    const wc = Number(item.work_charge ?? item.workCharge) || 0;

    const net = iw - isw;
    const ww = net * (wp / 100);
    const beforeDisc = net + ww;
    const fw = beforeDisc * (1 - dp / 100);
    const ga = fw * gr;
    const it = effectiveWcMode === 'gold' ? ga : ga + wc;

    totalWeight += iw;
    totalStone += isw;
    totalWastageWeight += ww;
    totalFinalWeight += fw;
    totalGoldAmount += ga;
    totalWorkCharge += wc;
    totalAmount += it;

    parsed.push({
      itemName: String(item.name ?? item.itemName ?? 'Item').trim() || 'Item',
      itemWeight: iw,
      stoneWeight: isw,
      netWeight: net,
      wastagePct: wp,
      wastageWeight: ww,
      finalWeight: fw,
      goldRate: gr,
      goldAmount: ga,
      workCharge: wc,
      itemTotal: it,
      discountPct: dp,
      itemImage: String(item.image_url ?? item.itemImage ?? '').trim(),
      itemTestImage: String(item.test_image_url ?? item.itemTestImage ?? '').trim(),
      note: String(item.note ?? '').trim(),
    });
  }

  return {
    items: parsed,
    totals: {
      totalWeight,
      totalStone,
      totalWastageWeight,
      totalFinalWeight,
      totalGoldAmount,
      totalWorkCharge,
      totalAmount,
    },
  };
}
