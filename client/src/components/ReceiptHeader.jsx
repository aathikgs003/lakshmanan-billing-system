export default function ReceiptHeader() {
  return (
    <div className="rcpt-header">
      <div className="rcpt-header-inner">
        <img src="/logos/logo-left.png" alt="Logo" className="rcpt-logo" onError={(e) => (e.target.style.display = 'none')} />
        <div className="rcpt-brand">
          <div style={{ fontSize: 13, color: '#E4C567', fontWeight: 700 }}>உ · ஓம் சக்தி</div>
          <div className="rcpt-brand-name">லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</div>
          <div className="rcpt-brand-sub">Lakshmanan Jewel Works</div>
          <div style={{ fontSize: 12, color: '#FFE9A8', marginTop: 4 }}>
            மெயின்ரோடு, ஆவுடையானூர் - 627 808 · தென்காசி மாவட்டம்
          </div>
          <div style={{ fontSize: 12, color: '#FFE9A8', marginTop: 4 }}>
            உரிமையாளர்: <strong style={{ color: '#E4C567' }}>T.L. சூரியநாதன்</strong> · ☎ 94863 37947
          </div>
          <div
            style={{
              background: 'rgba(0,0,0,.35)',
              color: '#E4C567',
              padding: '4px 12px',
              marginTop: 6,
              fontSize: 12,
              fontWeight: 600,
              borderRadius: 6,
              border: '1px solid rgba(228,197,103,.4)',
              display: 'inline-block',
            }}
          >
            916 ஹால்மார்க் 22 ct நகைகள் செய்து தரப்படும்
          </div>
        </div>
        <img src="/logos/logo-right.png" alt="916" className="rcpt-logo" onError={(e) => (e.target.style.display = 'none')} />
      </div>
    </div>
  );
}
