<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use Tests\TestCase;

class LoginOtpMailTest extends TestCase
{
    public function test_login_otp_mail_renders_branded_content_with_safe_values(): void
    {
        $html = (new LoginOtpMail(
            code: '482910',
            recipientName: 'Emil <script>',
            supportEmail: 'support@orangeflow.local',
        ))->render();

        $this->assertStringContainsString('OrangeFlow', $html);
        $this->assertStringContainsString('Hello Emil &lt;script&gt;,', $html);
        $this->assertStringContainsString('482910', $html);
        $this->assertStringContainsString(
            'This code will expire in <strong style="color: #0f172a;">1 minute</strong>',
            $html,
        );
        $this->assertStringContainsString('mailto:support@orangeflow.local', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }
}
