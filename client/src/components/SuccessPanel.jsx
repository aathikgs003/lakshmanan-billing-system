import { useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import { money } from '../utils/formatters';

export default function SuccessPanel({ result, type = 'bill', onReset }) {
  const { isStaff } = useAuth();
  const [deliveredMsg, setDeliveredMsg] = useState('');
  const [delivering, setDelivering] = useState(false);

  if (!result) return null;

  const billId = result.bill_id;
  const billUrl = `${window.location.origin}/bill/${billId}`;
  const receiptUrl = `${window.location.origin}/bill/${billId}?type=receipt`;
  const advUrl = result.first_adv_id ? `${window.location.origin}/advance/${result.first_adv_id}` : '';

  const shareWhatsApp = () => {
    const lines = [
      `*Lakshmanan Jewel Works*`,
      `Bill No: *${result.bill_no}*`,
      result.grand_total !== undefined ? `Grand Total: *${money(result.grand_total)}*` : '',
      result.balance !== undefined ? `Balance: *${money(result.balance)}*` : '',
      `View Bill: ${billUrl}`,
    ]
      .filter(Boolean)
      .join('\n');
    window.open(`https://wa.me/?text=${encodeURIComponent(lines)}`, '_blank');
  };

  const handleMarkDelivered = async () => {
    setDelivering(true);
    try {
      const res = await api.post(`/bills/${billId}/deliver`);
      if (res.data?.success) setDeliveredMsg(res.data.msg);
    } catch (err) {
      alert(err.response?.data?.msg || 'Failed to mark delivered (Staff login required)');
    } finally {
      setDelivering(false);
    }
  };

  return (
    <div className="ljw-card" style={{ borderColor: '#1F4B3F', background: '#f2faf5' }}>
      <h3 style={{ margin: '0 0 8px', color: '#1F4B3F' }}>✅ {result.msg}</h3>
      <div style={{ fontSize: 14, marginBottom: 12 }}>
        Bill No: <strong>{result.bill_no}</strong>
        {result.grand_total !== undefined && (
          <> · Grand Total: <strong>{money(result.grand_total)}</strong></>
        )}
        {result.balance !== undefined && (
          <> · Balance: <strong>{money(result.balance)}</strong></>
        )}
      </div>

      {deliveredMsg && <div className="ljw-alert ljw-alert-success">{deliveredMsg}</div>}

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <Link to={`/bill/${billId}`} target="_blank" className="ljw-btn ljw-btn-primary">
          📋 View / Print Bill
        </Link>
        {type === 'new_bill' && (
          <Link to={`/bill/${billId}?type=receipt`} target="_blank" className="ljw-btn ljw-btn-gold">
            📥 Old Gold Receipt
          </Link>
        )}
        <Link to={`/bill/${billId}?type=tag`} target="_blank" className="ljw-btn ljw-btn-outline">
          🏷️ Order Tag
        </Link>
        {advUrl && (
          <Link to={`/advance/${result.first_adv_id}`} target="_blank" className="ljw-btn ljw-btn-outline">
            💰 Advance Receipt
          </Link>
        )}
        <button type="button" className="ljw-btn ljw-btn-emerald" onClick={shareWhatsApp}>
          💬 WhatsApp Share
        </button>
        {isStaff && (type === 'final' || type === 'direct') && !deliveredMsg && (
          <button type="button" className="ljw-btn ljw-btn-gold" disabled={delivering} onClick={handleMarkDelivered}>
            {delivering ? 'Updating...' : '🎉 Mark Delivered'}
          </button>
        )}
        {onReset && (
          <button type="button" className="ljw-btn ljw-btn-outline" onClick={onReset}>
            ➕ Create Another
          </button>
        )}
      </div>
      <div style={{ marginTop: 8, fontSize: 11, color: '#666' }}>
        Share Link: <code>{type === 'new_bill' ? receiptUrl : billUrl}</code>
      </div>
    </div>
  );
}
