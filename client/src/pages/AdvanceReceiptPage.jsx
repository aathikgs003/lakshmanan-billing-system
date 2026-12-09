import { useEffect, useState } from 'react';
import { useParams, Link } from 'react-router-dom';
import { QRCodeSVG } from 'qrcode.react';
import api from '../api/client';
import ReceiptHeader from '../components/ReceiptHeader';
import { money, weight } from '../utils/formatters';

export default function AdvanceReceiptPage() {
  const { id } = useParams();
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api
      .get(`/advances/${id}`)
      .then((res) => setData(res.data))
      .catch((err) => setError(err.response?.data?.msg || 'Advance receipt not found'));
  }, [id]);

  if (error) return <div className="ljw-container"><div className="ljw-alert ljw-alert-error">{error}</div></div>;
  if (!data) return <div className="ljw-container">Loading advance receipt...</div>;

  const { advance, bill, totalAdvSum, totalAdvGold } = data;
  const pageUrl = window.location.href;

  const shareWA = () => {
    const text = `*Lakshmanan Jewel Works*\n💰 *Advance Payment Receipt*\nReceipt: *${advance.receiptNo}*\nBill No: *${bill.billNo}*\nCustomer: *${bill.customerName}*\nAmount: *${money(advance.advAmount)}*\nGold Booked: *${weight(advance.goldBought)}*\nView Receipt: ${pageUrl}`;
    window.open(`https://wa.me/?text=${encodeURIComponent(text)}`, '_blank');
  };

  return (
    <div>
      <div className="rcpt-actions no-print">
        <button type="button" className="ljw-btn ljw-btn-primary" onClick={() => window.print()}>
          🖨️ Print / Save PDF
        </button>
        <button type="button" className="ljw-btn ljw-btn-emerald" onClick={shareWA}>
          💬 WhatsApp
        </button>
        <Link to={`/bill/${bill._id}`} className="ljw-btn ljw-btn-outline">
          📋 View Main Bill
        </Link>
      </div>

      <div className="rcpt-wrap">
        <ReceiptHeader />
        <div className="rcpt-title-bar">💰 Advance Payment Receipt / முன்பணம் ரசீது</div>

        <div style={{ padding: 20 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10, marginBottom: 14 }}>
            <div>
              <div>Receipt No: <strong>{advance.receiptNo}</strong></div>
              <div>Bill No: <strong>{bill.billNo}</strong></div>
              <div>Date: <strong>{advance.advDate}</strong></div>
            </div>
            <QRCodeSVG value={pageUrl} size={76} />
          </div>

          <div className="ljw-card" style={{ background: '#fbf3d9' }}>
            <div><strong>Customer:</strong> {bill.customerName} ({bill.customerPhone || '—'})</div>
            <div><strong>Village:</strong> {bill.customerVillage || '—'}</div>
          </div>

          <table className="ljw-table">
            <tbody>
              <tr>
                <td>Advance Amount / முன்பணம்</td>
                <td className="mono">{money(advance.advAmount)}</td>
              </tr>
              <tr>
                <td>Gold Rate on Date / அன்றைய தங்க விலை</td>
                <td className="mono">{money(advance.advRate)} /g</td>
              </tr>
              <tr>
                <td>Gold Weight Booked / தங்க எடை</td>
                <td className="mono">{weight(advance.goldBought)}</td>
              </tr>
              <tr>
                <td>Payment Mode</td>
                <td className="mono">{advance.paymentMode} {advance.paymentRefNumber ? `(${advance.paymentRefNumber})` : ''}</td>
              </tr>
            </tbody>
          </table>

          <div className="ljw-summary-box" style={{ marginTop: 14 }}>
            <div className="ljw-summary-row">
              <span>Old Gold (Net 916)</span>
              <strong>{weight(bill.net916)}</strong>
            </div>
            <div className="ljw-summary-row">
              <span>Total Advances So Far</span>
              <strong>{money(totalAdvSum)} ({weight(totalAdvGold)})</strong>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
