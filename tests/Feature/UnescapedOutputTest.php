<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * R1-87: text goes to a page only through {{ }}. The places that print without escaping are listed here with their number, each one
 * checked by hand. A new one fails this test: use {{ }}, or check that the value is safe HTML and raise the number.
 */
class UnescapedOutputTest extends TestCase
{
    private const KNOWN = [
        'admin/database/_nav.blade.php' => 7,
        'admin/layout.blade.php' => 1,
        'admin/system/_nav.blade.php' => 2,
        'admin/system/logs.blade.php' => 1,
        'database/_header.blade.php' => 2,
        'database/feed.blade.php' => 1,
        'database/index.blade.php' => 1,
        'database/show.blade.php' => 1,
        'layouts/site.blade.php' => 12,
        'mail/admin-role-alert-text.blade.php' => 1,
        'mail/application-declined-text.blade.php' => 1,
        'mail/concern-report-text.blade.php' => 8,
        'mail/confirm-new-email-text.blade.php' => 1,
        'mail/email-changed-text.blade.php' => 1,
        'mail/member-invitation-text.blade.php' => 2,
        'mail/member-message-text.blade.php' => 6,
        'mail/membership-end-requested-text.blade.php' => 3,
        'mail/password-reset-text.blade.php' => 2,
        'mail/password-was-reset-text.blade.php' => 1,
        'mail/review-requested-text.blade.php' => 1,
        'mail/test-mail-text.blade.php' => 1,
        'mail/welcome-member-text.blade.php' => 2,
        'members/two-factor.blade.php' => 1,
        'news/feed.blade.php' => 1,
    ];

    public function test_only_the_known_places_print_without_escaping(): void
    {
        $found = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $count = substr_count($file->getContents(), '{!!');
            if ($count > 0) {
                $found[str_replace('\\', '/', $file->getRelativePathname())] = $count;
            }
        }
        ksort($found);

        $this->assertSame(self::KNOWN, $found);
    }
}
