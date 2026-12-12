<!doctype html>
<html lang="vi">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f6f4f1;color:#1c1713;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f4f1;padding:32px 16px">
<tr><td align="center">
<table role="presentation" width="100%" style="max-width:560px;background:#ffffff;border:1px solid #e7ded4;border-radius:16px;overflow:hidden">
<tr><td style="padding:28px 28px 8px"><div style="font-size:13px;letter-spacing:.12em;color:#b3401e;font-weight:700">HOÀN TIỀN SHOPEE</div>
<h1 style="margin:10px 0 0;font-size:22px;line-height:1.3">Xác thực lệnh rút tiền</h1></td></tr>
<tr><td style="padding:12px 28px 0;font-size:15px;line-height:1.6;color:#4a4038">
<p style="margin:0">Mã xác thực của bạn là:</p>
<div style="margin:16px 0;text-align:center;background:#fff7ed;border:1px solid #ffd9c2;border-radius:12px;padding:18px">
<span style="font-size:34px;font-weight:700;letter-spacing:.35em;color:#1c1713">{{ $otp }}</span>
</div>
<p style="margin:0">Mã có hiệu lực trong <strong>5 phút</strong>, chỉ dùng một lần cho lệnh rút dưới đây. Không chia sẻ mã này với bất kỳ ai — Hoàn Tiền Shopee không bao giờ yêu cầu OTP qua điện thoại hay chat.</p>
</td></tr>
<tr><td style="padding:20px 28px 4px">
<table role="presentation" width="100%" style="border-top:1px solid #efe6da;font-size:15px;line-height:1.9;color:#4a4038">
<tr><td>Số tiền rút</td><td align="right"><strong>{{ number_format($amountVnd, 0, ',', '.') }}đ</strong></td></tr>
<tr><td>Phí rút</td><td align="right">{{ number_format($feeVnd, 0, ',', '.') }}đ</td></tr>
<tr><td>Thực nhận</td><td align="right"><strong>{{ number_format($netAmountVnd, 0, ',', '.') }}đ</strong></td></tr>
<tr><td>Ngân hàng thụ hưởng</td><td align="right">{{ $bankLabel }} {{ $maskedAccount }}</td></tr>
</table>
</td></tr>
<tr><td style="padding:16px 28px 28px;font-size:13px;line-height:1.6;color:#8a7d70;border-top:1px solid #efe6da">
Nếu bạn không yêu cầu rút tiền, hãy bỏ qua email này và kiểm tra bảo mật tài khoản ngay. Đừng mở liên kết hay nhập mã OTP ở nơi không phải trang chính thức.
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
