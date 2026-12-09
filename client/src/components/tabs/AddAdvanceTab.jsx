import { useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../../api/client';
import { useRates } from '../../context/RatesContext';
import { money, todayISO, weight } from '../../utils/formatters';
import ImageUploadField from '../ImageUploadField';

export default function AddAdvanceTab() {
  const { goldRate } = useRates();
  const [query, setQuery] = useState('');
  const [results, setResults] = useState([]);
  const [loaded, setLoaded] = useState(null);

  const [editingId, setEditingId] = useState(null);
  const [advDate, setAdvDate] = useState(todayISO());
  const [advAmount, setAdvAmount] = useState('');
  const [advRate, setAdvRate] = useState(goldRate || '');
  const [paymentMode, setPaymentMode] = useState('Cash');
  const [paymentRefNumber, setPaymentRefNumber] = useState('');
  const [paymentProofImage, setPaymentProofImage] = useState('');
  const [advNote, setAdvNote] = useState('');
  const [saving, setSaving] = useState(false);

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
        setAdvRate(goldRate || '');
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to load bill');
    }
  };

  const startEdit = (a) => {
    setEditingId(a._id);
    setAdvDate(a.advDate || todayISO());
    setAdvAmount(String(a.advAmount));
    setAdvRate(String(a.advRate || goldRate || ''));
    setPaymentMode(a.paymentMode || 'Cash');
    setPaymentRefNumber(a.paymentRefNumber || '');
    setPaymentProofImage(a.paymentProofImage || '');
    setAdvNote(a.note || '');
  };

  const resetForm = () => {
    setEditingId(null);
    setAdvDate(todayISO());
    setAdvAmount('');
    setAdvRate(goldRate || '');
    setPaymentMode('Cash');
    setPaymentRefNumber('');
    setPaymentProofImage('');
    setAdvNote('');
  };

  const handleSaveAdvance = async (e) => {
    e.preventDefault();
    if (!loaded?.bill) return;
    setSaving(true);
    try {
      if (editingId) {
        await api.put(`/advances/${editingId}`, {
          advDate,
          advAmount: Number(advAmount),
          advRate: Number(advRate),
          paymentMode,
          paymentRefNumber,
          paymentProofImage,
          advNote,
        });
      } else {
        await api.post('/advances', {
          bill_id: loaded.bill._id,
          advDate,
          advAmount: Number(advAmount),
          advRate: Number(advRate),
          paymentMode,
          paymentRefNumber,
          paymentProofImage,
          advNote,
        });
      }
      resetForm();
      await loadBill(loaded.bill._id);
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to save advance');
    } finally {
      setSaving(false);
    }
  };

  const handleDelete = async (id) => {
    if (!window.confirm('Delete this advance payment?')) return;
    try {
      await api.delete(`/advances/${id}`);
      await loadBill(loaded.bill._id);
    } catch (err) {
      alert(err.response?.data?.msg || 'Delete failed');
    }
  };

  return (
    <div>
      <div className="ljw-card">
        <div className="ljw-card-title">🔎 Search Existing Pending Bill</div>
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
                <span>
                  <strong>{b.billNo}</strong> — {b.customerName} ({b.customerPhone || 'No phone'})
                </span>
                <span>Net 916: {weight(b.net916)} · Adv: {money(b.advanceTotal)}</span>
              </div>
            ))}
          </div>
        )}
      </div>

      {loaded?.bill && (
        <>
          <div className="ljw-card">
            <div className="ljw-card-title">
              <span>📋 {loaded.bill.billNo} — {loaded.bill.customerName}</span>
              <Link to={`/bill/${loaded.bill._id}`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '4px 10px', fontSize: 12 }}>
                View Bill
              </Link>
            </div>
            <div style={{ display: 'flex', gap: 18, flexWrap: 'wrap', fontSize: 13.5, marginBottom: 12 }}>
              <span>Net 916 Old Gold: <strong>{weight(loaded.bill.net916)}</strong></span>
              <span>Total Advance: <strong>{money(loaded.bill.advanceTotal)}</strong></span>
              <span>Advance Gold: <strong>{weight(loaded.bill.advanceGoldWeight)}</strong></span>
            </div>

            {loaded.advances?.length > 0 && (
              <table className="ljw-table">
                <thead>
                  <tr>
                    <th>Receipt</th>
                    <th>Date</th>
                    <th>Mode</th>
                    <th style={{ textAlign: 'right' }}>Amount</th>
                    <th style={{ textAlign: 'right' }}>Rate</th>
                    <th style={{ textAlign: 'right' }}>Gold (g)</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {loaded.advances.map((a) => (
                    <tr key={a._id}>
                      <td>{a.receiptNo}</td>
                      <td>{a.advDate}</td>
                      <td>{a.paymentMode}</td>
                      <td className="mono">{money(a.advAmount)}</td>
                      <td className="mono">{money(a.advRate)}</td>
                      <td className="mono">{weight(a.goldBought)}</td>
                      <td>
                        <div style={{ display: 'flex', gap: 6 }}>
                          <Link to={`/advance/${a._id}`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '3px 8px', fontSize: 11 }}>
                            🖨️
                          </Link>
                          <button type="button" className="ljw-btn ljw-btn-gold" style={{ padding: '3px 8px', fontSize: 11 }} onClick={() => startEdit(a)}>
                            ✏️
                          </button>
                          <button type="button" className="ljw-btn ljw-btn-danger" style={{ padding: '3px 8px', fontSize: 11 }} onClick={() => handleDelete(a._id)}>
                            🗑
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>

          <form onSubmit={handleSaveAdvance} className="ljw-card">
            <div className="ljw-card-title">
              <span>{editingId ? '✏️ Edit Advance Payment' : '💰 Add New Advance Payment'}</span>
              {editingId && (
                <button type="button" className="ljw-btn ljw-btn-outline" style={{ padding: '4px 10px', fontSize: 12 }} onClick={resetForm}>
                  Cancel Edit
                </button>
              )}
            </div>
            <div className="ljw-grid-4">
              <div className="ljw-field">
                <label>Date</label>
                <input type="date" value={advDate} onChange={(e) => setAdvDate(e.target.value)} />
              </div>
              <div className="ljw-field">
                <label>Amount (₹) *</label>
                <input type="number" step="0.01" required value={advAmount} onChange={(e) => setAdvAmount(e.target.value)} />
              </div>
              <div className="ljw-field">
                <label>Gold Rate (₹/g)</label>
                <input type="number" step="0.01" value={advRate} onChange={(e) => setAdvRate(e.target.value)} />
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
              <div className="ljw-field">
                <label>Note</label>
                <input value={advNote} onChange={(e) => setAdvNote(e.target.value)} />
              </div>
              <ImageUploadField label="Payment Proof" value={paymentProofImage} onChange={setPaymentProofImage} />
            </div>

            <div style={{ marginTop: 12 }}>
              <button type="submit" className="ljw-btn ljw-btn-primary" disabled={saving}>
                {saving ? 'Saving...' : editingId ? '💾 Update Advance' : '➕ Add Advance'}
              </button>
            </div>
          </form>
        </>
      )}
    </div>
  );
}
