import { useEffect, useRef, useState } from 'react';
import api from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useRates } from '../../context/RatesContext';
import { money, todayISO } from '../../utils/formatters';

const TEMPLATES = [
  { name: 'Royal Maroon & Gold', bg1: '#6E1423', bg2: '#3B0812', gold: '#E4C567', text: '#FFF8E7' },
  { name: 'Emerald Temple', bg1: '#1F4B3F', bg2: '#0E2922', gold: '#E4C567', text: '#F4F9F6' },
  { name: 'Ivory Heritage', bg1: '#FBF3D9', bg2: '#EEDCA8', gold: '#6E1423', text: '#4A0E18' },
];

export default function RatePosterTab() {
  const { isStaff } = useAuth();
  const { goldRate, silverRate, itemMaster, refreshItemMaster } = useRates();
  const canvasRef = useRef(null);

  const [shopNameTa, setShopNameTa] = useState('லெட்சுமணன் ஜுவல் ஒர்க்ஸ்');
  const [shopNameEn, setShopNameEn] = useState('LAKSHMANAN JEWEL WORKS');
  const [address, setAddress] = useState('Chithambara Nadar Street, Avudayanoor.');
  const [phone, setPhone] = useState('9486337947');
  const [posterDate, setPosterDate] = useState(todayISO());
  const [tplIdx, setTplIdx] = useState(0);
  const [selectedItems, setSelectedItems] = useState([]);
  const [savedMsg, setSavedMsg] = useState('');

  useEffect(() => {
    api
      .get('/poster/settings')
      .then((res) => {
        if (res.data?.success) {
          setShopNameTa(res.data.shop_name_ta || 'லெட்சுமணன் ஜுவல் ஒர்க்ஸ்');
          setShopNameEn(res.data.shop_name_en || 'LAKSHMANAN JEWEL WORKS');
          setAddress(res.data.address || '');
          setPhone(res.data.phone || '');
        }
      })
      .catch(() => {});
  }, []);

  const toggleItem = (item) => {
    setSelectedItems((prev) => {
      const exists = prev.some((x) => x.id === item.id);
      if (exists) return prev.filter((x) => x.id !== item.id);
      if (prev.length >= 4) return prev;
      return [...prev, item];
    });
  };

  useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const W = 900;
    const H = 1120;
    canvas.width = W;
    canvas.height = H;

    const tpl = TEMPLATES[tplIdx];
    const grad = ctx.createLinearGradient(0, 0, W, H);
    grad.addColorStop(0, tpl.bg1);
    grad.addColorStop(1, tpl.bg2);
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, W, H);

    // Ornate double border
    ctx.strokeStyle = tpl.gold;
    ctx.lineWidth = 6;
    ctx.strokeRect(24, 24, W - 48, H - 48);
    ctx.lineWidth = 2;
    ctx.strokeRect(38, 38, W - 76, H - 76);

    // Header text
    ctx.textAlign = 'center';
    ctx.fillStyle = tpl.gold;
    ctx.font = 'bold 24px "Noto Sans Tamil", Poppins, sans-serif';
    ctx.fillText('உ · ஓம் சக்தி', W / 2, 95);

    ctx.font = 'bold 42px "Noto Sans Tamil", Poppins, sans-serif';
    ctx.fillText(shopNameTa, W / 2, 155);

    ctx.fillStyle = tpl.text;
    ctx.font = 'bold 26px Cinzel, serif';
    ctx.fillText(shopNameEn, W / 2, 200);

    // Date pill
    ctx.fillStyle = tpl.gold;
    ctx.font = 'bold 24px Poppins, sans-serif';
    ctx.fillText(`TODAY'S RATE · ${posterDate}`, W / 2, 260);

    // Gold & Silver Rate Cards
    const drawRateCard = (x, y, w, h, title, val) => {
      ctx.fillStyle = 'rgba(0,0,0,0.28)';
      ctx.fillRect(x, y, w, h);
      ctx.strokeStyle = tpl.gold;
      ctx.lineWidth = 2;
      ctx.strokeRect(x, y, w, h);
      ctx.fillStyle = tpl.gold;
      ctx.font = 'bold 22px Poppins, sans-serif';
      ctx.fillText(title, x + w / 2, y + 48);
      ctx.fillStyle = tpl.text;
      ctx.font = 'bold 42px "Roboto Mono", monospace';
      ctx.fillText(money(val), x + w / 2, y + 108);
      ctx.font = '18px Poppins, sans-serif';
      ctx.fillText('per 1 Gram', x + w / 2, y + 142);
    };

    drawRateCard(80, 300, 350, 170, '22K GOLD (916)', goldRate);
    drawRateCard(470, 300, 350, 170, 'SILVER', silverRate);

    // Selected Item Master images
    if (selectedItems.length > 0) {
      const boxW = 175;
      const gap = 20;
      const totalW = selectedItems.length * boxW + (selectedItems.length - 1) * gap;
      const startX = (W - totalW) / 2;
      selectedItems.forEach((it, idx) => {
        const x = startX + idx * (boxW + gap);
        const y = 520;
        ctx.strokeStyle = tpl.gold;
        ctx.lineWidth = 2;
        ctx.strokeRect(x, y, boxW, 200);
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = () => {
          ctx.drawImage(img, x + 8, y + 8, boxW - 16, 150);
        };
        img.src = it.item_image;
        ctx.fillStyle = tpl.text;
        ctx.font = 'bold 16px Poppins, sans-serif';
        ctx.fillText(it.item_name, x + boxW / 2, y + 185);
      });
    } else {
      ctx.fillStyle = tpl.gold;
      ctx.font = 'italic 26px "Cormorant Garamond", serif';
      ctx.fillText('916 Hallmark 22ct Gold Ornaments Crafted with Tradition', W / 2, 620);
    }

    // Footer
    ctx.fillStyle = tpl.gold;
    ctx.font = 'bold 22px Poppins, sans-serif';
    ctx.fillText(address, W / 2, 980);
    ctx.fillStyle = tpl.text;
    ctx.font = 'bold 26px "Roboto Mono", monospace';
    ctx.fillText(`WhatsApp / Call: ${phone}`, W / 2, 1028);
  }, [shopNameTa, shopNameEn, address, phone, posterDate, tplIdx, goldRate, silverRate, selectedItems]);

  const saveSettings = async () => {
    try {
      const res = await api.post('/poster/settings', {
        shop_name_ta: shopNameTa,
        shop_name_en: shopNameEn,
        address,
        phone,
      });
      if (res.data?.success) {
        setSavedMsg('Saved!');
        setTimeout(() => setSavedMsg(''), 2000);
      }
    } catch {
      alert('Failed to save poster settings');
    }
  };

  const downloadPng = () => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const link = document.createElement('a');
    link.download = `LJW-Rate-Poster-${posterDate}.png`;
    link.href = canvas.toDataURL('image/png');
    link.click();
  };

  return (
    <div className="ljw-grid-2">
      <div className="ljw-card">
        <div className="ljw-card-title">🖼️ Daily Rate Poster Settings</div>
        <div className="ljw-field" style={{ marginBottom: 10 }}>
          <label>Poster Theme</label>
          <select value={tplIdx} onChange={(e) => setTplIdx(Number(e.target.value))}>
            {TEMPLATES.map((t, i) => (
              <option key={t.name} value={i}>{t.name}</option>
            ))}
          </select>
        </div>
        <div className="ljw-field" style={{ marginBottom: 10 }}>
          <label>Date</label>
          <input type="date" value={posterDate} onChange={(e) => setPosterDate(e.target.value)} />
        </div>
        <div className="ljw-field" style={{ marginBottom: 10 }}>
          <label>Shop Name (Tamil)</label>
          <input value={shopNameTa} onChange={(e) => setShopNameTa(e.target.value)} />
        </div>
        <div className="ljw-field" style={{ marginBottom: 10 }}>
          <label>Shop Name (English)</label>
          <input value={shopNameEn} onChange={(e) => setShopNameEn(e.target.value)} />
        </div>
        <div className="ljw-field" style={{ marginBottom: 10 }}>
          <label>Address</label>
          <input value={address} onChange={(e) => setAddress(e.target.value)} />
        </div>
        <div className="ljw-field" style={{ marginBottom: 12 }}>
          <label>Phone / WhatsApp</label>
          <input value={phone} onChange={(e) => setPhone(e.target.value)} />
        </div>

        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 14 }}>
          <button type="button" className="ljw-btn ljw-btn-gold" onClick={saveSettings}>
            💾 Save Shop Details {savedMsg && `(${savedMsg})`}
          </button>
          <button type="button" className="ljw-btn ljw-btn-emerald" onClick={downloadPng}>
            ⬇ Download Poster PNG
          </button>
        </div>

        {itemMaster.length > 0 && (
          <div>
            <strong style={{ fontSize: 13 }}>Pick up to 4 Item Master Photos:</strong>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 8 }}>
              {itemMaster.map((m) => {
                const active = selectedItems.some((x) => x.id === m.id);
                return (
                  <div key={m.id} style={{ display: 'inline-flex', alignItems: 'center', gap: 2 }}>
                    <button
                      type="button"
                      onClick={() => toggleItem(m)}
                      className={`ljw-btn ${active ? 'ljw-btn-primary' : 'ljw-btn-outline'}`}
                      style={{ padding: '4px 10px', fontSize: 12 }}
                    >
                      {m.item_name}
                    </button>
                    {isStaff && (
                      <button
                        type="button"
                        title="Delete from Item Master"
                        onClick={async () => {
                          if (!window.confirm(`Remove "${m.item_name}" from Item Master?`)) return;
                          await api.delete(`/item-master/${m.id}`);
                          setSelectedItems((p) => p.filter((x) => x.id !== m.id));
                          refreshItemMaster();
                        }}
                        style={{ background: 'none', border: 'none', color: '#B23A2E', cursor: 'pointer', fontWeight: 700 }}
                      >
                        ×
                      </button>
                    )}
                  </div>
                );
              })}
            </div>
          </div>
        )}
      </div>

      <div className="ljw-card" style={{ textAlign: 'center' }}>
        <div className="ljw-card-title">Live Poster Preview</div>
        <canvas ref={canvasRef} style={{ width: '100%', maxWidth: 460, borderRadius: 10, border: '1px solid #e4c567' }} />
      </div>
    </div>
  );
}
