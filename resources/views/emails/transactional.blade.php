<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background-color:#fafaf9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;line-height:1.6;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">{{ $heading }} — {{ $siteName }}</div>
    <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#fafaf9;">
        <tr>
            <td align="center" style="padding:40px 16px;">
                <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px;">
                    <tr>
                        <td style="background-color:#ffffff;border:1px solid #e7e5e4;border-radius:18px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                                <tr>
                                    <td align="center" style="padding:34px 36px 0;">
                                        @if (! empty($brandLogoUrl))
                                            <img src="{{ $brandLogoUrl }}" width="52" height="52" alt="{{ $siteName }}" style="display:block;width:52px;height:52px;margin:0 auto;border:0;border-radius:14px;">
                                        @endif
                                        <p style="margin:12px 0 0;font-size:16px;line-height:1.3;font-weight:700;color:#1c1917;letter-spacing:-0.01em;">{{ $siteName }}</p>
                                        @if (! empty($brandSlogan))
                                            <p style="margin:4px 0 0;font-size:12px;line-height:1.5;color:#78716c;">{{ $brandSlogan }}</p>
                                        @endif
                                        <div style="width:34px;height:3px;margin:20px auto 0;background-color:{{ $brandColor }};border-radius:999px;font-size:0;line-height:0;">&nbsp;</div>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center" style="padding:26px 40px 4px;">
                                        <h1 style="margin:0 0 18px;font-size:26px;line-height:1.3;font-weight:800;color:#1c1917;letter-spacing:-0.02em;">{{ $heading }}</h1>

                                        @if (! empty($greeting))
                                            <p style="margin:0 0 12px;font-size:15px;line-height:1.65;font-weight:600;color:#292524;">{{ $greeting }}</p>
                                        @endif

                                        @foreach ($lines as $line)
                                            <p style="margin:0 0 12px;font-size:15px;line-height:1.7;color:#57534e;">{{ $line }}</p>
                                        @endforeach
                                    </td>
                                </tr>

                                @if (! empty($actionLabel) && ! empty($actionUrl))
                                    <tr>
                                        <td align="center" style="padding:14px 36px 4px;">
                                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
                                                <tr>
                                                    <td align="center" bgcolor="{{ $brandColor }}" style="background-color:{{ $brandColor }};border-radius:12px;">
                                                        <a href="{{ $actionUrl }}" style="display:inline-block;min-width:220px;padding:15px 34px;font-size:15px;line-height:1.2;font-weight:700;color:#ffffff;text-decoration:none;text-align:center;border-radius:12px;">{{ $actionLabel }}</a>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                @endif

                                @if (! empty($outro))
                                    <tr>
                                        <td align="center" style="padding:20px 40px 30px;">
                                            <p style="margin:0;font-size:13px;line-height:1.7;color:#78716c;">{{ $outro }}</p>
                                        </td>
                                    </tr>
                                @endif
                                <tr>
                                    <td style="height:1px;background-color:#e7e5e4;font-size:0;line-height:0;">&nbsp;</td>
                                </tr>
                                <tr>
                                    <td align="center" style="padding:18px 36px 22px;background-color:#fffffe;border-radius:0 0 18px 18px;">
                                        <p style="margin:0;font-size:12px;line-height:1.6;color:#78716c;">Email được gửi tự động từ <span style="color:#57534e;font-weight:600;">{{ $siteName }}</span>. Vui lòng không trả lời trực tiếp email này.</p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
                <p style="margin:18px 0 0;font-size:11px;line-height:1.5;color:#8c8680;">Cần hỗ trợ? Vui lòng liên hệ kênh hỗ trợ trên website.</p>
            </td>
        </tr>
    </table>
</body>
</html>
