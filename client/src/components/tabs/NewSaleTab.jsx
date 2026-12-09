import { useEffect, useState } from 'react';
import api from '../../api/client';
import { useRates } from '../../context/RatesContext';
import { calcItemLine, money, todayISO, weight } from '../../utils/formatters';
import ImageUploadField from '../ImageUploadField';
import ItemRowBuilder, { createEmptyItem } from '../ItemRowBuilder';
import SuccessPanel from '../SuccessPanel';

export default function NewSaleTab() {
  const { goldRate } = useRates();
  const [custName, setCustName] = useState('');
  const [custPhone, setCustPhone] = useState('');
  const [custVillage, setCustVillage] = useState('');
  const [billDate, setBillDate] = useState(todayISO());
  const [saleRate, setSaleRate] = useState(goldRate || '');

  const [items, setItems] = useState([createEmptyItem()]);
  const [amountReceived, setAmountReceived] = useState('');
  const [discountAmount, setDiscountAmount] = useState('');
  const [paymentMode, setPaymentMode] = useState('Cash');
  const [paymentRefNumber, setPaymentRefNumber] = useState('');
  const [paymentProofImage, setPaymentProofImage] = useState('');

  const [workChargeMode, setWorkChargeMode] = useState('cash');
  const [workChargeGoldSource, setWorkChargeGoldSource] = useState('old_advance');
  const [workChargePaidDirect, setWorkChargePaidDirect] = useState(false);

  const [custLookup, setCustLookup] = useState(null);
  const [applyCreditId, setApplyCreditId] = useState('');
  const [applyCreditWeight, setApplyCreditWeight] = useState('');

  const [excessPaidDirect, setExcessPaidDirect] = useState(false);
  const [excessPaidDirectMode, setExcessPaidDirectMode] = useState('cash');

  const [saving, setSaving] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    if (goldRate && !saleRate) setSaleRate(goldRate);
  }, [goldRate, saleRate]);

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

  const gr = Number(saleRate) || 0;
  const effectiveWcMode =
    workChargeMode === 'gold' &&
    (workChargeGoldSource === 'item_gold' || (applyCreditId && Number(applyCreditWeight) > 0))
      ? 'gold'
      : 'cash';

  let tga = 0;
  let twc = 0;
  let tia = 0;
  for (const it of items) {
    const c = calcItemLine(it, gr, effectiveWcMode);
    tga += c.ga;
    twc += Number(it.work_charge) || 0;
    tia += c.it;
  }

  let appliedCreditWt = applyCreditId ? Number(applyCreditWeight) || 0 : 0;
  let appliedCreditVal = appliedCreditWt * gr;
  if (effectiveWcMode === 'gold' && gr > 0 && twc > 0) {
    if (workChargeGoldSource === 'item_gold') {
      const wcWt = Math.min(twc / gr, tga / gr);
      tia -= wcWt * gr;
    } else if (appliedCreditWt > 0) {
      const wcWt = Math.min(twc / gr, appliedCreditWt);
      appliedCreditVal -= wcWt * gr;
    }
  }

  const wcPaidDirectAmt = effectiveWcMode === 'cash' && workChargePaidDirect && twc > 0 ? twc : 0;
  const amtRec = Number(amountReceived) || 0;
  const disc = Number(discountAmount) || 0;
  const rawBal = tia - amtRec - appliedCreditVal - disc - wcPaidDirectAmt;

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!custName.trim()) return alert('Customer name required');
    if (gr <= 0) return alert('Gold rate required');
    setSaving(true);
    try {
      const res = await api.post('/bills/direct', {
        custName,
        custPhone: custPhone.replace(/\D/g, ''),
        custVillage,
        billDate,
        goldRate: gr,
        items,
        amountReceived: amtRec,
        discountAmount: disc,
        paymentMode,
        paymentRefNumber,
        paymentProofImage,
        workChargeMode,
        workChargeGoldSource,
        workChargePaidDirect,
        applyCreditId: applyCreditId || null,
        applyCreditWeight: appliedCreditWt,
        excessPaidDirect,
        excessPaidDirectMode,
      });
      if (res.data?.success) setResult(res.data);
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to save sale bill');
    } finally {
      setSaving(false);
    }
  };

  if (result) {
    return (
      <SuccessPanel
        result={result}
        type="direct"
        onReset={() => {
          setCustName('');
          setCustPhone('');
          setCustVillage('');
          setItems([createEmptyItem()]);
          setAmountReceived('');
          setDiscountAmount('');
          setApplyCreditId('');
          setApplyCreditWeight('');
          setResult(null);
        }}
      />
    );
  }

  return (
    <form onSubmit={handleSubmit}>
      <div className="ljw-card">
        <div className="ljw-card-title">💎 New Direct Sale (Cash → Multi-Item)</div>
        <div className="ljw-grid-3">
          <div className="ljw-field">
            <label>Customer Name *</label>
            <input value={custName} onChange={(e) => setCustName(e.target.value)} required />
          </div>
          <div className="ljw-field">
            <label>Phone (10 digits)</label>
            <input value={custPhone} onChange={(e) => setCustPhone(e.target.value)} maxLength={10} />
          </div>
          <div className="ljw-field">
            <label>Village / Town</label>
            <input value={custVillage} onChange={(e) => setCustVillage(e.target.value)} />
          </div>
          <div className="ljw-field">
            <label>Bill Date</label>
            <input type="date" value={billDate} onChange={(e) => setBillDate(e.target.value)} />
          </div>
          <div className="ljw-field">
            <label>Gold Rate (₹/g) *</label>
            <input type="number" step="0.01" required value={saleRate} onChange={(e) => setSaleRate(e.target.value)} />
          </div>
        </div>

        {custLookup?.gold_credits?.length > 0 && (
          <div className="ljw-alert ljw-alert-warn" style={{ marginTop: 12 }}>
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
        <div className="ljw-card-title">💍 Jewellery Items</div>
        <div className="ljw-grid-3" style={{ marginBottom: 12 }}>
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
                <option value="old_advance">Applied Gold Credit</option>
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

        <ItemRowBuilder items={items} setItems={setItems} goldRate={gr} wcMode={effectiveWcMode} />
      </div>

      <div className="ljw-card">
        <div className="ljw-card-title">💵 Payment & Settlement</div>
        <div className="ljw-grid-4">
          <div className="ljw-field">
            <label>Amount Received (₹)</label>
            <input type="number" step="0.01" value={amountReceived} onChange={(e) => setAmountReceived(e.target.value)} />
          </div>
          <div className="ljw-field">
            <label>Discount (₹)</label>
            <input type="number" step="0.01" value={discountAmount} onChange={(e) => setDiscountAmount(e.target.value)} />
          </div>
          <div className="ljw-field">
            <label>Payment Mode</label>
            <select value={paymentMode} onChange={(e) => setPaymentMode(e.target.value)}>
              <option value="Cash">Cash</option>
              <option value="UPI">UPI</option>
              <option value="Bank Transfer">Bank Transfer</option>
              <option value="Card">Card</option>
            </select>
          </div>
          <div className="ljw-field">
            <label>Ref Number</label>
            <input value={paymentRefNumber} onChange={(e) => setPaymentRefNumber(e.target.value)} />
          </div>
        </div>
        <div className="ljw-grid-2" style={{ marginTop: 10 }}>
          <ImageUploadField label="Payment Proof" value={paymentProofImage} onChange={setPaymentProofImage} />
          {rawBal < 0 && (
            <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
              <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: 13, fontWeight: 600 }}>
                <input
                  type="checkbox"
                  checked={excessPaidDirect}
                  onChange={(e) => setExcessPaidDirect(e.target.checked)}
                />
                Excess Paid Direct
              </label>
              {excessPaidDirect && (
                <select value={excessPaidDirectMode} onChange={(e) => setExcessPaidDirectMode(e.target.value)}>
                  <option value="cash">Cash / UPI</option>
                  <option value="gold">Physical Gold</option>
                </select>
              )}
            </div>
          )}
        </div>
      </div>

      <div className="ljw-summary-box" style={{ marginBottom: 14 }}>
        <div className="ljw-summary-row">
          <span>Grand Total</span>
          <strong>{money(tia)}</strong>
        </div>
        <div className="ljw-summary-row">
          <span>Amount Received + Credit + Discount</span>
          <strong>- {money(amtRec + appliedCreditVal + disc + wcPaidDirectAmt)}</strong>
        </div>
        <div className="ljw-summary-row total">
          <span>{rawBal >= 0 ? 'Balance Pending' : 'Excess (Gold Credit / Return)'}</span>
          <strong>{money(Math.abs(rawBal))}</strong>
        </div>
      </div>

      <button type="submit" className="ljw-btn ljw-btn-primary" disabled={saving} style={{ fontSize: 15, padding: '12px 24px' }}>
        {saving ? 'Saving Sale...' : '💎 Save Direct Sale Bill'}
      </button>
    </form>
  );
}
