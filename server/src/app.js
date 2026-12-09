import express from 'express';
import cors from 'cors';
import morgan from 'morgan';
import path from 'path';
import { fileURLToPath } from 'url';
import { UPLOADS_DIR } from './middleware/upload.js';
import authRoutes from './routes/authRoutes.js';
import billRoutes from './routes/billRoutes.js';
import miscRoutes from './routes/miscRoutes.js';
import operationsRoutes from './routes/operationsRoutes.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const app = express();

app.use(
  cors({
    origin: process.env.CLIENT_URL || 'http://localhost:5173',
    credentials: true,
  })
);
app.use(express.json({ limit: '10mb' }));
app.use(express.urlencoded({ extended: true }));
app.use(morgan('dev'));

// Serve uploaded order/item/payment proof images
app.use('/uploads/ljw-orders', express.static(UPLOADS_DIR));

// Health check
app.get('/api/health', (_req, res) => {
  res.json({ success: true, status: 'ok', service: 'LJW Billing MERN API' });
});

// API routes
app.use('/api/auth', authRoutes);
app.use('/api/bills', billRoutes);
app.use('/api', miscRoutes);
app.use('/api', operationsRoutes);

// Global error handler (including multer file upload errors)
app.use((err, _req, res, _next) => {
  console.error(err);
  res.status(err.status || 400).json({
    success: false,
    msg: err.message || 'Server error',
  });
});

export default app;
