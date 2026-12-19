<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>You're invited to the Greyon admin panel</title>
    <!--[if mso]>
    <style type="text/css">
        body, table, td, a { font-family: Georgia, 'Times New Roman', serif !important; }
    </style>
    <![endif]-->
    <style type="text/css">
        body { margin: 0 !important; padding: 0 !important; width: 100% !important; }
        table { border-collapse: collapse; }
        img { border: 0; outline: none; text-decoration: none; }
        a { color: #4a5a4a; }
        @media only screen and (max-width: 620px) {
            .email-shell { width: 100% !important; }
            .email-pad { padding-left: 22px !important; padding-right: 22px !important; }
            .email-title { font-size: 26px !important; line-height: 32px !important; }
            .email-btn a { display: block !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#faf8f6;width:100%;">
    <div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#faf8f6;">
        @if ($inviterName)
            {{ $inviterName }} invited you to the Greyon admin panel.
        @else
            You were invited to the Greyon admin panel.
        @endif
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#faf8f6;width:100%;">
        <tr>
            <td align="center" style="padding:28px 12px;">
                <table role="presentation" class="email-shell" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #e4d5c0;">
                    <tr>
                        <td align="center" bgcolor="#4a5a4a" style="background-color:#4a5a4a;padding:28px 32px 24px;">
                            <p style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:28px;line-height:32px;letter-spacing:0.28em;color:#faf8f6;font-weight:normal;">GREYON</p>
                            <p style="margin:10px 0 0;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:14px;letter-spacing:0.18em;text-transform:uppercase;color:#e4d5c0;">Always on, always home</p>
                        </td>
                    </tr>
                    <tr>
                        <td bgcolor="#c4a35a" style="background-color:#c4a35a;height:4px;font-size:0;line-height:0;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td class="email-pad" style="padding:36px 40px 12px;background-color:#ffffff;">
                            <p style="margin:0 0 10px;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:14px;letter-spacing:0.16em;text-transform:uppercase;color:#8f7340;">Staff invitation</p>
                            <h1 class="email-title" style="margin:0 0 18px;font-family:Georgia,'Times New Roman',serif;font-size:30px;line-height:36px;font-weight:normal;color:#454c4b;">You're invited</h1>

                            @if ($inviteeName)
                                <p style="margin:0 0 14px;font-family:Georgia,'Times New Roman',serif;font-size:16px;line-height:26px;color:#454c4b;">Hello {{ $inviteeName }},</p>
                            @endif

                            <p style="margin:0 0 22px;font-family:Georgia,'Times New Roman',serif;font-size:16px;line-height:26px;color:#454c4b;">
                                @if ($inviterName)
                                    {{ $inviterName }} invited you to the Greyon admin panel.
                                @else
                                    You were invited to the Greyon admin panel.
                                @endif
                            </p>

                            @if ($seatNames !== [] || $locationNames !== [] || $hotelNames !== [])
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#faf8f6;border:1px solid #e4d5c0;margin:0 0 26px;">
                                    @if ($seatNames !== [])
                                        <tr>
                                            <td style="padding:14px 18px 6px;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:14px;letter-spacing:0.12em;text-transform:uppercase;color:#7a736a;">Seat</td>
                                        </tr>
                                        <tr>
                                            <td style="padding:0 18px 14px;font-family:Georgia,'Times New Roman',serif;font-size:16px;line-height:24px;color:#454c4b;">{{ implode(', ', $seatNames) }}</td>
                                        </tr>
                                    @endif
                                    @if ($locationNames !== [])
                                        <tr>
                                            <td style="padding:{{ $seatNames !== [] ? '0' : '14px' }} 18px 6px;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:14px;letter-spacing:0.12em;text-transform:uppercase;color:#7a736a;">Destination</td>
                                        </tr>
                                        <tr>
                                            <td style="padding:0 18px 14px;font-family:Georgia,'Times New Roman',serif;font-size:16px;line-height:24px;color:#454c4b;">{{ implode(', ', $locationNames) }}</td>
                                        </tr>
                                    @endif
                                    @if ($hotelNames !== [])
                                        <tr>
                                            <td style="padding:{{ ($seatNames !== [] || $locationNames !== []) ? '0' : '14px' }} 18px 6px;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:14px;letter-spacing:0.12em;text-transform:uppercase;color:#7a736a;">Hotel</td>
                                        </tr>
                                        <tr>
                                            <td style="padding:0 18px 16px;font-family:Georgia,'Times New Roman',serif;font-size:16px;line-height:24px;color:#454c4b;">{{ implode(', ', $hotelNames) }}</td>
                                        </tr>
                                    @endif
                                </table>
                            @endif

                            <table role="presentation" class="email-btn" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px;">
                                <tr>
                                    <td align="center" bgcolor="#4a5a4a" style="background-color:#4a5a4a;">
                                        <a href="{{ $inviteUrl }}" style="display:inline-block;padding:14px 28px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:18px;font-weight:bold;letter-spacing:0.04em;color:#ffffff;text-decoration:none;">Accept invitation</a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0 0 22px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:20px;color:#7a736a;">
                                If the button does not work, copy this link into your browser:<br>
                                <a href="{{ $inviteUrl }}" style="color:#4a5a4a;word-break:break-all;">{{ $inviteUrl }}</a>
                            </p>

                            <p style="margin:0 0 12px;font-family:Georgia,'Times New Roman',serif;font-size:15px;line-height:24px;color:#454c4b;">
                                Sign in with Google using this exact email address: <strong style="font-weight:bold;">{{ $inviteeEmail }}</strong>. Other Google accounts are refused.
                            </p>

                            <p style="margin:0 0 8px;font-family:Georgia,'Times New Roman',serif;font-size:15px;line-height:24px;color:#454c4b;">
                                This invitation works once
                                @if ($expiresOn)
                                    and expires on {{ $expiresOn }}.
                                @else
                                    .
                                @endif
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-pad" bgcolor="#faf8f6" style="background-color:#faf8f6;padding:22px 40px 26px;border-top:1px solid #e4d5c0;">
                            <p style="margin:0 0 8px;font-family:Georgia,'Times New Roman',serif;font-size:14px;line-height:20px;letter-spacing:0.18em;color:#4a5a4a;">GREYON</p>
                            <p style="margin:0 0 6px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;color:#7a736a;">This is a no-reply message from Greyon. Please do not reply to this email.</p>
                            <p style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;color:#7a736a;">If you didn't expect this invitation, you can ignore it.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
