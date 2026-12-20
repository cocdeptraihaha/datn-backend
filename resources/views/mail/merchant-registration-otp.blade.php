<!DOCTYPE html>
<html lang="vi">
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;padding:24px;">
    <h1 style="margin:0 0 12px;font-size:20px;">Xác minh đăng ký tài khoản</h1>
    <p style="margin:0 0 16px;font-size:14px;">
      Dùng mã bên dưới để xác minh email <strong>{{ $email }}</strong> khi đăng ký tài khoản merchant Tenantify.
      Mã hết hạn sau {{ $expiresInMinutes }} phút và chỉ dùng được một lần.
    </p>
    <p style="margin:0 0 20px;font-size:20px;color:#111827;">Mã xác minh: <strong>{{ $code }}</strong></p>
    <p style="margin:0;color:#6b7280;font-size:12px;">
      Nếu bạn không yêu cầu mã này, bỏ qua email.
    </p>
  </div>
</body>
</html>
