export const ORDER_STATUSES = {
  received: { label: 'Old Gold Received', color: '#6E7B8B', icon: '📥' },
  advance_phase: { label: 'Advance Collection', color: '#2E86AB', icon: '💰' },
  in_progress: { label: 'Making In Progress', color: '#B8860B', icon: '🛠️' },
  quality_check: { label: 'Quality Check', color: '#6B4C9A', icon: '🔍' },
  ready: { label: 'Ready for Delivery', color: '#1F4B3F', icon: '✅' },
  delivered: { label: 'Delivered', color: '#4A0E18', icon: '🎉' },
  settled: { label: 'Delivered & Fully Settled', color: '#0F5132', icon: '💯' },
};

export function money(v) {
  const n = Number(v) || 0;
  return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function weight(v) {
  const n = Number(v) || 0;
  return n.toFixed(3) + ' g';
}

export function todayISO() {
  const now = new Date();
  const offset = now.getTimezoneOffset() * 60000;
  return new Date(now.getTime() - offset).toISOString().slice(0, 10);
}

export function formatDateTime(dt) {
  if (!dt) return '';
  return new Date(dt).toLocaleString('en-IN', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hour12: true,
  });
}

export function calcItemLine(item, goldRate, wcMode = 'cash') {
  const iw = Number(item.weight) || 0;
  const isw = Number(item.stone_weight) || 0;
  const wp = Number(item.wastage_pct) || 0;
  const dp = Number(item.discount_pct) || 0;
  const wc = Number(item.work_charge) || 0;
  const gr = Number(goldRate) || 0;

  const net = iw - isw;
  const ww = net * (wp / 100);
  const bd = net + ww;
  const fw = bd * (1 - dp / 100);
  const ga = fw * gr;
  const it = wcMode === 'gold' ? ga : ga + wc;
  return { net, ww, fw, ga, it };
}

export function numToWordsINR(number) {
  const num = Number(number) || 0;
  let rupees = Math.floor(num);
  const paise = Math.round((num - rupees) * 100);

  const words = [
    '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
    'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
  ];
  const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

  if (rupees === 0) return 'Zero Rupees Only';

  const convert = (n) => {
    if (n === 0) return '';
    if (n < 20) return words[n];
    if (n < 100) return tens[Math.floor(n / 10)] + (n % 10 ? ' ' + words[n % 10] : '');
    if (n < 1000) return words[Math.floor(n / 100)] + ' Hundred' + (n % 100 ? ' ' + convert(n % 100) : '');
    return '';
  };

  let result = '';
  if (rupees >= 10000000) {
    result += convert(Math.floor(rupees / 10000000)) + ' Crore ';
    rupees %= 10000000;
  }
  if (rupees >= 100000) {
    result += convert(Math.floor(rupees / 100000)) + ' Lakh ';
    rupees %= 100000;
  }
  if (rupees >= 1000) {
    result += convert(Math.floor(rupees / 1000)) + ' Thousand ';
    rupees %= 1000;
  }
  if (rupees > 0) result += convert(rupees);

  result = result.trim() + ' Rupees';
  if (paise > 0) result += ' and ' + convert(paise) + ' Paise';
  return result + ' Only';
}
