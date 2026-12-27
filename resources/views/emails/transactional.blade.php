<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:24px 12px;background-color:#f5f5f4;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;line-height:1.6;">
    <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:560px;margin:0 auto;background-color:#ffffff;border:1px solid #e7e5e4;border-radius:8px;">
        <tr>
            <td style="padding:28px 28px 20px;">
                <p style="margin:0 0 8px;font-size:12px;letter-spacing:0.04em;text-transform:uppercase;color:#78716c;">{{ $siteName }}</p>
                <h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;font-weight:600;color:#1c1917;">{{ $heading }}</h1>

                @if (! empty($greeting))
                    <p style="margin:0 0 12px;font-size:15px;color:#292524;">{{ $greeting }}</p>
                @endif

                @foreach ($lines as $line)
                    <p style="margin:0 0 12px;font-size:15px;color:#292524;">{{ $line }}</p>
                @endforeach

                @if (! empty($actionLabel) && ! empty($actionUrl))
                    <p style="margin:22px 0;">
                        <a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 22px;background-color:#1c1917;color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;font-weight:600;">{{ $actionLabel }}</a>
                    </p>
                    <p style="margin:0 0 12px;font-size:13px;color:#57534e;word-break:break-all;">
                        Nếu nút trên không hoạt động, hãy sao chép và dán đường dẫn sau vào trình duyệt:<br>
                        <a href="{{ $actionUrl }}" style="color:#44403c;">{{ $actionUrl }}</a>
                    </p>
                @endif

                @if (! empty($outro))
                    <p style="margin:16px 0 0;font-size:14px;color:#57534e;">{{ $outro }}</p>
                @endif
            </td>
        </tr>
        <tr>
            <td style="padding:14px 28px;border-top:1px solid #f0efed;font-size:12px;color:#78716c;">
                Email thông báo tự động từ {{ $siteName }}.
            </td>
        </tr>
    </table>
</body>
</html>
