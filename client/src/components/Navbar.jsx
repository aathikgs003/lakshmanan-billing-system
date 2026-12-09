import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';

export default function Navbar() {
  const { user, isStaff, logout } = useAuth();
  const { pathname } = useLocation();

  return (
    <header className="ljw-topbar no-print">
      <Link to="/" className="ljw-brand-pill">
        <img src="/logos/logo-left.png" alt="LJW" onError={(e) => (e.target.style.display = 'none')} />
        <div>
          <div style={{ fontWeight: 800, fontSize: 16, lineHeight: 1.1 }}>லெட்சுமணன் ஜுவல் ஒர்க்ஸ்</div>
          <div style={{ fontSize: 11, color: '#FFE9A8', letterSpacing: 1 }}>LAKSHMANAN JEWEL WORKS</div>
        </div>
      </Link>

      <nav className="ljw-nav-links">
        <Link to="/" className={`ljw-nav-link ${pathname === '/' ? 'active' : ''}`}>
          💎 Billing App
        </Link>
        <Link to="/gold-credits" className={`ljw-nav-link ${pathname === '/gold-credits' ? 'active' : ''}`}>
          🪙 Gold Credits
        </Link>
        <Link to="/admin" className={`ljw-nav-link ${pathname === '/admin' ? 'active' : ''}`}>
          📋 Admin Bills
        </Link>
        {isStaff ? (
          <button type="button" onClick={logout} className="ljw-nav-link" title={`Logged in as ${user?.username}`}>
            🔓 Logout ({user?.username})
          </button>
        ) : (
          <Link to="/login" className={`ljw-nav-link ${pathname === '/login' ? 'active' : ''}`}>
            🔐 Staff Login
          </Link>
        )}
      </nav>
    </header>
  );
}
