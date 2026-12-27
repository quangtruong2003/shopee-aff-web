<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f2ef;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;line-height:1.6;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">{{ $heading }} — {{ $siteName }}</div>
    <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#f5f2ef;">
        <tr>
            <td align="center" style="padding:32px 14px;">
                <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px;">
                    <tr>
                        <td style="height:6px;background-color:{{ $brandColor }};border-radius:16px 16px 0 0;font-size:0;line-height:0;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td style="background-color:#ffffff;border-left:1px solid #ece6e1;border-right:1px solid #ece6e1;padding:26px 32px 22px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                                <tr>
                                    @if (! empty($brandLogoUrl))
                                        <td width="44" valign="middle" style="width:44px;">
                                            <img src="{{ $brandLogoUrl }}" width="44" height="44" alt="{{ $siteName }}" style="display:block;width:44px;height:44px;border:0;border-radius:12px;">
                                        </td>
                                    @endif
                                    <td valign="middle" style="padding-left:12px;">
                                        <p style="margin:0;font-size:16px;line-height:1.3;font-weight:700;color:#1c1917;letter-spacing:-0.01em;">{{ $siteName }}</p>
                                        @if (! empty($brandSlogan))
                                            <p style="margin:3px 0 0;font-size:12px;line-height:1.45;color:#78716c;">{{ $brandSlogan }}</p>
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#ffffff;border-left:1px solid #ece6e1;border-right:1px solid #ece6e1;padding:0 32px 32px;">
                            <div style="height:1px;background-color:#f0ebe6;margin:0 0 26px;font-size:0;line-height:0;">&nbsp;</div>
                            <h1 style="margin:0 0 18px;font-size:24px;line-height:1.3;font-weight:800;color:#1c1917;letter-spacing:-0.02em;">{{ $heading }}</h1>

                            @if (! empty($greeting))
                                <p style="margin:0 0 14px;font-size:15px;line-height:1.65;font-weight:600;color:#292524;">{{ $greeting }}</p>
                            @endif

                            @foreach ($lines as $line)
                                <p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#44403c;">{{ $line }}</p>
                            @endforeach

                            @if (! empty($actionLabel) && ! empty($actionUrl))
                                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:26px 0 22px;">
                                    <tr>
                                        <td style="background-color:{{ $brandColor }};border-radius:10px;">
                                            <a href="{{ $actionUrl }}" style="display:inline-block;padding:14px 28px;font-size:15px;line-height:1.2;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">{{ $actionLabel }}</a>
                                        </td>
                                    </tr>
                                </table>
                                <div style="margin:0 0 22px;padding:14px 16px;background-color:#fff7f3;border:1px solid #f8ddd2;border-radius:10px;">
                                    <p style="margin:0 0 6px;font-size:11px;line-height:1.4;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;color:#9a301d;">Nếu nút trên không hoạt động</p>
                                    <p style="margin:0;font-size:12px;line-height:1.65;color:#57534e;word-break:break-all;">Hãy sao chép và dán đường dẫn này vào trình duyệt:<br><a href="{{ $actionUrl }}" style="color:{{ $brandColor }};text-decoration:underline;">{{ $actionUrl }}</a></p>
                                </div>
                            @endif

                            @if (! empty($outro))
                                <p style="margin:20px 0 0;font-size:13px;line-height:1.7;color:#78716c;">{{ $outro }}</p>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#faf7f5;border:1px solid #ece6e1;border-top:0;border-radius:0 0 16px 16px;padding:18px 32px;">
                            <p style="margin:0;font-size:12px;line-height:1.65;color:#78716c;">Email được gửi tự động từ <strong style="color:#44403c;">{{ $siteName }}</strong>. Vui lòng không trả lời trực tiếp email này.</p>
                        </td>
                    </tr>
                </table>
                <p style="margin:18px 0 0;font-size:11px;line-height:1.5;color:#a8a29e;">Nếu cần hỗ trợ, vui lòng liên hệ kênh hỗ trợ trên website.</p>
            </td>
        </tr>
    </table>
</body>
</html>
