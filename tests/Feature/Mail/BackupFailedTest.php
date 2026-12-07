<?php

namespace Tests\Feature\Mail;

use App\Mail\BackupFailed;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** R1-39: the fixed e-mail to the admins when a backup fails. */
class BackupFailedTest extends TestCase
{
    public function test_the_mail_names_the_step_the_host_and_the_time_in_both_parts(): void
    {
        config(['app.url' => 'https://staging.example.test']);
        $mail = new BackupFailed('writing the backup file', CarbonImmutable::parse('2026-12-08 03:00:05', 'UTC'));

        $this->assertSame('A backup of the ERN platform failed', $mail->envelope()->subject);
        foreach ([$mail->render(), view('mail.backup-failed-text', ['host' => $mail->host, 'step' => $mail->step, 'at' => $mail->at])->render()] as $body) {
            $this->assertStringContainsString('staging.example.test', $body);
            $this->assertStringContainsString('The step that failed: writing the backup file.', $body);
            $this->assertStringContainsString('8 December 2026 at 03:00 UTC', $body);
            $this->assertStringContainsString('You receive this because you are an admin.', $body);
            $this->assertStringNotContainsString('@', $body);
            $this->assertStringNotContainsString('http', $body);
        }
    }
}
