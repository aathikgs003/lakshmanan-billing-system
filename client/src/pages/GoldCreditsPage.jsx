import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import { formatDateTime, weight } from '../utils/formatters';

export default function GoldCreditsPage() {
  const { isStaff } = useAuth();
  const [phoneFilter, setPhoneFilter] = useState('');
  const [customers, setCustomers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [returnInputs, setReturnInputs] = useState({});

  const fetchHistory = useCallback(async (phone = '') => {
    setLoading(true);
    try {
      const res = await api.get('/gold-credits', { params: phone ? { phone } : {} });
      if (res.data?.success) setCustomers(res.data.customers || []);
    } catch (err) {
      console.error(err);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    fetchHistory();
  }, [fetchHistory]);

  const handleReturn = async (creditId, maxWt) => {
    const entry = returnInputs[creditId] || { weight: '', mode: 'cash' };
    const w = Number(entry.weight) || 0;
    if (w <= 0 || w > maxWt + 0.0009) {
      return alert(`Enter valid weight (max ${maxWt.toFixed(3)} g)`);
    }
    if (!window.confirm(`Confirm returning ${w.toFixed(3)} g (${entry.mode === 'gold' ? 'Physical Gold' : 'Cash'})?`)) {
      return;
    }
    try {
      await api.post(`/gold-credits/${creditId}/return`, { weight: w, mode: entry.mode || 'cash' });
      fetchHistory(phoneFilter);
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to return credit');
    }
  };

  return (
    <div className="ljw-container">
      <h2 style={{ color: '#6E1423', margin: '0 0 4px' }}>✨ Gold Credit &amp; Excess-Paid History</h2>
      <p style={{ color: '#7a684c', fontSize: 13, margin: '0 0 16px' }}>
        Every customer&apos;s extra gold credit, how/when it was used, and excess amounts paid directly.
      </p>

      <form
        onSubmit={(e) => {
          e.preventDefault();
          fetchHistory(phoneFilter);
        }}
        style={{ display: 'flex', gap: 8, marginBottom: 18 }}
      >
        <input
          value={phoneFilter}
          onChange={(e) => setPhoneFilter(e.target.value)}
          placeholder="Search by phone number..."
          style={{ flex: 1, padding: '10px 12px', borderRadius: 8, border: '1.5px solid #E4C567' }}
        />
        <button type="submit" className="ljw-btn ljw-btn-emerald">Search</button>
        {phoneFilter && (
          <button
            type="button"
            className="ljw-btn ljw-btn-outline"
            onClick={() => {
              setPhoneFilter('');
              fetchHistory('');
            }}
          >
            Clear
          </button>
        )}
      </form>

      {loading ? (
        <div>Loading history...</div>
      ) : customers.length === 0 ? (
        <div className="ljw-card">No gold credit history found.</div>
      ) : (
        customers.map((c) => (
          <div key={c.phone} className="ljw-card" style={{ padding: 0, overflow: 'hidden' }}>
            <div
              style={{
                background: 'linear-gradient(135deg, #6E1423, #4A0E18)',
                color: '#FFE9A8',
                padding: '12px 16px',
                display: 'flex',
                justifyContent: 'space-between',
                alignItems: 'center',
                flexWrap: 'wrap',
              }}
            >
              <div>
                <div style={{ fontWeight: 700, fontSize: 15 }}>{c.name}</div>
                <div style={{ fontSize: 12, opacity: 0.85 }}>📞 {c.phone}</div>
              </div>
              {c.activeRemainingG > 0.0009 && (
                <div
                  style={{
                    background: 'rgba(228,197,103,0.2)',
                    border: '1px solid rgba(228,197,103,0.5)',
                    borderRadius: 20,
                    padding: '4px 12px',
                    fontSize: 13,
                    fontWeight: 700,
                  }}
                >
                  🪙 {weight(c.activeRemainingG)} still available
                </div>
              )}
            </div>

            <div style={{ padding: '6px 16px' }}>
              {c.events.map((ev, idx) => (
                <div
                  key={idx}
                  style={{
                    display: 'flex',
                    justifyContent: 'space-between',
                    gap: 10,
                    padding: '10px 0',
                    borderBottom: idx === c.events.length - 1 ? 'none' : '1px solid #f1e9d2',
                    fontSize: 13,
                  }}
                >
                  <div>
                    <div style={{ fontWeight: 700, color: '#6E1423' }}>{ev.label}</div>
                    <div>
                      <Link to={`/bill/${ev.bill_id}`} target="_blank" style={{ color: '#1F4B3F', fontWeight: 600 }}>
                        {ev.detail}
                      </Link>
                    </div>
                    {isStaff && ev.type === 'credit_earned' && ev.status === 'active' && ev.remaining > 0.0009 && (
                      <div style={{ marginTop: 8, display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
                        <input
                          type="number"
                          step="0.001"
                          max={ev.remaining}
                          placeholder="Weight (g)"
                          value={returnInputs[ev.credit_id]?.weight || ''}
                          onChange={(e) =>
                            setReturnInputs((p) => ({
                              ...p,
                              [ev.credit_id]: { ...(p[ev.credit_id] || { mode: 'cash' }), weight: e.target.value },
                            }))
                          }
                          style={{ width: 110, padding: '4px 8px', borderRadius: 6, border: '1px solid #E4C567' }}
                        />
                        <select
                          value={returnInputs[ev.credit_id]?.mode || 'cash'}
                          onChange={(e) =>
                            setReturnInputs((p) => ({
                              ...p,
                              [ev.credit_id]: { ...(p[ev.credit_id] || {}), mode: e.target.value },
                            }))
                          }
                          style={{ padding: '4px 8px', borderRadius: 6, border: '1px solid #E4C567' }}
                        >
                          <option value="cash">💵 Cash</option>
                          <option value="gold">🪙 Gold</option>
                        </select>
                        <button
                          type="button"
                          className="ljw-btn ljw-btn-emerald"
                          style={{ padding: '4px 10px', fontSize: 12 }}
                          onClick={() => handleReturn(ev.credit_id, ev.remaining)}
                        >
                          ↩️ Return to Customer
                        </button>
                      </div>
                    )}
                  </div>
                  <div style={{ whiteSpace: 'nowrap', color: '#7a684c', fontSize: 12 }}>
                    {formatDateTime(ev.date)}
                  </div>
                </div>
              ))}
            </div>
          </div>
        ))
      )}
    </div>
  );
}
