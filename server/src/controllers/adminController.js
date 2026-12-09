import Bill from '../models/Bill.js';
import Advance from '../models/Advance.js';
import BillItem from '../models/BillItem.js';
import BalancePayment from '../models/BalancePayment.js';
import { todayISO } from '../utils/calculations.js';

export async function getAdminDashboard(req, res) {
  try {
    const search = String(req.query.search || '').trim();
    const dateFrom = String(req.query.from || '').trim();
    const dateTo = String(req.query.to || '').trim();
    const phase = String(req.query.phase || '').trim();

    const today = todayISO();

    const [totalBills, revAgg, pendAgg, todayCount, openOrders] = await Promise.all([
      Bill.countDocuments(),
      Bill.aggregate([
        { $match: { billPhase: 'final' } },
        { $group: { _id: null, total: { $sum: '$grandTotal' } } },
      ]),
      Bill.aggregate([
        { $match: { balanceAmount: { $gt: 0 } } },
        { $group: { _id: null, total: { $sum: '$balanceAmount' } } },
      ]),
      Bill.countDocuments({ billDate: today }),
      Bill.countDocuments({ orderStatus: { $nin: ['delivered', 'settled'] } }),
    ]);

    const filter = {};
    if (search) {
      const regex = new RegExp(search.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i');
      filter.$or = [{ customerName: regex }, { customerPhone: regex }, { billNo: regex }];
    }
    if (dateFrom || dateTo) {
      filter.billDate = {};
      if (dateFrom) filter.billDate.$gte = dateFrom;
      if (dateTo) filter.billDate.$lte = dateTo;
    }
    if (phase) filter.billPhase = phase;

    const bills = await Bill.find(filter).sort({ createdAt: -1 }).limit(200);

    return res.json({
      success: true,
      kpis: {
        totalBills,
        totalRevenue: revAgg[0]?.total || 0,
        totalPending: pendAgg[0]?.total || 0,
        todayCount,
        openOrders,
      },
      bills,
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function deleteBill(req, res) {
  try {
    const { id } = req.params;
    const bill = await Bill.findById(id);
    if (!bill) return res.status(404).json({ success: false, msg: 'Bill not found' });

    await Promise.all([
      Bill.findByIdAndDelete(id),
      Advance.deleteMany({ billId: id }),
      BillItem.deleteMany({ billId: id }),
      BalancePayment.deleteMany({ billId: id }),
    ]);

    return res.json({ success: true, msg: 'Bill deleted.' });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function exportBillsCsv(_req, res) {
  try {
    const rows = await Bill.find().sort({ createdAt: -1 });
    const header = [
      'Bill No',
      'Phase',
      'Date',
      'Customer',
      'Phone',
      'Village',
      'Old Wt',
      'Purity%',
      'Net 916',
      'Grand Total',
      'Advance',
      'Discount',
      'Balance',
      'Status',
      'Delivered At',
    ];
    const escapeCsv = (val) => {
      const s = String(val ?? '');
      if (/[",\n]/.test(s)) return `"${s.replace(/"/g, '""')}"`;
      return s;
    };
    const lines = [header.join(',')];
    for (const b of rows) {
      lines.push(
        [
          b.billNo,
          b.billPhase,
          b.billDate,
          b.customerName,
          b.customerPhone,
          b.customerVillage,
          b.oldWeight,
          b.oldPurity,
          b.net916,
          b.grandTotal,
          b.advanceTotal,
          b.discountAmount ?? 0,
          b.balanceAmount,
          b.orderStatus,
          b.deliveredAt ? new Date(b.deliveredAt).toISOString() : '',
        ]
          .map(escapeCsv)
          .join(',')
      );
    }

    const filename = `ljw-bills-${todayISO().replace(/-/g, '')}.csv`;
    res.setHeader('Content-Type', 'text/csv; charset=utf-8');
    res.setHeader('Content-Disposition', `attachment; filename=${filename}`);
    return res.send(lines.join('\n'));
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
