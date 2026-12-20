<?php

namespace Tests\Feature\Mail;

use App\Mail\SavedSearchDigest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

/** R6-08: the saved-search e-mail (HTML and plain text). Invented entries only. */
class SavedSearchDigestMailTest extends TestCase
{
    /** @param  list<array<string, mixed>>  $entries */
    private function mail(int $total = 2, array $entries = [], string $label = '“esports” · Journal articles', int $more = 0): SavedSearchDigest
    {
        $entries = $entries ?: [
            ['title' => 'Esports & stress (example)', 'url' => 'https://ern.test/database/scholz-2027', 'authors' => 'Scholz, T. M.', 'year' => 2027, 'type' => 'Journal article'],
            ['title' => 'Teams (example)', 'url' => 'https://ern.test/database/brandt-2027', 'authors' => '', 'year' => null, 'type' => 'Book'],
        ];

        return new SavedSearchDigest($total, [['label' => $label, 'searchUrl' => 'https://ern.test/database?q=esports', 'entries' => $entries, 'more' => $more]], 'https://ern.test/saved/stop-emails/'.str_repeat('a', 48), 'https://ern.test/saved');
    }

    public function test_the_subject_holds_no_search_word_and_counts_singular_and_plural(): void
    {
        $this->assertSame('New in the ERN database: 1 entry for your saved searches', $this->mail(1)->envelope()->subject);
        $this->assertSame('New in the ERN database: 12 entries for your saved searches', $this->mail(12)->envelope()->subject);
        $this->assertStringNotContainsString('esports', strtolower($this->mail(3, label: 'secretword')->envelope()->subject));
    }

    public function test_a_label_and_a_title_with_script_are_escaped_in_html(): void
    {
        $bad = '<script>alert(1)</script>';
        $html = $this->mail(1, [['title' => $bad, 'url' => 'https://ern.test/database/x', 'authors' => $bad, 'year' => 2027, 'type' => 'Book']], $bad)->render();

        $this->assertStringNotContainsString($bad, $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_the_text_part_has_no_html_entities(): void
    {
        $plain = $this->mail()->plain();

        $this->assertStringContainsString('Esports & stress (example)', $plain);
        $this->assertStringNotContainsString('&amp;', $plain);
        $this->assertStringNotContainsString('<', $plain);
        $rendered = view('mail.saved-search-digest-text', ['plain' => new HtmlString($plain)])->render();
        $this->assertSame($plain, $rendered);
    }

    public function test_all_links_use_the_configured_host(): void
    {
        $html = $this->mail(2, more: 3)->render();
        preg_match_all('/href="([^"]+)"/', $html, $found);

        $this->assertNotEmpty($found[1]);
        foreach ($found[1] as $link) {
            $this->assertStringStartsWith('https://ern.test/', $link);
        }
    }

    public function test_the_mail_is_not_queueable(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, $this->mail());
    }

    public function test_the_headers_hold_the_stop_link_and_the_one_click_word(): void
    {
        $headers = $this->mail()->headers()->text;

        $this->assertSame('<https://ern.test/saved/stop-emails/'.str_repeat('a', 48).'>', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
    }

    public function test_the_wording(): void
    {
        $mail = $this->mail(2, more: 4);
        $html = $mail->render();
        $plain = $mail->plain();

        foreach ([$html, $plain] as $body) {
            $this->assertStringContainsString('New entries in the ERN database match your saved searches.', $body);
            $this->assertStringContainsString('and 4 more', $body);
            $this->assertStringContainsString('You get this e-mail because you chose "Every week" or "Every month" for a saved search.', html_entity_decode($body));
            $this->assertStringContainsString('Esports Research Network', $body);
        }
        $this->assertStringContainsString('2027 · Journal article', $plain);
        $this->assertStringContainsString("Teams (example)\nBook\n", $plain);
        $this->assertStringContainsString('See them in the database', $html);
        $this->assertStringContainsString('Change how often in your saved library: <a href="https://ern.test/saved">https://ern.test/saved</a>. Stop all these e-mails: <a href="https://ern.test/saved/stop-emails/'.str_repeat('a', 48).'">https://ern.test/saved/stop-emails/'.str_repeat('a', 48).'</a>.', $html);
        $this->assertStringContainsString('Stop all these e-mails: https://ern.test/saved/stop-emails/', $plain);
        $this->assertStringContainsString('Change how often in your saved library: https://ern.test/saved', $plain);
        $this->assertStringNotContainsString('—', $html.$plain);
    }
}
