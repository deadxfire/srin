<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>[[ $subject ?? 'Notification' ]]</title>
    <style>
        body, table, td, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
        table, td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
        img { -ms-interpolation-mode: bicubic; border: 0; outline: none; text-decoration: none; }
        body { margin: 0; padding: 0; width: 100% !important; height: 100% !important; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #334155; }
        .wrapper { width: 100%; table-layout: fixed; background-color: #f1f5f9; padding: 40px 0; }
        .main-card { max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03); border: 1px solid #e2e8f0; }
        .header { background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%); padding: 32px 40px; text-align: center; }
        .header h1 { margin: 0; color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: -0.5px; }
        .header p { margin: 6px 0 0; color: #bae6fd; font-size: 14px; }
        .content { padding: 40px; line-height: 1.7; font-size: 15px; color: #334155; }
        .greeting { font-size: 18px; font-weight: 600; color: #0f172a; margin-top: 0; margin-bottom: 16px; }
        .message-box { background-color: #f8fafc; border-left: 4px solid #0284c7; padding: 16px 20px; border-radius: 0 8px 8px 0; margin: 24px 0; font-size: 15px; }
        .btn-container { text-align: center; margin: 32px 0; }
        .btn { display: inline-block; background-color: #0284c7; color: #ffffff !important; font-weight: 600; font-size: 15px; padding: 14px 32px; text-decoration: none; border-radius: 8px; box-shadow: 0 2px 4px rgba(2, 132, 199, 0.2); }
        .data-table { width: 100%; border-collapse: collapse; margin: 24px 0; font-size: 14px; }
        .data-table td { padding: 10px 14px; border-bottom: 1px solid #e2e8f0; }
        .data-table td.label { font-weight: 600; color: #64748b; width: 35%; background-color: #f8fafc; }
        .data-table td.value { color: #0f172a; white-space: pre-line; }
        .note { font-size: 13px; color: #64748b; margin-top: 24px; padding-top: 16px; border-top: 1px dashed #e2e8f0; }
        .footer { background-color: #f8fafc; padding: 24px 40px; text-align: center; font-size: 13px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
        .footer a { color: #0284c7; text-decoration: none; }
        @media only screen and (max-width: 620px) {
            .content, .header, .footer { padding: 24px 20px !important; }
            .btn { display: block !important; width: auto !important; }
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <table class="main-card" width="100%" cellpadding="0" cellspacing="0" role="presentation">
            <!-- Header -->
            <tr>
                <td class="header">
                    <h1>[[ config('name', 'Srin Engine') ]]</h1>
                    [if !empty($headline)]
                        <p>[[ $headline ]]</p>
                    [ifend]
                </td>
            </tr>

            <!-- Main Body -->
            <tr>
                <td class="content">
                    <p class="greeting">Hello [[ $name ?? 'Valued Customer' ]],</p>

                    [if !empty($message)]
                        <p style="white-space: pre-line;">[[ $message ]]</p>
                    [ifend]

                    [if !empty($highlight)]
                        <div class="message-box">
                            <strong>[[ $highlight_title ?? 'Notice' ]]:</strong><br>
                            [[ $highlight ]]
                        </div>
                    [ifend]

                    <!-- Key-Value Details Table (if provided) -->
                    [if !empty($details) && is_array($details)]
                        <table class="data-table" cellpadding="0" cellspacing="0" role="presentation">
                            [each $details as $key => $val]
                                <tr>
                                    <td class="label">[[ ucwords(str_replace('_', ' ', $key)) ]]</td>
                                    <td class="value">[[ $val ]]</td>
                                </tr>
                            [eachend]
                        </table>
                    [ifend]

                    <!-- Call to Action Button (if provided) -->
                    [if !empty($action_url)]
                        <div class="btn-container">
                            <a href="[[ e_url($action_url) ]]" class="btn" target="_blank" rel="noopener noreferrer">
                                [[ $action_text ?? 'View Details' ]]
                            </a>
                        </div>
                    [ifend]

                    [if !empty($note)]
                        <div class="note">
                            <strong>Note:</strong> [[ $note ]]
                        </div>
                    [ifend]

                    <p style="margin-top: 30px; margin-bottom: 0;">
                        Best regards,<br>
                        <strong>The [[ config('name', 'Srin Engine') ]] Team</strong>
                    </p>
                </td>
            </tr>

            <!-- Footer -->
            <tr>
                <td class="footer">
                    <p style="margin: 0 0 8px;">
                        &copy; [[ date('Y') ]] [[ config('name', 'Srin Engine') ]]. All rights reserved.
                    </p>
                    <p style="margin: 0; font-size: 12px;">
                        This is an automated system email. Please do not reply directly to this message.
                    </p>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
