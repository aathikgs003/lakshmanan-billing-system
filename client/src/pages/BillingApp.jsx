import { useState } from 'react';
import RateBar from '../components/RateBar';
import NewBillTab from '../components/tabs/NewBillTab';
import AddAdvanceTab from '../components/tabs/AddAdvanceTab';
import FinalBillingTab from '../components/tabs/FinalBillingTab';
import NewSaleTab from '../components/tabs/NewSaleTab';
import CustomerDetailTab from '../components/tabs/CustomerDetailTab';
import RatePosterTab from '../components/tabs/RatePosterTab';

const TABS = [
  { id: 'tab1', icon: '📥', title: 'New Bill', sub: 'Old Gold Receipt' },
  { id: 'tab2', icon: '💰', title: 'Add Advance', sub: 'To Existing Bill' },
  { id: 'tab3', icon: '💍', title: 'Final Billing', sub: 'Items & Settlement' },
  { id: 'tab4', icon: '💎', title: 'New Sale', sub: 'Cash → Multi-Item' },
  { id: 'tab5', icon: '🔎', title: 'Customer Detail', sub: 'Name / Phone' },
  { id: 'tab6', icon: '🖼️', title: 'Rate Poster', sub: 'Daily Rate PNG' },
];

export default function BillingApp() {
  const [activeTab, setActiveTab] = useState(() => localStorage.getItem('ljw_active_tab') || 'tab1');

  const switchTab = (id) => {
    setActiveTab(id);
    localStorage.setItem('ljw_active_tab', id);
  };

  return (
    <div className="ljw-container">
      <RateBar />

      <div className="ljw-tabs">
        {TABS.map((t) => (
          <div
            key={t.id}
            className={`ljw-tab ${activeTab === t.id ? 'active' : ''}`}
            onClick={() => switchTab(t.id)}
          >
            <div>{t.icon} {t.title}</div>
            <small>{t.sub}</small>
          </div>
        ))}
      </div>

      {activeTab === 'tab1' && <NewBillTab />}
      {activeTab === 'tab2' && <AddAdvanceTab />}
      {activeTab === 'tab3' && <FinalBillingTab />}
      {activeTab === 'tab4' && <NewSaleTab />}
      {activeTab === 'tab5' && <CustomerDetailTab />}
      {activeTab === 'tab6' && <RatePosterTab />}
    </div>
  );
}
