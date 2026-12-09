import { useEffect, useState } from 'react';
import api from '../../api/client';
import { useRates } from '../../context/RatesContext';
import { money, todayISO, weight } from '../../utils/formatters';
import ImageUploadField from '../ImageUploadField';
import SuccessPanel from '../SuccessPanel';

const emptyAdv = (rate) => ({
  date: todayISO(),
  amount: '',
  rate: rate || '',
  payment_mode: 'Cash',
  payment_ref_number: '',
  payment_proof_image: '',
  note: '',
});

export default function NewBillTab() {
  const { goldRate } = useRates();
  const [custName, setCustName] = useState('');
  const [custPhone, setCustPhone] = useState('');
  const [custVillage, setCustVillage] = useState('');
  const [billDate, setBillDate] = useState(todayISO());
  const [expectedDelivery, setExpectedDelivery] = useState('');

  const [oldWeight, setOldWeight] = useState('');
  const [oldPurity, setOldPurity] = useState('91.6');
  const [stoneWeight, setStoneWeight] = useState('');

  const [advances, setAdvances] = useState([]);
  const [custLookup, setCustLookup] = useState(null);
  const [applyCreditId, setApplyCreditId] = useState('');
  const [applyCreditWeight, setApplyCreditWeight] = useState('');

  const [saving, setSaving] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    const clean = custPhone.replace(/\D/g, '');
    if (clean.length === 10) {
      api
        .get('/customers/lookup', { params: { phone: clean } })
        .then((res) => setCustLookup(res.data))
        .catch(() => setCustLookup(null));
    } else {
      setCustLookup(null);
      setApplyCreditId('');
      setApplyCreditWeight('');
    }
  }, [custPhone]);

  const ow = Number(oldWeight) || 0;
  const op = Number(oldPurity) || 0;
  const sw = Number(stoneWeight) || 0;
  const pw = ow * (op / 100);
  const w916 = pw > 0 ? pw / 0.916 : 0;
  const net916 = w916 - sw;

  const advTotal = advances.reduce((s, a) => s + (Number(a.amount) || 0), 0);
  const advGold = advances.reduce((s, a) => {
    const r = Number(a.rate) || 0;
    return s + (r > 0 ? (Number(a.amount) || 0) / r : 0);
  }, 0);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!custName.trim()) return alert('Customer name required');
    setSaving(true);
    try {
      const res = await api.post('/bills/new', {
        custName,
        custPhone: custPhone.replace(/\D/g, ''),
        custVillage,
        billDate,
        expectedDelivery: expectedDelivery || null,
        oldWeight: ow,
        oldPurity: op,
        stoneWeight: sw,
        advances,
        applyCreditId: applyCreditId || null,
        applyCreditWeight: Number(applyCreditWeight) || 0,
      });
      if (res.data?.success) {
        setResult(res.data);
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to save bill');
    } finally {
      setSaving(false);
    }
  };

  const resetForm = () => {
    setCustName('');
    setCustPhone('');
    setCustVillage('');
    setOldWeight('');
    setStoneWeight('');
    setAdvances([]);
    setCustLookup(null);
    setApplyCreditId('');
    setApplyCreditWeight('');
    setResult(null);
  };

  if (result) {
    return <SuccessPanel result={result} type="new_bill" onReset={resetForm} />;
  }

  return (
    <form onSubmit={handleSubmit}>
      <div className="ljw-card">
        <div className="ljw-card-title">👤 Customer Details / வாடிக்கையாளர் விவரம்</div>
        <div className="ljw-grid-3">
          <div className="ljw-field">
            <label>Customer Name *</label>
            <input value={custName} onChange={(e) => setCustName(e.target.value)} required placeholder="Full Name" />
          </div>
          <div className="ljw-field">
            <label>Phone Number (10 digits)</label>
            <input
              value={custPhone}
              onChange={(e) => setCustPhone(e.target.value)}
              maxLength={10}
              placeholder="9876543210"
            />
          </div>
          <div className="ljw-field">
            <label>Village / Town</label>
            <input value={custVillage} onChange={(e) => setCustVillage(e.target.value)} placeholder="Avudayanoor" />
          </div>
          <div className="ljw-field">
            <label>Bill Date</label>
            <input type="date" value={billDate} onChange={(e) => setBillDate(e.target.value)} />
          </div>
          <div className="ljw-field">
            <label>Expected Delivery</label>
            <input type="date" value={expectedDelivery} onChange={(e) => setExpectedDelivery(e.target.value)} />
          </div>
        </div>

        {custLookup?.found && (
          <div className="ljw-alert ljw-alert-info" style={{ marginTop: 12 }}>
            Returning customer: <strong>{custLookup.total_visits}</strong> previous bill(s) · Pending Balance:{' '}
            <strong>{money(custLookup.pending_total)}</strong>
          </div>
        )}

        {custLookup?.gold_credits?.length > 0 && (
          <div className="ljw-alert ljw-alert-warn" style={{ marginTop: 10 }}>
            <strong>🪙 Available Extra Gold Credits:</strong>
            <div className="ljw-grid-2" style={{ marginTop: 8 }}>
              <div className="ljw-field">
                <label>Apply Gold Credit</label>
                <select
                  value={applyCreditId}
                  onChange={(e) => {
                    const id = e.target.value;
                    setApplyCreditId(id);
                    const found = custLookup.gold_credits.find((c) => c.id === id);
                    setApplyCreditWeight(found ? String(found.remainingWeight) : '');
                  }}
                >
                  <option value="">-- None --</option>
                  {custLookup.gold_credits.map((c) => (
                    <option key={c.id} value={c.id}>
                      Bill {c.sourceBillNo}: {weight(c.remainingWeight)} available
                    </option>
                  ))}
                </select>
              </div>
              {applyCreditId && (
                <div className="ljw-field">
                  <label>Weight to Apply (g)</label>
                  <input
                    type="number"
                    step="0.001"
                    value={applyCreditWeight}
                    onChange={(e) => setApplyCreditWeight(e.target.value)}
                  />
                </div>
              )}
            </div>
          </div>
        )}
      </div>

      <div className="ljw-card">
        <div className="ljw-card-title">🪙 Old Gold Exchange / பழைய தங்கம்</div>
        <div className="ljw-grid-3">
          <div className="ljw-field">
            <label>Old Gold Weight (g)</label>
            <input
              type="number"
              step="0.001"
              value={oldWeight}
              onChange={(e) => setOldWeight(e.target.value)}
              placeholder="0.000"
            />
          </div>
          <div className="ljw-field">
            <label>Purity (%)</label>
            <input
              type="number"
              step="0.01"
              value={oldPurity}
              onChange={(e) => setOldPurity(e.target.value)}
              placeholder="91.6"
            />
          </div>
          <div className="ljw-field">
            <label>Stone Weight (g)</label>
            <input
              type="number"
              step="0.001"
              value={stoneWeight}
              onChange={(e) => setStoneWeight(e.target.value)}
              placeholder="0.000"
            />
          </div>
        </div>

        <div className="ljw-summary-box" style={{ marginTop: 12 }}>
          <div className="ljw-summary-row">
            <span>Pure Weight (100%)</span>
            <strong>{weight(pw)}</strong>
          </div>
          <div className="ljw-summary-row">
            <span>916 Equivalent Weight</span>
            <strong>{weight(w916)}</strong>
          </div>
          <div className="ljw-summary-row total">
            <span>Net 916 Gold Weight</span>
            <strong>{weight(net916)}</strong>
          </div>
        </div>
      </div>

      <div className="ljw-card">
        <div className="ljw-card-title">
          <span>💰 Initial Advance Payments (Optional)</span>
          <button
            type="button"
            className="ljw-btn ljw-btn-outline"
            style={{ padding: '5px 10px', fontSize: 12 }}
            onClick={() => setAdvances((prev) => [...prev, emptyAdv(goldRate)])}
          >
            ➕ Add Advance Row
          </button>
        </div>

        {advances.map((adv, idx) => {
          const gb = Number(adv.rate) > 0 ? (Number(adv.amount) || 0) / Number(adv.rate) : 0;
          return (
            <div
              key={idx}
              style={{ border: '1px solid #e4c567', borderRadius: 10, padding: 12, marginBottom: 10, background: '#fffdf7' }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 8 }}>
                <strong>Advance #{idx + 1} (Gold: {weight(gb)})</strong>
                <button
                  type="button"
                  className="ljw-btn ljw-btn-danger"
                  style={{ padding: '3px 8px', fontSize: 11 }}
                  onClick={() => setAdvances((prev) => prev.filter((_, i) => i !== idx))}
                >
                  ✕
                </button>
              </div>
              <div className="ljw-grid-4">
                <div className="ljw-field">
                  <label>Date</label>
                  <input
                    type="date"
                    value={adv.date}
                    onChange={(e) =>
                      setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, date: e.target.value } : r)))
                    }
                  />
                </div>
                <div className="ljw-field">
                  <label>Amount (₹)</label>
                  <input
                    type="number"
                    step="0.01"
                    value={adv.amount}
                    onChange={(e) =>
                      setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, amount: e.target.value } : r)))
                    }
                  />
                </div>
                <div className="ljw-field">
                  <label>Gold Rate (₹/g)</label>
                  <input
                    type="number"
                    step="0.01"
                    value={adv.rate}
                    onChange={(e) =>
                      setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, rate: e.target.value } : r)))
                    }
                  />
                </div>
                <div className="ljw-field">
                  <label>Mode</label>
                  <select
                    value={adv.payment_mode}
                    onChange={(e) =>
                      setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, payment_mode: e.target.value } : r)))
                    }
                  >
                    <option value="Cash">Cash</option>
                    <option value="UPI">UPI</option>
                    <option value="Bank Transfer">Bank Transfer</option>
                    <option value="Card">Card</option>
                  </select>
                </div>
                <div className="ljw-field">
                  <label>Ref No</label>
                  <input
                    value={adv.payment_ref_number}
                    onChange={(e) =>
                      setAdvances((p) =>
                        p.map((r, i) => (i === idx ? { ...r, payment_ref_number: e.target.value } : r))
                      )
                    }
                  />
                </div>
                <div className="ljw-field">
                  <label>Note</label>
                  <input
                    value={adv.note}
                    onChange={(e) =>
                      setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, note: e.target.value } : r)))
                    }
                  />
                </div>
                <ImageUploadField
                  label="Proof"
                  value={adv.payment_proof_image}
                  onChange={(url) =>
                    setAdvances((p) => p.map((r, i) => (i === idx ? { ...r, payment_proof_image: url } : r)))
                  }
                />
              </div>
            </div>
          );
        })}

        {advances.length > 0 && (
          <div style={{ fontSize: 13, fontWeight: 700, color: '#1F4B3F' }}>
            Total Initial Advance: {money(advTotal)} ({weight(advGold)})
          </div>
        )}
      </div>

      <button type="submit" className="ljw-btn ljw-btn-primary" disabled={saving} style={{ fontSize: 15, padding: '12px 24px' }}>
        {saving ? 'Saving...' : '📥 Save Old Gold Receipt & Create Bill'}
      </button>
    </form>
  );
}
