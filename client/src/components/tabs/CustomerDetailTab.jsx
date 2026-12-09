import { useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../../api/client';
import { ORDER_STATUSES, money, weight } from '../../utils/formatters';

export default function CustomerDetailTab() {
  const [phone, setPhone] = useState('');
  const [name, setName] = useState('');
  const [profile, setProfile] = useState(null);
  const [allCustomers, setAllCustomers] = useState([]);
  const [showDirectory, setShowDirectory] = useState(false);
  const [loading, setLoading] = useState(false);

  const searchProfile = async (overridePhone, overrideName) => {
    const p = overridePhone !== undefined ? overridePhone : phone;
    const n = overrideName !== undefined ? overrideName : name;
    if (!p.trim() && !n.trim()) return alert('Enter customer name or phone number');
    setLoading(true);
    try {
      const res = await api.get('/customers/profile', { params: { phone: p.trim(), name: n.trim() } });
      setProfile(res.data);
    } catch (err) {
      alert(err.response?.data?.msg || 'Search failed');
    } finally {
      setLoading(false);
    }
  };

  const loadAllCustomers = async () => {
    setShowDirectory((v) => !v);
    if (allCustomers.length === 0) {
      try {
        const res = await api.get('/customers');
        if (res.data?.success) setAllCustomers(res.data.customers || []);
      } catch {
        // ignore
      }
    }
  };

  return (
    <div>
      <div className="ljw-card">
        <div className="ljw-card-title">
          <span>🔎 Customer Full Profile Lookup</span>
          <button type="button" className="ljw-btn ljw-btn-gold" style={{ padding: '5px 12px', fontSize: 12 }} onClick={loadAllCustomers}>
            👥 {showDirectory ? 'Hide Directory' : 'All Customers'}
          </button>
        </div>

        <div className="ljw-grid-3">
          <div className="ljw-field">
            <label>Phone Number</label>
            <input value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="10-digit phone" />
          </div>
          <div className="ljw-field">
            <label>Customer Name</label>
            <input value={name} onChange={(e) => setName(e.target.value)} placeholder="Name" />
          </div>
          <div style={{ display: 'flex', alignItems: 'flex-end' }}>
            <button type="button" className="ljw-btn ljw-btn-primary" disabled={loading} onClick={() => searchProfile()}>
              {loading ? 'Searching...' : '🔎 Get Customer Profile'}
            </button>
          </div>
        </div>

        {showDirectory && allCustomers.length > 0 && (
          <div style={{ marginTop: 14, maxHeight: 260, overflowY: 'auto', border: '1px solid #e4c567', borderRadius: 10 }}>
            <table className="ljw-table">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Phone</th>
                  <th>Village</th>
                  <th>Bills</th>
                </tr>
              </thead>
              <tbody>
                {allCustomers.map((c) => (
                  <tr
                    key={c.customer_phone}
                    style={{ cursor: 'pointer' }}
                    onClick={() => {
                      setPhone(c.customer_phone);
                      setName(c.customer_name);
                      setShowDirectory(false);
                      searchProfile(c.customer_phone, '');
                    }}
                  >
                    <td><strong>{c.customer_name}</strong></td>
                    <td>{c.customer_phone}</td>
                    <td>{c.customer_village}</td>
                    <td>{c.bill_count}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {profile && !profile.found && (
        <div className="ljw-alert ljw-alert-warn">No bills found for this customer.</div>
      )}

      {profile?.found && (
        <>
          <div className="ljw-card">
            <div className="ljw-card-title">
              <span>👤 {profile.customer_name} ({profile.customer_phone || 'No Phone'})</span>
              <span style={{ fontSize: 12, color: '#666' }}>{profile.customer_village}</span>
            </div>
            <div className="ljw-grid-4">
              <div className="ljw-summary-box">
                <div style={{ fontSize: 11, opacity: 0.8 }}>TOTAL BILLS</div>
                <div style={{ fontSize: 22, fontWeight: 800, color: '#E4C567' }}>{profile.total_bills}</div>
              </div>
              <div className="ljw-summary-box">
                <div style={{ fontSize: 11, opacity: 0.8 }}>TOTAL ITEMS / WT</div>
                <div style={{ fontSize: 18, fontWeight: 800, color: '#E4C567' }}>
                  {profile.total_items} · {weight(profile.total_weight)}
                </div>
              </div>
              <div className="ljw-summary-box">
                <div style={{ fontSize: 11, opacity: 0.8 }}>GRAND TOTAL SUM</div>
                <div style={{ fontSize: 18, fontWeight: 800, color: '#E4C567' }}>{money(profile.grand_total_sum)}</div>
              </div>
              <div className="ljw-summary-box">
                <div style={{ fontSize: 11, opacity: 0.8 }}>OUTSTANDING BALANCE</div>
                <div style={{ fontSize: 18, fontWeight: 800, color: profile.balance_sum > 0 ? '#ffb3aa' : '#8fd19e' }}>
                  {money(profile.balance_sum)}
                </div>
              </div>
            </div>
          </div>

          {profile.gold_credits?.length > 0 && (
            <div className="ljw-card">
              <div className="ljw-card-title">🪙 Gold Credit History</div>
              {profile.gold_credits.map((gc) => (
                <div key={gc.id} style={{ padding: '8px 0', borderBottom: '1px solid #f0e6c8', fontSize: 13 }}>
                  <strong>Bill {gc.source_bill_no}</strong>: Earned {weight(gc.credit_weight)} · Used{' '}
                  {weight(gc.used_weight)} · Remaining <strong>{weight(gc.remaining_weight)}</strong> ({gc.status})
                  {gc.usage?.length > 0 && (
                    <div style={{ marginLeft: 14, color: '#555', fontSize: 12 }}>
                      {gc.usage.map((u, idx) => (
                        <div key={idx}>
                          ↳ Used {weight(u.weight_used)} on{' '}
                          <Link to={`/bill/${u.used_bill_id}`} target="_blank">Bill {u.used_bill_no}</Link>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}

          <div className="ljw-card">
            <div className="ljw-card-title">📋 Bills & Items</div>
            {profile.bills.map((b) => {
              const st = ORDER_STATUSES[b.order_status] || ORDER_STATUSES.received;
              return (
                <div
                  key={b.id}
                  style={{
                    border: '1px solid #e4c567',
                    borderRadius: 10,
                    padding: 12,
                    marginBottom: 12,
                    background: '#fffdf8',
                  }}
                >
                  <div style={{ display: 'flex', justifyContent: 'space-between', flexWrap: 'wrap', gap: 8 }}>
                    <div>
                      <strong>{b.bill_no}</strong> · {b.bill_date} ·{' '}
                      <span className="ljw-pill" style={{ background: st.color }}>
                        {st.icon} {st.label}
                      </span>
                    </div>
                    <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
                      <span>Total: <strong>{money(b.grand_total)}</strong></span>
                      <span>Bal: <strong style={{ color: b.balance_amount > 0 ? '#B23A2E' : '#1F4B3F' }}>{money(b.balance_amount)}</strong></span>
                      <Link to={`/bill/${b.id}`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '3px 10px', fontSize: 12 }}>
                        View
                      </Link>
                    </div>
                  </div>
                  {b.items?.length > 0 && (
                    <div style={{ marginTop: 8, fontSize: 12.5, color: '#4A0E18' }}>
                      {b.items.map((it, idx) => (
                        <span key={idx} style={{ marginRight: 12 }}>
                          • {it.itemName} ({weight(it.finalWeight)} = {money(it.itemTotal)})
                        </span>
                      ))}
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        </>
      )}
    </div>
  );
}
