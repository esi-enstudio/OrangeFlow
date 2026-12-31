<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>{{ $appName }} - Verification Code</title>
    <!--[if mso]>
    <style type="text/css">
        body, table, td { font-family: Arial, Helvetica, sans-serif !important; }
    </style>
    <![endif]-->
</head>
<body style="margin: 0; padding: 0; background-color: #f4f6f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased; color: #0f172a;">
    <div style="display: none; font-size: 1px; color: #f4f6f9; line-height: 1px; max-height: 0; max-width: 0; opacity: 0; overflow: hidden;">
        Your {{ $appName }} verification code is {{ $code }}. It expires in {{ $expiryMinutes }} {{ $expiryMinutes === 1 ? 'minute' : 'minutes' }}.
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width: 100%; background-color: #f4f6f9; margin: 0; padding: 32px 16px;">
        <tr>
            <td align="center" valign="top">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 560px; width: 100%; background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.08); overflow: hidden;">
                    <tr>
                        <td style="height: 5px; background-color: #EA580C; font-size: 0; line-height: 0;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td align="center" style="padding: 32px 32px 16px 32px;">
                            <h1 style="margin: 0; font-size: 20px; font-weight: 700; color: #0f172a; letter-spacing: -0.02em;">{{ $appName }}</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px 36px 28px 36px;">
                            <p style="margin: 0 0 12px 0; font-size: 16px; font-weight: 600; color: #0f172a; line-height: 1.5;">
                                Hello {{ $recipientName }},
                            </p>
                            <p style="margin: 0 0 24px 0; font-size: 14px; color: #475569; line-height: 1.65;">
                                Use the One-Time Password (OTP) below to verify your identity and complete your sign-in to <strong style="color: #0f172a;">{{ $appName }}</strong>.
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px 0;">
                                <tr>
                                    <td align="center" style="background-color: rgba(234, 88, 12, 0.06); border: 1.5px dashed rgba(234, 88, 12, 0.25); border-radius: 12px; padding: 22px 16px;">
                                        <p style="margin: 0 0 6px 0; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #EA580C;">
                                            Verification Code
                                        </p>
                                        <p style="margin: 0; font-family: 'Courier New', Courier, monospace; font-size: 34px; font-weight: 700; letter-spacing: 10px; color: #0f172a; line-height: 1.2; padding-left: 10px;">
                                            {{ $code }}
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin: 0 0 16px 0; font-size: 13px; color: #475569; line-height: 1.6; text-align: center;">
                                This code will expire in <strong style="color: #0f172a;">{{ $expiryMinutes }} {{ $expiryMinutes === 1 ? 'minute' : 'minutes' }}</strong>.
                                For your security, do not share this code with anyone.
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 22px 0;">
                                <tr>
                                    <td style="border-top: 1px solid #e2e8f0; font-size: 0; line-height: 0;">&nbsp;</td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="background-color: #f8fafc; border-left: 3px solid #EA580C; border-radius: 6px; padding: 12px 14px;">
                                        <p style="margin: 0; font-size: 12px; color: #64748b; line-height: 1.55;">
                                            <strong style="color: #0f172a;">Didn't request this?</strong> If you didn't request this verification code, you can safely ignore this email. Your account remains secure.
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 28px;">
                            <p style="margin: 0 0 6px 0; font-size: 12px; color: #64748b; line-height: 1.5;">
                                Need help? Contact our support team at
                                <a href="mailto:{{ $supportEmail }}" style="color: #EA580C; text-decoration: none; font-weight: 600;">{{ $supportEmail }}</a>
                            </p>
                            <p style="margin: 0; font-size: 11px; color: #64748b; line-height: 1.5;">
                                &copy; {{ date('Y') }} {{ $appName }}. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
