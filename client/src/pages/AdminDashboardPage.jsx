import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Html5Qrcode } from 'html5-qrcode';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import { ORDER_STATUSES, formatDateTime, money, weight } from '../utils/formatters';

export default function AdminDashboardPage() {
  const { isStaff } = useAuth();
  const [kpis, setKpis] = useState(null);
  const [bills, setBills] = useState([]);
  const [search, setSearch] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [phase, setPhase] = useState('');
  const [loading, setLoading] = useState(true);

  const [scannerOpen, setScannerOpen] = useState(false);
  const [scannedBill, setScannedBill] = useState(null);
  const scannerRef = useRef(null);

  const fetchDashboard = useCallback(async () => {
    if (!isStaff) return;
    setLoading(true);
    try {
      const res = await api.get('/admin/dashboard', { params: { search, from, to, phase } });
      if (res.data?.success) {
        setKpis(res.data.kpis);
        setBills(res.data.bills || []);
      }
    } catch (err) {
      console.error(err);
    } finally {
      setLoading(false);
    }
  }, [isStaff, search, from, to, phase]);

  useEffect(() => {
    fetchDashboard();
  }, [fetchDashboard]);

  const handleStatusChange = async (billId, newStatus) => {
    try {
      await api.patch(`/bills/${billId}/status`, { status: newStatus });
      fetchDashboard();
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to update status');
    }
  };

  const handleDelete = async (billId) => {
    if (!window.confirm('Delete this bill permanently?')) return;
    try {
      await api.delete(`/bills/${billId}`);
      fetchDashboard();
    } catch (err) {
      alert(err.response?.data?.msg || 'Delete failed');
    }
  };

  const handleExportCsv = async () => {
    try {
      const res = await api.get('/admin/export-csv', { responseType: 'blob' });
      const url = window.URL.createObjectURL(new Blob([res.data]));
      const a = document.createElement('a');
      a.href = url;
      a.download = `ljw-bills-${new Date().toISOString().slice(0, 10)}.csv`;
      a.click();
      window.URL.revokeObjectURL(url);
    } catch {
      alert('Failed to export CSV');
    }
  };

  const startScanner = async () => {
    setScannerOpen(true);
    setScannedBill(null);
    setTimeout(async () => {
      try {
        const qr = new Html5Qrcode('ljw-qr-reader');
        scannerRef.current = qr;
        await qr.start(
          { facingMode: 'environment' },
          { fps: 10, qrbox: 220 },
          async (text) => {
            await stopScanner();
            const match = text.match(/\/bill\/([a-f0-9]{24})/i);
            if (!match) return alert('Not a valid LJW order QR code');
            const res = await api.get(`/bills/${match[1]}`);
            if (res.data?.success) setScannedBill(res.data.bill);
          },
          () => {}
        );
      } catch (err) {
        alert('Camera error: ' + err);
      }
    }, 100);
  };

  const stopScanner = async () => {
    if (scannerRef.current) {
      try {
        await scannerRef.current.stop();
        scannerRef.current.clear();
      } catch {
        // ignore
      }
      scannerRef.current = null;
    }
    setScannerOpen(false);
  };

  if (!isStaff) {
    return (
      <div className="ljw-container">
        <div className="ljw-card">
          <h3>🔐 Staff Access Required</h3>
          <p>Please sign in as staff to manage bills, update statuses, or export CSV.</p>
          <Link to="/login" className="ljw-btn ljw-btn-primary">Go to Staff Login</Link>
        </div>
      </div>
    );
  }

  return (
    <div className="ljw-container">
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 10, marginBottom: 14 }}>
        <h2 style={{ margin: 0, color: '#6E1423' }}>📋 Bill Management Dashboard</h2>
        <div style={{ display: 'flex', gap: 8 }}>
          <button type="button" className="ljw-btn ljw-btn-primary" onClick={startScanner}>📷 Scan Order QR</button>
          <button type="button" className="ljw-btn ljw-btn-outline" onClick={handleExportCsv}>⬇ Export CSV</button>
        </div>
      </div>

      {kpis && (
        <div className="ljw-grid-4" style={{ marginBottom: 16 }}>
          <div className="ljw-summary-box">
            <div style={{ fontSize: 11, opacity: 0.8 }}>TOTAL BILLS</div>
            <div style={{ fontSize: 24, fontWeight: 800, color: '#E4C567' }}>{kpis.totalBills}</div>
          </div>
          <div className="ljw-summary-box">
            <div style={{ fontSize: 11, opacity: 0.8 }}>FINAL REVENUE</div>
            <div style={{ fontSize: 22, fontWeight: 800, color: '#E4C567' }}>{money(kpis.totalRevenue)}</div>
          </div>
          <div className="ljw-summary-box">
            <div style={{ fontSize: 11, opacity: 0.8 }}>PENDING BALANCE</div>
            <div style={{ fontSize: 22, fontWeight: 800, color: '#ffb3aa' }}>{money(kpis.totalPending)}</div>
          </div>
          <div className="ljw-summary-box">
            <div style={{ fontSize: 11, opacity: 0.8 }}>OPEN ORDERS / TODAY</div>
            <div style={{ fontSize: 22, fontWeight: 800, color: '#E4C567' }}>{kpis.openOrders} / {kpis.todayCount}</div>
          </div>
        </div>
      )}

      <div className="ljw-card">
        <div className="ljw-grid-4">
          <div className="ljw-field"><label>Search</label><input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name / Phone / Bill No" /></div>
          <div className="ljw-field"><label>From</label><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
          <div className="ljw-field"><label>To</label><input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></div>
          <div className="ljw-field">
            <label>Phase</label>
            <div style={{ display: 'flex', gap: 6 }}>
              <select value={phase} onChange={(e) => setPhase(e.target.value)}>
                <option value="">All</option>
                <option value="old_gold">Old Gold</option>
                <option value="final">Final</option>
                <option value="direct">New Sale (Direct)</option>
              </select>
              {(search || from || to || phase) && (
                <button
                  type="button"
                  className="ljw-btn ljw-btn-outline"
                  onClick={() => {
                    setSearch('');
                    setFrom('');
                    setTo('');
                    setPhase('');
                  }}
                >
                  Reset
                </button>
              )}
            </div>
          </div>
        </div>
      </div>

      <div className="ljw-card" style={{ overflowX: 'auto' }}>
        {loading ? (
          <div>Loading bills...</div>
        ) : (
          <table className="ljw-table">
            <thead>
              <tr>
                <th>Bill No</th>
                <th>Phase</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Old Gold</th>
                <th>Status</th>
                <th style={{ textAlign: 'right' }}>Total</th>
                <th style={{ textAlign: 'right' }}>Balance</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {bills.map((b) => (
                <tr key={b._id}>
                  <td><strong>{b.billNo}</strong></td>
                  <td>
                    <span
                      className="ljw-pill"
                      style={{
                        background: b.billPhase === 'final' ? '#1F4B3F' : b.billPhase === 'direct' ? '#B8860B' : '#6E7B8B',
                      }}
                    >
                      {b.billPhase === 'final' ? '📋 Final' : b.billPhase === 'direct' ? '💎 Direct' : '📥 Receipt'}
                    </span>
                  </td>
                  <td>{b.billDate}</td>
                  <td>
                    <div>{b.customerName}</div>
                    <div style={{ fontSize: 11, color: '#666' }}>{b.customerPhone}</div>
                  </td>
                  <td>{b.billPhase === 'direct' ? '—' : weight(b.oldWeight)}</td>
                  <td>
                    <select
                      value={b.orderStatus}
                      onChange={(e) => handleStatusChange(b._id, e.target.value)}
                      style={{ padding: '4px 6px', borderRadius: 6, borderLeft: `4px solid ${ORDER_STATUSES[b.orderStatus]?.color || '#999'}` }}
                    >
                      {Object.entries(ORDER_STATUSES).map(([k, meta]) => (
                        <option key={k} value={k}>{meta.icon} {meta.label}</option>
                      ))}
                    </select>
                    {b.deliveredAt && <div style={{ fontSize: 10, color: '#1F4B3F' }}>{formatDateTime(b.deliveredAt)}</div>}
                  </td>
                  <td className="mono">{['final', 'direct'].includes(b.billPhase) ? money(b.grandTotal) : '—'}</td>
                  <td className="mono" style={{ color: b.balanceAmount > 0 ? '#B23A2E' : '#1F4B3F' }}>{money(b.balanceAmount)}</td>
                  <td>
                    <div style={{ display: 'flex', gap: 4 }}>
                      <Link to={`/bill/${b._id}`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '3px 7px', fontSize: 12 }}>📋</Link>
                      <Link to={`/bill/${b._id}?type=receipt`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '3px 7px', fontSize: 12 }}>📥</Link>
                      <Link to={`/bill/${b._id}?type=tag`} target="_blank" className="ljw-btn ljw-btn-outline" style={{ padding: '3px 7px', fontSize: 12 }}>🏷️</Link>
                      <button type="button" className="ljw-btn ljw-btn-danger" style={{ padding: '3px 7px', fontSize: 12 }} onClick={() => handleDelete(b._id)}>🗑</button>
                    </div>
                  </td>
                </tr>
              ))}
              {bills.length === 0 && (
                <tr><td colSpan={9}>No bills found.</td></tr>
              )}
            </tbody>
          </table>
        )}
      </div>

      {scannerOpen && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.75)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 1000 }}>
          <div className="ljw-card" style={{ width: 360, maxWidth: '92vw' }}>
            <div className="ljw-card-title">
              <span>📷 Scan Order QR</span>
              <button type="button" className="ljw-btn ljw-btn-outline" onClick={stopScanner}>✕</button>
            </div>
            <div id="ljw-qr-reader" style={{ width: '100%' }} />
          </div>
        </div>
      )}

      {scannedBill && (
        <div className="ljw-card" style={{ marginTop: 12, borderColor: '#1F4B3F' }}>
          <div className="ljw-card-title">
            <span>Scanned: {scannedBill.billNo} — {scannedBill.customerName}</span>
            <button type="button" className="ljw-btn ljw-btn-outline" onClick={() => setScannedBill(null)}>✕</button>
          </div>
          <select value={scannedBill.orderStatus} onChange={(e) => handleStatusChange(scannedBill._id, e.target.value)}>
            {Object.entries(ORDER_STATUSES).map(([k, meta]) => (
              <option key={k} value={k}>{meta.icon} {meta.label}</option>
            ))}
          </select>
        </div>
      )}
    </div>
  );
}
