import { Router } from 'express';
import {
  searchBills,
  getBillById,
  saveNewBill,
  saveDirectBill,
  saveFinalBill,
  updateOrderStatus,
  markDelivered,
} from '../controllers/billController.js';
import { deleteBill } from '../controllers/adminController.js';
import { requireStaff } from '../middleware/auth.js';

const router = Router();

router.get('/search', searchBills);
router.get('/:id', getBillById);
router.post('/new', saveNewBill);
router.post('/direct', saveDirectBill);
router.post('/:id/final', saveFinalBill);
router.patch('/:id/status', requireStaff, updateOrderStatus);
router.post('/:id/deliver', requireStaff, markDelivered);
router.delete('/:id', requireStaff, deleteBill);

export default router;
