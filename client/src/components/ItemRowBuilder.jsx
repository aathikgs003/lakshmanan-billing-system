import api from '../api/client';
import { useRates } from '../context/RatesContext';
import { calcItemLine, money, weight } from '../utils/formatters';
import ImageUploadField from './ImageUploadField';

export const createEmptyItem = () => ({
  name: '',
  weight: '',
  stone_weight: '',
  wastage_pct: '',
  discount_pct: '',
  work_charge: '',
  note: '',
  image_url: '',
  test_image_url: '',
});

export default function ItemRowBuilder({ items, setItems, goldRate, wcMode = 'cash' }) {
  const { itemMaster, refreshItemMaster } = useRates();

  const updateRow = (idx, patch) => {
    setItems((prev) => prev.map((row, i) => (i === idx ? { ...row, ...patch } : row)));
  };

  const handleNameChange = (idx, val) => {
    const match = itemMaster.find((m) => m.item_name.toLowerCase() === val.trim().toLowerCase());
    updateRow(idx, {
      name: val,
      ...(match && !items[idx].image_url ? { image_url: match.item_image } : {}),
    });
  };

  const handleItemImageUploaded = async (idx, url) => {
    updateRow(idx, { image_url: url });
    const name = (items[idx].name || '').trim();
    if (name && url) {
      const exists = itemMaster.some((m) => m.item_name.toLowerCase() === name.toLowerCase());
      if (!exists) {
        try {
          await api.post('/item-master', { item_name: name, item_image: url });
          refreshItemMaster();
        } catch {
          // Non-blocking
        }
      }
    }
  };

  return (
    <div>
      <datalist id="ljw-item-master-list">
        {itemMaster.map((m) => (
          <option key={m.id} value={m.item_name} />
        ))}
      </datalist>

      {items.map((item, idx) => {
        const calc = calcItemLine(item, goldRate, wcMode);
        return (
          <div
            key={idx}
            style={{
              background: '#fffdf7',
              border: '1.5px solid #e4c567',
              borderRadius: 12,
              padding: 12,
              marginBottom: 12,
            }}
          >
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 }}>
              <strong style={{ color: '#6E1423', fontSize: 13.5 }}>💍 Item #{idx + 1}</strong>
              {items.length > 1 && (
                <button
                  type="button"
                  className="ljw-btn ljw-btn-danger"
                  style={{ padding: '4px 10px', fontSize: 12 }}
                  onClick={() => setItems((prev) => prev.filter((_, i) => i !== idx))}
                >
                  🗑 Remove
                </button>
              )}
            </div>

            <div className="ljw-grid-4">
              <div className="ljw-field">
                <label>Item Name *</label>
                <input
                  list="ljw-item-master-list"
                  value={item.name}
                  onChange={(e) => handleNameChange(idx, e.target.value)}
                  placeholder="Chain, Ring, Kamal..."
                />
              </div>
              <div className="ljw-field">
                <label>Gross Weight (g) *</label>
                <input
                  type="number"
                  step="0.001"
                  value={item.weight}
                  onChange={(e) => updateRow(idx, { weight: e.target.value })}
                  placeholder="0.000"
                />
              </div>
              <div className="ljw-field">
                <label>Stone Weight (g)</label>
                <input
                  type="number"
                  step="0.001"
                  value={item.stone_weight}
                  onChange={(e) => updateRow(idx, { stone_weight: e.target.value })}
                  placeholder="0.000"
                />
              </div>
              <div className="ljw-field">
                <label>Wastage %</label>
                <input
                  type="number"
                  step="0.01"
                  value={item.wastage_pct}
                  onChange={(e) => updateRow(idx, { wastage_pct: e.target.value })}
                  placeholder="0"
                />
              </div>
              <div className="ljw-field">
                <label>Discount %</label>
                <input
                  type="number"
                  step="0.01"
                  value={item.discount_pct}
                  onChange={(e) => updateRow(idx, { discount_pct: e.target.value })}
                  placeholder="0"
                />
              </div>
              <div className="ljw-field">
                <label>Work Charge (₹)</label>
                <input
                  type="number"
                  step="0.01"
                  value={item.work_charge}
                  onChange={(e) => updateRow(idx, { work_charge: e.target.value })}
                  placeholder="0"
                />
              </div>
              <div className="ljw-field">
                <label>Note</label>
                <input
                  value={item.note}
                  onChange={(e) => updateRow(idx, { note: e.target.value })}
                  placeholder="Optional note"
                />
              </div>
              <div style={{ display: 'flex', gap: 10 }}>
                <ImageUploadField
                  label="Item Photo"
                  value={item.image_url}
                  onChange={(url) => handleItemImageUploaded(idx, url)}
                />
                <ImageUploadField
                  label="Test Photo"
                  value={item.test_image_url}
                  onChange={(url) => updateRow(idx, { test_image_url: url })}
                />
              </div>
            </div>

            <div
              style={{
                marginTop: 8,
                padding: '6px 10px',
                background: '#fbf3d9',
                borderRadius: 8,
                display: 'flex',
                gap: 16,
                flexWrap: 'wrap',
                fontSize: 12,
                color: '#4A0E18',
              }}
            >
              <span>Net: <strong>{weight(calc.net)}</strong></span>
              <span>Wastage: <strong>{weight(calc.ww)}</strong></span>
              <span>Final Wt: <strong>{weight(calc.fw)}</strong></span>
              <span>Gold Amt: <strong>{money(calc.ga)}</strong></span>
              <span>Item Total: <strong style={{ color: '#1F4B3F' }}>{money(calc.it)}</strong></span>
            </div>
          </div>
        );
      })}

      <button
        type="button"
        className="ljw-btn ljw-btn-outline"
        onClick={() => setItems((prev) => [...prev, createEmptyItem()])}
      >
        ➕ Add Another Item
      </button>
    </div>
  );
}
