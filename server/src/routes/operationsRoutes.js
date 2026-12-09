import { Router } from 'express';
import { getAdvanceById, addAdvance, updateAdvance, deleteAdvance } from '../controllers/advanceController.js';
import { addBalancePayment, deleteBalancePayment } from '../controllers/balancePaymentController.js';
import { lookupCustomer, getCustomerFullProfile, getAllCustomers } from '../controllers/customerController.js';
import { getGoldCreditsHistory, returnGoldCreditHandler } from '../controllers/goldCreditController.js';
import { getAdminDashboard, exportBillsCsv } from '../controllers/adminController.js';
import { requireStaff } from '../middleware/auth.js';

const router = Router();

// Advances
router.get('/advances/:id', getAdvanceById);
router.post('/advances', addAdvance);
router.put('/advances/:id', updateAdvance);
router.delete('/advances/:id', deleteAdvance);

// Balance Payments (staff only)
router.post('/balance-payments', requireStaff, addBalancePayment);
router.delete('/balance-payments/:id', requireStaff, deleteBalancePayment);

// Customers
router.get('/customers/lookup', lookupCustomer);
router.get('/customers/profile', getCustomerFullProfile);
router.get('/customers', getAllCustomers);

// Gold Credits
router.get('/gold-credits', getGoldCreditsHistory);
router.post('/gold-credits/:id/return', requireStaff, returnGoldCreditHandler);

// Admin Dashboard & CSV
router.get('/admin/dashboard', requireStaff, getAdminDashboard);
router.get('/admin/export-csv', requireStaff, exportBillsCsv);

export default router;
