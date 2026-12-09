import { BrowserRouter, Route, Routes } from 'react-router-dom';
import { AuthProvider } from './context/AuthContext';
import { RatesProvider } from './context/RatesContext';
import Navbar from './components/Navbar';
import BillingApp from './pages/BillingApp';
import BillViewPage from './pages/BillViewPage';
import AdvanceReceiptPage from './pages/AdvanceReceiptPage';
import GoldCreditsPage from './pages/GoldCreditsPage';
import AdminDashboardPage from './pages/AdminDashboardPage';
import LoginPage from './pages/LoginPage';

export default function App() {
  return (
    <AuthProvider>
      <RatesProvider>
        <BrowserRouter>
          <Navbar />
          <Routes>
            <Route path="/" element={<BillingApp />} />
            <Route path="/bill/:id" element={<BillViewPage />} />
            <Route path="/advance/:id" element={<AdvanceReceiptPage />} />
            <Route path="/gold-credits" element={<GoldCreditsPage />} />
            <Route path="/admin" element={<AdminDashboardPage />} />
            <Route path="/login" element={<LoginPage />} />
          </Routes>
        </BrowserRouter>
      </RatesProvider>
    </AuthProvider>
  );
}
