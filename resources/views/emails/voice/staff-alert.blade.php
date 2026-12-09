<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Call back needed</title>
</head>
<body style="margin:0; padding:0; background-color:#f2f4f3; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f2f4f3;">
        <tr>
            <td align="center" style="padding: 32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px; background:#ffffff; border-radius:16px; overflow:hidden; box-shadow:0 2px 10px rgba(19,88,70,0.08);">
                    <tr>
                        <td style="background-color:#135846; padding:28px 32px;">
                            <span style="font-size:20px; font-weight:700; color:#ffffff;">{{ $organizationName }}</span>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px 32px 8px;">
                            <p style="margin:0 0 4px; font-size:13px; font-weight:600; letter-spacing:0.06em; text-transform:uppercase; color:#c97a2b;">Voice AI</p>
                            <h1 style="margin:0 0 16px; font-size:22px; line-height:1.3; color:#111827;">Call back needed</h1>
                            <p style="margin:0 0 20px; font-size:15px; color:#4b5563;">
                                The Voice AI agent took a reservation request that could not be booked. {{ $reason }}
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f9fafb; border-radius:12px; margin:0 0 20px;">
                                @foreach ($details as $label => $value)
                                    <tr>
                                        <td style="padding:8px 20px; font-size:13px; color:#6b7280; width:40%; vertical-align:top;">{{ $label }}</td>
                                        <td style="padding:8px 20px; font-size:14px; color:#111827;">{{ $value }}</td>
                                    </tr>
                                @endforeach
                            </table>

                            <p style="margin:0 0 24px; font-size:14px; color:#4b5563;">
                                @if ($guestTexted)
                                    The guest was sent a text saying the campground will call them.
                                @else
                                    The guest was not texted, so please call them as soon as you can.
                                @endif
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $reservationsUrl }}" style="display:inline-block; padding:13px 28px; background-color:#135846; color:#ffffff; text-decoration:none; border-radius:8px; font-size:15px; font-weight:600;">Open Reservations</a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
