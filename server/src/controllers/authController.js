import bcrypt from 'bcryptjs';
import User from '../models/User.js';
import { signToken } from '../middleware/auth.js';

export async function login(req, res) {
  try {
    const { username, password } = req.body;
    if (!username || !password) {
      return res.status(400).json({ success: false, msg: 'Username and password required' });
    }
    const user = await User.findOne({ username: String(username).trim().toLowerCase() });
    if (!user || !(await user.comparePassword(password))) {
      return res.status(401).json({ success: false, msg: 'Invalid username or password' });
    }
    const token = signToken(user);
    return res.json({
      success: true,
      token,
      user: { id: user._id, username: user.username, name: user.name, role: user.role },
    });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}

export async function me(req, res) {
  return res.json({ success: true, user: req.user });
}

export async function changePassword(req, res) {
  try {
    const { currentPassword, newPassword } = req.body;
    if (!currentPassword || !newPassword || newPassword.length < 6) {
      return res.status(400).json({ success: false, msg: 'New password must be at least 6 characters' });
    }
    const user = await User.findById(req.user._id);
    if (!user || !(await user.comparePassword(currentPassword))) {
      return res.status(400).json({ success: false, msg: 'Current password is incorrect' });
    }
    user.passwordHash = await bcrypt.hash(newPassword, 10);
    await user.save();
    return res.json({ success: true, msg: 'Password updated' });
  } catch (err) {
    return res.status(500).json({ success: false, msg: err.message });
  }
}
