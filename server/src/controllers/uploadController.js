export function uploadImage(req, res) {
  if (!req.file) {
    return res.status(400).json({ success: false, msg: 'No file uploaded' });
  }
  const url = `/uploads/ljw-orders/${req.file.filename}`;
  return res.json({ success: true, url, msg: 'Uploaded' });
}
