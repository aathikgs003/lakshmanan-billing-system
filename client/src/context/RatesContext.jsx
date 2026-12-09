import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import api from '../api/client';

const RatesContext = createContext(null);

export function RatesProvider({ children }) {
  const [goldRate, setGoldRate] = useState(0);
  const [silverRate, setSilverRate] = useState(0);
  const [goldUpdatedAt, setGoldUpdatedAt] = useState(null);
  const [silverUpdatedAt, setSilverUpdatedAt] = useState(null);
  const [itemMaster, setItemMaster] = useState([]);

  const refreshRates = useCallback(async () => {
    try {
      const res = await api.get('/rates');
      if (res.data?.success) {
        if (res.data.gold) {
          setGoldRate(Number(res.data.gold.rate) || 0);
          setGoldUpdatedAt(res.data.gold.updatedAt);
        }
        if (res.data.silver) {
          setSilverRate(Number(res.data.silver.rate) || 0);
          setSilverUpdatedAt(res.data.silver.updatedAt);
        }
      }
    } catch (err) {
      console.error('Failed to load rates', err);
    }
  }, []);

  const refreshItemMaster = useCallback(async () => {
    try {
      const res = await api.get('/item-master');
      if (res.data?.success) {
        setItemMaster(res.data.items || []);
      }
    } catch (err) {
      console.error('Failed to load item master', err);
    }
  }, []);

  useEffect(() => {
    refreshRates();
    refreshItemMaster();
  }, [refreshRates, refreshItemMaster]);

  const saveRate = async (metal, rate, area = 'Madurai') => {
    const res = await api.post('/rates', { metal, rate, area });
    if (res.data?.success) {
      await refreshRates();
    }
    return res.data;
  };

  return (
    <RatesContext.Provider
      value={{
        goldRate,
        silverRate,
        goldUpdatedAt,
        silverUpdatedAt,
        itemMaster,
        refreshRates,
        refreshItemMaster,
        saveRate,
      }}
    >
      {children}
    </RatesContext.Provider>
  );
}

export function useRates() {
  return useContext(RatesContext);
}
