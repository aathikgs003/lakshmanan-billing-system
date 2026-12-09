import { useCallback, useEffect, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { QRCodeSVG } from 'qrcode.react';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import ReceiptHeader from '../components/ReceiptHeader';
import ImageUploadField from '../components/ImageUploadField';
import { ORDER_STATUSES, formatDateTime, money, numToWordsINR, todayISO, weight } from '../utils/formatters';

export default function BillViewPage() {
  const { id } = useParams();
  const [searchParams] = useSearchParams();
  const viewType = searchParams.get('type') || 'full';
  const { isStaff } = useAuth();

  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  // Staff balance payment form
  const [bpAmount, setBpAmount] = useState('');
  const [bpDiscount, setBpDiscount] = useState('');
  const [bpDate, setBpDate] = useState(todayISO());
  const [bpMode, setBpMode] = useState('Cash');
  const [bpRef, setBpRef] = useState('');
  const [bpProof, setBpProof] = useState('');
  const [bpNote, setBpNote] = useState('');
  const [savingBp, setSavingBp] = useState(false);

  // Staff gold credit return form
  const [gcReturnWt, setGcReturnWt] = useState('');
  const [gcReturnMode, setGcReturnMode] = useState('cash');

  const loadBill = useCallback(async () => {
    try {
      const res = await api.get(`/bills/${id}`);
      if (res.data?.success) setData(res.data);
    } catch (err) {
      setError(err.response?.data?.msg || 'Bill not found');
    }
  }, [id]);

  useEffect(() => {
    loadBill();
  }, [loadBill]);

  if (error) return <div className="ljw-container"><div className="ljw-alert ljw-alert-error">{error}</div></div>;
  if (!data) return <div className="ljw-container">Loading bill...</div>;

  const { bill, advances, items, balancePayments, goldCredit } = data;
  const pageUrl = `${window.location.origin}/bill/${bill._id}`;
  const st = ORDER_STATUSES[bill.orderStatus] || ORDER_STATUSES.received;

  const handleMarkDelivered = async () => {
    try {
      const res = await api.post(`/bills/${bill._id}/deliver`);
      if (res.data?.success) {
        alert(res.data.msg);
        loadBill();
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed');
    }
  };

  const handleAddBalancePayment = async (e) => {
    e.preventDefault();
    setSavingBp(true);
    try {
      const res = await api.post('/balance-payments', {
        bill_id: bill._id,
        amount: Number(bpAmount) || 0,
        discountAmount: Number(bpDiscount) || 0,
        paymentDate: bpDate,
        paymentMode: bpMode,
        paymentRefNumber: bpRef,
        paymentProofImage: bpProof,
        note: bpNote,
      });
      if (res.data?.success) {
        setBpAmount('');
        setBpDiscount('');
        setBpRef('');
        setBpProof('');
        setBpNote('');
        loadBill();
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to record payment');
    } finally {
      setSavingBp(false);
    }
  };

  const handleDeleteBalancePayment = async (payId) => {
    if (!window.confirm('Delete this balance payment?')) return;
    try {
      await api.delete(`/balance-payments/${payId}`);
      loadBill();
    } catch (err) {
      alert(err.response?.data?.msg || 'Delete failed');
    }
  };

  const handleReturnGoldCredit = async () => {
    if (!goldCredit) return;
    const w = Number(gcReturnWt) || 0;
    if (w <= 0 || w > goldCredit.remainingWeight + 0.0009) {
      return alert(`Enter valid weight (max ${goldCredit.remainingWeight.toFixed(3)} g)`);
    }
    try {
      await api.post(`/gold-credits/${goldCredit._id}/return`, { weight: w, mode: gcReturnMode });
      setGcReturnWt('');
      loadBill();
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to return gold credit');
    }
  };

  const shareWA = () => {
    const text = `*Lakshmanan Jewel Works*\nBill No: *${bill.billNo}*\nCustomer: *${bill.customerName}*\nTotal: *${money(bill.grandTotal)}*\nBalance: *${money(bill.balanceAmount)}*\nView Bill: ${pageUrl}`;
    window.open(`https://wa.me/?text=${encodeURIComponent(text)}`, '_blank');
  };

  // ORDER TAG VIEW
  if (viewType === 'tag') {
    return (
      <div className="ljw-container" style={{ maxWidth: 380 }}>
        <div className="rcpt-actions no-print">
          <button type="button" className="ljw-btn ljw-btn-primary" onClick={() => window.print()}>🖨️ Print Tag</button>
          <Link to={`/bill/${bill._id}`} className="ljw-btn ljw-btn-outline">Full Bill</Link>
        </div>
        <div className="ljw-card" style={{ border: '2px solid #6E1423', textAlign: 'center' }}>
          <div style={{ fontWeight: 800, color: '#6E1423', fontSize: 16 }}>லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</div>
          <div style={{ fontSize: 12, color: '#666', marginBottom: 8 }}>ORDER TAG · {bill.billNo}</div>
          <QRCodeSVG value={pageUrl} size={110} />
          <div style={{ marginTop: 10, fontSize: 13 }}>
            <div><strong>{bill.customerName}</strong> ({bill.customerPhone || '—'})</div>
            <div>Old 916: <strong>{weight(bill.net916)}</strong></div>
            {bill.expectedDelivery && <div>Delivery: <strong>{bill.expectedDelivery}</strong></div>}
          </div>
        </div>
      </div>
    );
  }

  // OLD GOLD RECEIPT VIEW
  if (viewType === 'receipt') {
    return (
      <div>
        <div className="rcpt-actions no-print">
          <button type="button" className="ljw-btn ljw-btn-primary" onClick={() => window.print()}>🖨️ Print Receipt</button>
          <button type="button" className="ljw-btn ljw-btn-emerald" onClick={shareWA}>💬 WhatsApp</button>
          <Link to={`/bill/${bill._id}`} className="ljw-btn ljw-btn-outline">Full Bill</Link>
        </div>
        <div className="rcpt-wrap">
          <ReceiptHeader />
          <div className="rcpt-title-bar">📥 Old Gold Deposit Receipt / பழைய தங்கம் ரசீது</div>
          <div style={{ padding: 20 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10, marginBottom: 14 }}>
              <div>
                <div>Bill No: <strong>{bill.billNo}</strong></div>
                <div>Date: <strong>{bill.billDate}</strong></div>
                <div>Customer: <strong>{bill.customerName}</strong> ({bill.customerPhone || '—'})</div>
                <div>Village: <strong>{bill.customerVillage || '—'}</strong></div>
              </div>
              <QRCodeSVG value={pageUrl} size={78} />
            </div>

            <table className="ljw-table">
              <tbody>
                <tr><td>Old Gold Weight Received</td><td className="mono">{weight(bill.oldWeight)}</td></tr>
                <tr><td>Purity (%)</td><td className="mono">{Number(bill.oldPurity).toFixed(2)}%</td></tr>
                <tr><td>Pure Gold Weight</td><td className="mono">{weight(bill.pureWeight)}</td></tr>
                <tr><td>916 Equivalent Weight</td><td className="mono">{weight(bill.weight916)}</td></tr>
                <tr><td>Stone Weight Deducted</td><td className="mono">{weight(bill.stoneWeight)}</td></tr>
                <tr style={{ background: '#fbf3d9', fontWeight: 800 }}>
                  <td>Net 916 Gold Weight</td>
                  <td className="mono">{weight(bill.net916)}</td>
                </tr>
              </tbody>
            </table>

            {advances.length > 0 && (
              <div style={{ marginTop: 16 }}>
                <strong style={{ color: '#6E1423' }}>💰 Initial Advances</strong>
                <table className="ljw-table" style={{ marginTop: 6 }}>
                  <thead>
                    <tr><th>Receipt</th><th>Date</th><th>Mode</th><th style={{ textAlign: 'right' }}>Amount</th><th style={{ textAlign: 'right' }}>Gold</th></tr>
                  </thead>
                  <tbody>
                    {advances.map((a) => (
                      <tr key={a._id}>
                        <td>{a.receiptNo}</td>
                        <td>{a.advDate}</td>
                        <td>{a.paymentMode}</td>
                        <td className="mono">{money(a.advAmount)}</td>
                        <td className="mono">{weight(a.goldBought)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </div>
      </div>
    );
  }

  // FULL BILL VIEW
  return (
    <div>
      <div className="rcpt-actions no-print">
        <button type="button" className="ljw-btn ljw-btn-primary" onClick={() => window.print()}>🖨️ Print / Save PDF</button>
        <button type="button" className="ljw-btn ljw-btn-emerald" onClick={shareWA}>💬 WhatsApp</button>
        <Link to={`/bill/${bill._id}?type=receipt`} className="ljw-btn ljw-btn-outline">📥 Old Gold Receipt</Link>
        <Link to={`/bill/${bill._id}?type=tag`} className="ljw-btn ljw-btn-outline">🏷️ Order Tag</Link>
        {isStaff && !['delivered', 'settled'].includes(bill.orderStatus) && (
          <button type="button" className="ljw-btn ljw-btn-gold" onClick={handleMarkDelivered}>
            🎉 Mark Delivered
          </button>
        )}
      </div>

      <div className="rcpt-wrap">
        <ReceiptHeader />
        <div className="rcpt-title-bar">
          {bill.billPhase === 'direct' ? '💎 Direct Sale Invoice' : '💍 Jewellery Final Bill & Order Summary'}
        </div>

        <div style={{ padding: 20 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', flexWrap: 'wrap', gap: 12, marginBottom: 14 }}>
            <div>
              <div style={{ fontSize: 15 }}>Bill No: <strong>{bill.billNo}</strong></div>
              <div>Date: <strong>{bill.finalBillDate || bill.billDate}</strong></div>
              <div style={{ marginTop: 6 }}>
                <span className="ljw-pill" style={{ background: st.color }}>{st.icon} {st.label}</span>
              </div>
              {bill.deliveredAt && (
                <div style={{ fontSize: 12, color: '#1F4B3F', marginTop: 4 }}>
                  Delivered: {formatDateTime(bill.deliveredAt)}
                  {bill.settledAt && ` · Settled: ${formatDateTime(bill.settledAt)}`}
                </div>
              )}
            </div>
            <QRCodeSVG value={pageUrl} size={82} />
          </div>

          <div className="ljw-card" style={{ background: '#fbf3d9' }}>
            <div><strong>Customer:</strong> {bill.customerName} · <strong>Phone:</strong> {bill.customerPhone || '—'}</div>
            <div><strong>Village:</strong> {bill.customerVillage || '—'}</div>
          </div>

          {bill.billPhase !== 'direct' && (
            <div style={{ marginBottom: 14, fontSize: 13 }}>
              <strong>Old Gold (Net 916):</strong> {weight(bill.net916)} ·{' '}
              <strong>Advances:</strong> {money(bill.advanceTotal)} ({weight(bill.advanceGoldWeight)})
              {bill.appliedCreditWeight > 0 && (
                <> · <strong>Applied Gold Credit:</strong> {weight(bill.appliedCreditWeight)}</>
              )}
            </div>
          )}

          {advances.length > 0 && (
            <div style={{ marginBottom: 16 }}>
              <strong style={{ color: '#6E1423' }}>💰 Advance Payments</strong>
              <table className="ljw-table" style={{ marginTop: 6 }}>
                <thead>
                  <tr>
                    <th>Receipt</th>
                    <th>Date</th>
                    <th>Mode</th>
                    <th style={{ textAlign: 'right' }}>Amount</th>
                    <th style={{ textAlign: 'right' }}>Rate</th>
                    <th style={{ textAlign: 'right' }}>Gold (g)</th>
                  </tr>
                </thead>
                <tbody>
                  {advances.map((a) => (
                    <tr key={a._id}>
                      <td>
                        <Link to={`/advance/${a._id}`} target="_blank" style={{ color: '#1F4B3F', fontWeight: 600 }}>
                          {a.receiptNo}
                        </Link>
                      </td>
                      <td>{a.advDate}</td>
                      <td>{a.paymentMode}</td>
                      <td className="mono">{money(a.advAmount)}</td>
                      <td className="mono">{money(a.advRate)}</td>
                      <td className="mono">{weight(a.goldBought)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {items.length > 0 && (
            <table className="ljw-table" style={{ marginBottom: 16 }}>
              <thead>
                <tr>
                  <th>Item</th>
                  <th style={{ textAlign: 'right' }}>Gross</th>
                  <th style={{ textAlign: 'right' }}>Stone</th>
                  <th style={{ textAlign: 'right' }}>Wastage</th>
                  <th style={{ textAlign: 'right' }}>Final Wt</th>
                  <th style={{ textAlign: 'right' }}>Work Chg</th>
                  <th style={{ textAlign: 'right' }}>Total</th>
                </tr>
              </thead>
              <tbody>
                {items.map((it) => (
                  <tr key={it._id}>
                    <td>
                      <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        {it.itemImage && (
                          <a href={it.itemImage} target="_blank" rel="noreferrer">
                            <img src={it.itemImage} alt={it.itemName} style={{ width: 38, height: 38, objectFit: 'cover', borderRadius: 6 }} />
                          </a>
                        )}
                        {it.itemTestImage && (
                          <a href={it.itemTestImage} target="_blank" rel="noreferrer" title="Test Image">
                            <img src={it.itemTestImage} alt="Test" style={{ width: 38, height: 38, objectFit: 'cover', borderRadius: 6, border: '1px solid #1F4B3F' }} />
                          </a>
                        )}
                        <div>
                          <strong>{it.itemName}</strong>
                          {it.note && <div style={{ fontSize: 11, color: '#666' }}>{it.note}</div>}
                        </div>
                      </div>
                    </td>
                    <td className="mono">{weight(it.itemWeight)}</td>
                    <td className="mono">{weight(it.stoneWeight)}</td>
                    <td className="mono">{weight(it.wastageWeight)}</td>
                    <td className="mono">{weight(it.finalWeight)}</td>
                    <td className="mono">{money(it.workCharge)}</td>
                    <td className="mono">{money(it.itemTotal)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}

          <div className="ljw-summary-box">
            <div className="ljw-summary-row">
              <span>Gold Rate Applied</span>
              <strong>{money(bill.goldRateFinal)} /g</strong>
            </div>
            <div className="ljw-summary-row">
              <span>Grand Total</span>
              <strong>{money(bill.grandTotal)}</strong>
            </div>
            {bill.workChargeMode === 'gold' && bill.workChargeGoldWeight > 0 && (
              <div className="ljw-summary-row">
                <span>Work Charge Recovered as Gold ({bill.workChargeGoldSource === 'item_gold' ? 'From Item Gold' : 'From Old/Advance Gold'})</span>
                <strong>{weight(bill.workChargeGoldWeight)}</strong>
              </div>
            )}
            {bill.workChargePaidDirect && bill.workChargePaidDirectAmount > 0 && (
              <div className="ljw-summary-row">
                <span>Work Charge Paid Direct</span>
                <strong>- {money(bill.workChargePaidDirectAmount)}</strong>
              </div>
            )}
            <div className="ljw-summary-row">
              <span>{bill.billPhase === 'direct' ? 'Amount Received + Applied Credit' : 'Advance / Old Gold Value Today'}</span>
              <strong>- {money(bill.advanceValueToday)}</strong>
            </div>
            {bill.discountAmount > 0 && (
              <div className="ljw-summary-row">
                <span>Discount</span>
                <strong>- {money(bill.discountAmount)}</strong>
              </div>
            )}
            {bill.excessPaidDirect && bill.excessPaidDirectAmount > 0 && (
              <div className="ljw-summary-row">
                <span>Excess Paid Direct ({bill.excessPaidDirectMode === 'gold' ? 'Physical Gold' : 'Cash/UPI'})</span>
                <strong>{money(bill.excessPaidDirectAmount)}</strong>
              </div>
            )}
            <div className="ljw-summary-row total">
              <span>{bill.balanceAmount >= 0 ? 'Balance Amount' : 'Excess Credit'}</span>
              <strong>{money(Math.abs(bill.balanceAmount))}</strong>
            </div>
            <div style={{ fontSize: 11.5, color: '#FFE9A8', marginTop: 6 }}>
              In Words: {numToWordsINR(Math.abs(bill.grandTotal))}
            </div>
          </div>

          {balancePayments.length > 0 && (
            <div style={{ marginTop: 16 }}>
              <strong style={{ color: '#6E1423' }}>💵 Post-Delivery Balance Payments</strong>
              <table className="ljw-table" style={{ marginTop: 6 }}>
                <thead>
                  <tr><th>Receipt</th><th>Date</th><th>Mode</th><th style={{ textAlign: 'right' }}>Paid</th><th style={{ textAlign: 'right' }}>Discount</th>{isStaff && <th className="no-print">Action</th>}</tr>
                </thead>
                <tbody>
                  {balancePayments.map((bp) => (
                    <tr key={bp._id}>
                      <td>{bp.receiptNo}</td>
                      <td>{bp.paymentDate}</td>
                      <td>{bp.paymentMode}</td>
                      <td className="mono">{money(bp.amount)}</td>
                      <td className="mono">{money(bp.discountAmount)}</td>
                      {isStaff && (
                        <td className="no-print">
                          <button type="button" className="ljw-btn ljw-btn-danger" style={{ padding: '2px 8px', fontSize: 11 }} onClick={() => handleDeleteBalancePayment(bp._id)}>
                            🗑
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {isStaff && bill.balanceAmount > 0.004 && (
            <form onSubmit={handleAddBalancePayment} className="ljw-card no-print" style={{ marginTop: 16, background: '#fbf8ef' }}>
              <div className="ljw-card-title">💰 Record Balance Collection</div>
              <div className="ljw-grid-4">
                <div className="ljw-field"><label>Date</label><input type="date" value={bpDate} onChange={(e) => setBpDate(e.target.value)} /></div>
                <div className="ljw-field"><label>Amount (₹)</label><input type="number" step="0.01" value={bpAmount} onChange={(e) => setBpAmount(e.target.value)} /></div>
                <div className="ljw-field"><label>Discount (₹)</label><input type="number" step="0.01" value={bpDiscount} onChange={(e) => setBpDiscount(e.target.value)} /></div>
                <div className="ljw-field">
                  <label>Mode</label>
                  <select value={bpMode} onChange={(e) => setBpMode(e.target.value)}>
                    <option value="Cash">Cash</option><option value="UPI">UPI</option><option value="Bank Transfer">Bank Transfer</option>
                  </select>
                </div>
                <div className="ljw-field"><label>Ref No</label><input value={bpRef} onChange={(e) => setBpRef(e.target.value)} /></div>
                <div className="ljw-field"><label>Note</label><input value={bpNote} onChange={(e) => setBpNote(e.target.value)} /></div>
                <ImageUploadField label="Proof" value={bpProof} onChange={setBpProof} />
              </div>
              <button type="submit" className="ljw-btn ljw-btn-emerald" disabled={savingBp} style={{ marginTop: 10 }}>
                {savingBp ? 'Saving...' : '✅ Record Balance Payment'}
              </button>
            </form>
          )}

          {isStaff && goldCredit && goldCredit.remainingWeight > 0.0009 && (
            <div className="ljw-card no-print" style={{ marginTop: 16, background: '#fbf3d9' }}>
              <div className="ljw-card-title">🪙 Return Remaining Gold Credit ({weight(goldCredit.remainingWeight)})</div>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                <input
                  type="number"
                  step="0.001"
                  max={goldCredit.remainingWeight}
                  placeholder="Weight (g)"
                  value={gcReturnWt}
                  onChange={(e) => setGcReturnWt(e.target.value)}
                  style={{ width: 140, padding: '6px 10px', borderRadius: 6, border: '1px solid #E4C567' }}
                />
                <select value={gcReturnMode} onChange={(e) => setGcReturnMode(e.target.value)} style={{ padding: '6px 10px', borderRadius: 6 }}>
                  <option value="cash">💵 Cash</option>
                  <option value="gold">🪙 Physical Gold</option>
                </select>
                <button type="button" className="ljw-btn ljw-btn-emerald" onClick={handleReturnGoldCredit}>
                  ↩️ Return to Customer
                </button>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
