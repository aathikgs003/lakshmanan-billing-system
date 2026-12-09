import { useState } from 'react';
import api from '../api/client';

export default function ImageUploadField({ label, value, onChange }) {
  const [uploading, setUploading] = useState(false);

  const handleFile = async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const fd = new FormData();
    fd.append('order_image', file);
    setUploading(true);
    try {
      const res = await api.post('/uploads/image', fd);
      if (res.data?.success) {
        onChange(res.data.url);
      }
    } catch (err) {
      alert(err.response?.data?.msg || 'Upload failed');
    } finally {
      setUploading(false);
    }
  };

  return (
    <div className="ljw-field">
      {label && <label>{label}</label>}
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
        <label className="ljw-btn ljw-btn-outline" style={{ padding: '6px 10px', fontSize: 12, margin: 0 }}>
          {uploading ? 'Uploading...' : '📷 Upload Photo'}
          <input type="file" accept="image/*" onChange={handleFile} style={{ display: 'none' }} />
        </label>
        {value && (
          <>
            <a href={value} target="_blank" rel="noreferrer">
              <img
                src={value}
                alt="Preview"
                style={{ width: 38, height: 38, objectFit: 'cover', borderRadius: 6, border: '1px solid #E4C567' }}
              />
            </a>
            <button
              type="button"
              onClick={() => onChange('')}
              style={{ background: 'none', border: 'none', color: '#B23A2E', cursor: 'pointer', fontSize: 12, fontWeight: 700 }}
            >
              ✕
            </button>
          </>
        )}
      </div>
    </div>
  );
}
