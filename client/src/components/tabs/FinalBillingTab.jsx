import { useEffect, useState } from 'react';
import api from '../../api/client';
import { useRates } from '../../context/RatesContext';
import { calcItemLine, money, weight } from '../../utils/formatters';
import ItemRowBuilder, { createEmptyItem } from '../ItemRowBuilder';
import SuccessPanel from '../SuccessPanel';

export default function FinalBillingTab() {
  const { goldRate } = useRates();
  const [query, setQuery] = useState('');
  const [results, setResults] = useState([]);
  const [loaded, setLoaded] = useState(null);

  const [goldRateFinal, setGoldRateFinal] = useState(goldRate || '');
  const [items, setItems] = useState([createEmptyItem()]);
  const [workChargeMode, setWorkChargeMode] = useState('cash');
  const [workChargeGoldSource, setWorkChargeGoldSource] = useState('old_advance');
  const [workChargePaidDirect, setWorkChargePaidDirect] = useState(false);
  const [discountAmount, setDiscountAmount] = useState('');
  const [excessPaidDirect, setExcessPaidDirect] = useState(false);
  const [excessPaidDirectMode, setExcessPaidDirectMode] = useState('cash');

  const [saving, setSaving] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    if (goldRate && !goldRateFinal) setGoldRateFinal(goldRate);
  }, [goldRate, goldRateFinal]);

  const handleSearch = async (val) => {
    setQuery(val);
    if (val.trim().length < 2) {
      setResults([]);
      return;
    }
    try {
      const res = await api.get('/bills/search', { params: { query: val.trim() } });
      if (res.data?.success) setResults(res.data.bills || []);
    } catch {
      setResults([]);
    }
  };

  const loadBill = async (billId) => {
    try {
      const res = await api.get(`/bills/${billId}`);
      if (res.data?.success) {
        setLoaded(res.data);
        setResults([]);
        setResult(null);
        const b = res.data.bill;
        setGoldRateFinal(b.goldRateFinal || goldRate || '');
        setWorkChargeMode(b.workChargeMode || 'cash');
        setWorkChargeGoldSource(b.workChargeGoldSource || 'old_advance');
        setWorkChargePaidDirect(Boolean(b.workChargePaidDirect));
        setDiscountAmount(b.discountAmount ? String(b.discountAmount) : '');
        setExcessPaidDirect(Boolean(b.excessPaidDirect));
        setExcessPaidDirectMode(b.excessPaidDirectMode || 'cash');

        if (res.data.items?.length > 0) {
          setItems(
            res.data.items.map((it) => ({
              name: it.itemName,
              weight: String(it.itemWeight),
              stone_weight: String(it.stoneWeight || ''),
              wastage_pct: String(it.wastagePct || ''),
              discount_pct: String(it.discountPct || ''),
              work_charge: String(it.workCharge || ''),
              note: it.note || '',
              image_url: it.itemImage || '',
              test_image_url: it.itemTestImage || '',
            }))
          );
        } else {
          setItems([createEmptyItem()]);
        }
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to load bill');
    }
  };

  // Live calculation preview matching server logic
  const gr = Number(goldRateFinal) || 0;
  let tga = 0;
  let twc = 0;
  let tia = 0;
  for (const it of items) {
    const c = calcItemLine(it, gr, workChargeMode);
    tga += c.ga;
    twc += Number(it.work_charge) || 0;
    tia += c.it;
  }

  const bill = loaded?.bill;
  const cashAdvGold = (loaded?.advances || []).reduce((s, a) => s + (Number(a.goldBought) || 0), 0);
  let ag = cashAdvGold + (Number(bill?.net916) || 0) + (Number(bill?.appliedCreditWeight) || 0);

  let wcGoldWt = 0;
  if (workChargeMode === 'gold' && gr > 0 && twc > 0) {
    if (workChargeGoldSource === 'item_gold') {
      wcGoldWt = Math.min(twc / gr, tga / gr);
      tia -= wcGoldWt * gr;
    } else {
      wcGoldWt = Math.min(twc / gr, ag);
      ag -= wcGoldWt;
    }
  }
  const av = ag * gr;
  const wcPaidDirectAmt = workChargeMode === 'cash' && workChargePaidDirect && twc > 0 ? twc : 0;
  const disc = Number(discountAmount) || 0;
  const rawBal = tia - av - disc - wcPaidDirectAmt;

  const handleSaveFinal = async (e) => {
    e.preventDefault();
    if (!bill) return;
    if (gr <= 0) return alert('Gold rate required');
    setSaving(true);
    try {
      const res = await api.post(`/bills/${bill._id}/final`, {
        goldRateFinal: gr,
        items,
        workChargeMode,
        workChargeGoldSource,
        workChargePaidDirect,
        discountAmount: disc,
        excessPaidDirect,
        excessPaidDirectMode,
      });
      if (res.data?.success) setResult(res.data);
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to save final bill');
    } finally {
      setSaving(false);
    }
  };

  if (result) {
    return (
      <SuccessPanel
        result={result}
        type="final"
        onReset={() => {
          setLoaded(null);
          setResult(null);
          setQuery('');
        }}
      />
    );
  }

  return (
    <div>
      <div className="ljw-card">
        <div className="ljw-card-title">🔎 Search Pending Order for Final Billing</div>
        <div className="ljw-field">
          <input
            value={query}
            onChange={(e) => handleSearch(e.target.value)}
            placeholder="Search by Customer Name, Phone, or Bill No..."
          />
        </div>
        {results.length > 0 && (
          <div style={{ marginTop: 10, display: 'grid', gap: 6 }}>
            {results.map((b) => (
              <div
                key={b._id}
                onClick={() => loadBill(b._id)}
                style={{
                  padding: '10px 12px',
                  border: '1px solid #e4c567',
                  borderRadius: 8,
                  cursor: 'pointer',
                  background: '#fbf8ef',
                  display: 'flex',
                  justifyContent: 'space-between',
                }}
              >
                <span><strong>{b.billNo}</strong> — {b.customerName}</span>
                <span>Old 916: {weight(b.net916)} · Adv: {money(b.advanceTotal)}</span>
              </div>
            ))}
          </div>
        )}
      </div>

      {bill && (
        <form onSubmit={handleSaveFinal}>
          <div className="ljw-card">
            <div className="ljw-card-title">
              <span>📋 {bill.billNo} — {bill.customerName}</span>
              <span style={{ fontSize: 12, color: '#666' }}>
                Old 916: {weight(bill.net916)} · Adv Gold: {weight(cashAdvGold)}
                {bill.appliedCreditWeight > 0 && ` · Credit: ${weight(bill.appliedCreditWeight)}`}
              </span>
            </div>

            <div className="ljw-grid-3" style={{ marginBottom: 14 }}>
              <div className="ljw-field">
                <label>Final Gold Rate (₹/g) *</label>
                <input
                  type="number"
                  step="0.01"
                  required
                  value={goldRateFinal}
                  onChange={(e) => setGoldRateFinal(e.target.value)}
                />
              </div>
              <div className="ljw-field">
                <label>Work Charge Mode</label>
                <select value={workChargeMode} onChange={(e) => setWorkChargeMode(e.target.value)}>
                  <option value="cash">Cash / UPI (Added to Bill)</option>
                  <option value="gold">Deduct as Gold Weight</option>
                </select>
              </div>
              {workChargeMode === 'gold' ? (
                <div className="ljw-field">
                  <label>Deduct Work Charge Gold From</label>
                  <select value={workChargeGoldSource} onChange={(e) => setWorkChargeGoldSource(e.target.value)}>
                    <option value="old_advance">Old Gold + Advance Gold</option>
                    <option value="item_gold">Finished Item Gold</option>
                  </select>
                </div>
              ) : (
                <div className="ljw-field" style={{ display: 'flex', alignItems: 'center', paddingTop: 20 }}>
                  <label style={{ display: 'flex', alignItems: 'center', gap: 6, margin: 0, cursor: 'pointer' }}>
                    <input
                      type="checkbox"
                      checked={workChargePaidDirect}
                      onChange={(e) => setWorkChargePaidDirect(e.target.checked)}
                      style={{ width: 'auto' }}
                    />
                    Work Charge Paid Direct
                  </label>
                </div>
              )}
            </div>

            <ItemRowBuilder items={items} setItems={setItems} goldRate={gr} wcMode={workChargeMode} />

            <div className="ljw-grid-3" style={{ marginTop: 14 }}>
              <div className="ljw-field">
                <label>Extra Discount (₹)</label>
                <input
                  type="number"
                  step="0.01"
                  value={discountAmount}
                  onChange={(e) => setDiscountAmount(e.target.value)}
                  placeholder="0"
                />
              </div>
              {rawBal < 0 && (
                <>
                  <div className="ljw-field" style={{ display: 'flex', alignItems: 'center', paddingTop: 20 }}>
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, margin: 0, cursor: 'pointer' }}>
                      <input
                        type="checkbox"
                        checked={excessPaidDirect}
                        onChange={(e) => setExcessPaidDirect(e.target.checked)}
                        style={{ width: 'auto' }}
                      />
                      Excess Paid Direct to Customer
                    </label>
                  </div>
                  {excessPaidDirect && (
                    <div className="ljw-field">
                      <label>Excess Handover Mode</label>
                      <select value={excessPaidDirectMode} onChange={(e) => setExcessPaidDirectMode(e.target.value)}>
                        <option value="cash">Cash / UPI</option>
                        <option value="gold">Physical Gold</option>
                      </select>
                    </div>
                  )}
                </>
              )}
            </div>
          </div>

          <div className="ljw-summary-box" style={{ marginBottom: 14 }}>
            <div className="ljw-summary-row">
              <span>Grand Total (New Items)</span>
              <strong>{money(tia)}</strong>
            </div>
            {workChargeMode === 'gold' && wcGoldWt > 0 && (
              <div className="ljw-summary-row">
                <span>Work Charge Recovered as Gold</span>
                <strong>{weight(wcGoldWt)}</strong>
              </div>
            )}
            <div className="ljw-summary-row">
              <span>Old Gold + Advances + Credit Value Today ({weight(ag)})</span>
              <strong>- {money(av)}</strong>
            </div>
            <div className="ljw-summary-row total">
              <span>{rawBal >= 0 ? 'Balance to Collect' : 'Excess (Gold Credit / Return)'}</span>
              <strong>{money(Math.abs(rawBal))}</strong>
            </div>
          </div>

          <button type="submit" className="ljw-btn ljw-btn-primary" disabled={saving} style={{ fontSize: 15, padding: '12px 24px' }}>
            {saving ? 'Saving Final Bill...' : '💍 Save Final Bill'}
          </button>
        </form>
      )}
    </div>
  );
}
