<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    <h1 style="margin:0 0 12px;font-size:20px;">Đặt lại mật khẩu</h1>
    <p style="margin:0 0 16px;font-size:14px;">
      Có yêu cầu đặt lại mật khẩu cho tài khoản khách hàng <strong>{{ $email }}</strong>.
      Nhấn nút bên dưới để tạo mật khẩu mới. Liên kết hết hạn sau 60 phút.
    </p>
    <p style="margin:0 0 20px;">
      <a href="{{ $url }}"
         style="display:inline-block;background:#111827;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;font-size:14px;">
        Đặt lại mật khẩu
      </a>
    </p>
    <p style="margin:0;color:#6b7280;font-size:12px;word-break:break-all;">{{ $url }}</p>
    <p style="margin:16px 0 0;color:#6b7280;font-size:12px;">
      Nếu bạn không yêu cầu, bỏ qua email này. Mật khẩu hiện tại không thay đổi.
    </p>
  </div>
</body>
</html>
