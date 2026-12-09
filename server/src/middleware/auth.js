import jwt from 'jsonwebtoken';
import User from '../models/User.js';

export function signToken(user) {
  return jwt.sign(
    { id: user._id.toString(), username: user.username, role: user.role },
    process.env.JWT_SECRET || 'ljw_dev_secret',
    { expiresIn: '7d' }
  );
}

/**
 * Require a valid JWT token and attach req.user.
 */
export async function requireAuth(req, res, next) {
  try {
    const authHeader = req.headers.authorization || '';
    const token = authHeader.startsWith('Bearer ') ? authHeader.slice(7) : null;
    if (!token) {
      return res.status(401).json({ success: false, msg: 'Authentication required' });
    }
    const decoded = jwt.verify(token, process.env.JWT_SECRET || 'ljw_dev_secret');
    const user = await User.findById(decoded.id).select('-passwordHash');
    if (!user) {
      return res.status(401).json({ success: false, msg: 'Invalid user token' });
    }
    req.user = user;
    next();
  } catch {
    return res.status(401).json({ success: false, msg: 'Invalid or expired token' });
  }
}

/**
 * Require admin/staff role.
 */
export function requireStaff(req, res, next) {
  return requireAuth(req, res, () => {
    if (!req.user || !['admin', 'staff'].includes(req.user.role)) {
      return res.status(403).json({ success: false, msg: 'Staff permission required' });
    }
    next();
  });
}
