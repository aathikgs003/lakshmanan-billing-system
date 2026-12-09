import { useEffect, useState } from 'react';
import { useRates } from '../context/RatesContext';
import { formatDateTime } from '../utils/formatters';

export default function RateBar() {
  const { goldRate, silverRate, goldUpdatedAt, saveRate } = useRates();
  const [goldInput, setGoldInput] = useState(goldRate || '');
  const [silverInput, setSilverInput] = useState(silverRate || '');
  const [msg, setMsg] = useState('');

  useEffect(() => {
    if (goldRate) setGoldInput(goldRate);
  }, [goldRate]);

  useEffect(() => {
    if (silverRate) setSilverInput(silverRate);
  }, [silverRate]);

  const handleSave = async (metal, val) => {
    const num = Number(val);
    if (!num || num <= 0) return;
    const res = await saveRate(metal, num, 'Madurai');
    if (res?.success) {
      setMsg(res.msg);
      setTimeout(() => setMsg(''), 2500);
    }
  };

  return (
    <div className="ljw-rate-bar">
      <div>
        <div style={{ fontWeight: 700, color: '#E4C567', fontSize: 14 }}>✨ Today&apos;s Live Metal Rates (Madurai)</div>
        <div style={{ fontSize: 11, color: '#FFE9A8', opacity: 0.9 }}>
          {goldUpdatedAt ? `Last updated: ${formatDateTime(goldUpdatedAt)}` : 'Set today’s rate below'}
          {msg && <span style={{ marginLeft: 10, color: '#8fd19e', fontWeight: 700 }}>✓ {msg}</span>}
        </div>
      </div>

      <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
        <div className="ljw-rate-chip">
          <span style={{ fontSize: 12, fontWeight: 700, color: '#E4C567' }}>22K Gold/g ₹</span>
          <input
            type="number"
            step="0.01"
            value={goldInput}
            onChange={(e) => setGoldInput(e.target.value)}
            placeholder="Gold rate"
          />
          <button type="button" className="ljw-btn ljw-btn-gold" style={{ padding: '5px 10px', fontSize: 12 }} onClick={() => handleSave('gold', goldInput)}>
            Save
          </button>
        </div>

        <div className="ljw-rate-chip">
          <span style={{ fontSize: 12, fontWeight: 700, color: '#e2e8f0' }}>Silver/g ₹</span>
          <input
            type="number"
            step="0.01"
            value={silverInput}
            onChange={(e) => setSilverInput(e.target.value)}
            placeholder="Silver rate"
          />
          <button type="button" className="ljw-btn ljw-btn-gold" style={{ padding: '5px 10px', fontSize: 12 }} onClick={() => handleSave('silver', silverInput)}>
            Save
          </button>
        </div>
      </div>
    </div>
  );
}
