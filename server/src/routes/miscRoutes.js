import { Router } from 'express';
import { getRates, saveRate } from '../controllers/rateController.js';
import { uploadImage } from '../controllers/uploadController.js';
import { uploadOrderImage } from '../middleware/upload.js';
import { getPosterSettings, savePosterSettings } from '../controllers/posterController.js';
import { getItemMaster, saveItemMasterItem, deleteItemMasterItem } from '../controllers/itemMasterController.js';
import { requireStaff } from '../middleware/auth.js';

const router = Router();

router.get('/rates', getRates);
router.post('/rates', saveRate);

router.post('/uploads/image', uploadOrderImage.single('order_image'), uploadImage);

router.get('/item-master', getItemMaster);
router.post('/item-master', saveItemMasterItem);
router.delete('/item-master/:id', requireStaff, deleteItemMasterItem);

router.get('/poster/settings', getPosterSettings);
router.post('/poster/settings', savePosterSettings);

export default router;
