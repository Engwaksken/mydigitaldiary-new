<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $siteName }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f7f6;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f4f7f6;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:620px;background:#ffffff;border-radius:12px;overflow:hidden;">
                <tr><td style="height:6px;background:{{ $primaryColor }};font-size:0;line-height:0;">&nbsp;</td></tr>
                <tr>
                    <td align="center" style="padding:28px 24px 12px;">
                        @if (! empty($logoUrl))
                            <img src="{{ $logoUrl }}" alt="" style="display:block;max-width:110px;max-height:60px;margin:0 auto 12px;border:0;">
                        @endif
                        <div style="font-size:22px;font-weight:700;color:#111827;">{{ $siteName }}</div>
                    </td>
                </tr>
                <tr><td style="padding:12px 28px 24px;word-break:break-word;">{{ $body }}</td></tr>
            </table>
            <div style="max-width:620px;font-size:12px;line-height:1.6;color:#6b7280;text-align:center;padding:18px 20px 0;">
                You're getting this because you have a {{ $siteName }} account.<br>
                <a href="{{ $unsubscribeUrl }}" style="color:#6b7280;text-decoration:underline;">Unsubscribe from these emails</a>
            </div>
        </td>
    </tr>
</table>
</body>
</html>
