<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    <h1 style="margin:0 0 12px;font-size:20px;">Lời mời tham gia cửa hàng</h1>
    <p style="margin:0 0 12px;font-size:14px;">
      <strong>{{ $storeName }}</strong> mời bạn tham gia với vai trò nhân viên.
      Nhấn nút bên dưới để xác nhận. Liên kết dùng một lần và hết hạn sau 72 giờ.
    </p>
    @if (count($groupLabels) > 0)
      <p style="margin:0 0 8px;font-size:14px;"><strong>Nhóm quyền được giao:</strong></p>
      <ul style="margin:0 0 16px;padding-left:20px;font-size:14px;">
        @foreach ($groupLabels as $label)
          <li>{{ $label }}</li>
        @endforeach
      </ul>
    @endif
    <p style="margin:0 0 20px;">
      <a href="{{ $url }}"
         style="display:inline-block;background:#111827;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;font-size:14px;">
        Chấp nhận lời mời
      </a>
    </p>
    <p style="margin:0;color:#6b7280;font-size:12px;word-break:break-all;">{{ $url }}</p>
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      Email này được gửi tới <strong>{{ $email }}</strong>. Nếu bạn không mong đợi lời mời, hãy bỏ qua email này.
    </p>
  </div>
</body>
</html>
