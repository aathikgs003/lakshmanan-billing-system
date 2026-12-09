# Lakshmanan Jewel Works — Billing System (MERN Stack)

Converted from the WordPress plugin (`lakshmanan-jewel-works.php` v9.17.0) into a full **MERN** (**M**ongoDB, **E**xpress, **R**eact, **N**ode.js) application.

## Project Structure

```
ljw-billing-system/
├── package.json              # Root convenience scripts
├── server/                   # Node.js + Express + Mongoose API
│   ├── server.js             # Entry point (connects MongoDB, seeds default admin, starts Express)
│   ├── .env                  # Environment configuration
│   ├── uploads/ljw-orders/   # Uploaded item, test & payment proof images
│   └── src/
│       ├── app.js            # Express app, CORS, static uploads, routes
│       ├── seed.js           # Default admin seeder (`admin` / `admin123`)
│       ├── config/db.js      # Mongoose connection
│       ├── middleware/       # JWT auth (`auth.js`), Multer upload (`upload.js`)
│       ├── models/           # 11 Mongoose schemas (User, Rate, Bill, Advance, BillItem, ItemMaster, BalancePayment, GoldCredit, GoldCreditUsage, GoldCreditReturn, Setting)
│       ├── services/         # Gold credit sync/apply/return service
│       ├── utils/            # Old gold & item calculation engine, bill no generator
│       ├── controllers/      # REST controllers
│       └── routes/           # API routes (`/api/...`)
└── client/                   # React + Vite frontend
    ├── public/logos/         # Shop logos
    └── src/
        ├── api/client.js     # Axios instance with JWT interceptor
        ├── context/          # AuthContext, RatesContext
        ├── utils/            # INR formatters, item line calculator, INR words
        ├── components/       # Navbar, RateBar, ItemRowBuilder, SuccessPanel, 6 Tabs
        └── pages/            # BillingApp, BillViewPage, AdvanceReceiptPage, GoldCreditsPage, AdminDashboardPage, LoginPage
```

## Quick Start

1. Ensure **MongoDB** is running on `mongodb://127.0.0.1:27017/ljw_billing` (or update `server/.env`).
2. Start the backend API:
   ```bash
   npm run dev:server
   ```
3. Start the React frontend:
   ```bash
   npm run dev:client
   ```
4. Open `http://localhost:5173`.
   - Default staff login (for Admin Dashboard, Mark Delivered, Balance Payments, Gold Credit Returns): `admin` / `admin123`.
