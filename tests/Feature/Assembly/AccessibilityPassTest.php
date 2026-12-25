<?php

namespace Tests\Feature\Assembly;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** R8-27: the accessibility and phone checks of release 8 that a test can make. Invented members only. */
class AccessibilityPassTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->ordinary()->create();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($doc);
    }

    /** @return array<string, string> address => html, for every page of the release a member and an admin can open */
    private function pages(): array
    {
        $member = User::factory()->ordinary()->create(['listed_in_directory' => true]);
        $invited = $this->assembly(Assembly::INVITED);
        $draft = $this->assembly(Assembly::DRAFT, '2027-09-12 18:00');
        $open = $this->assembly(Assembly::OPEN, '2026-12-12 18:00');
        $ended = $this->assembly(Assembly::ENDED, '2026-03-12 18:00', 'Europe/Berlin', ['opened_at' => '2026-03-12 17:05:00', 'ended_at' => '2026-03-12 19:40:00']);
        $this->attend($open, $member);
        $this->vote($open, AssemblyVote::OPEN);
        $election = $this->vote($open, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'position' => 2]);
        $this->candidate($election, null, 'Ada Alpha (example)', 1);
        $closed = $this->vote($open, AssemblyVote::CLOSED, ['position' => 3, 'yes_count' => 2, 'no_count' => 1, 'abstain_count' => 0, 'present_count' => 3, 'ballots_count' => 3]);
        $this->vote($ended, AssemblyVote::CONFIRMED, ['yes_count' => 3, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 3, 'ballots_count' => 3, 'passed' => true]);
        $mailing = (new MemberMailing(['subject' => 'Invented mailing', 'body' => 'Invented text.']));
        $mailing->forceFill(['kind' => 'general', 'status' => 'draft', 'created_by' => $this->admin->id])->save();

        $html = [];
        foreach (['/members/assemblies', '/members/assemblies/'.$invited->id, '/members/assemblies/'.$open->id, '/members/assemblies/'.$ended->id, '/members/profile', '/members/directory'] as $address) {
            $html[$address] = (string) $this->actingAs($member)->get($address)->assertOk()->getContent();
        }
        $html['/about'] = (string) $this->get('/about')->assertOk()->getContent();
        $admin = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);
        $addresses = ['/admin/assembly', '/admin/assembly/new', '/admin/assembly/'.$invited->id, '/admin/assembly/'.$draft->id.'/invite', '/admin/assembly/'.$open->id.'/attendance',
            '/admin/assembly/'.$open->id.'/votes/new', '/admin/assembly/'.$open->id.'/votes/'.$closed->id, '/admin/assembly/'.$open->id.'/votes/'.$closed->id.'/confirm',
            '/admin/assembly/'.$ended->id.'/result-sheet', '/admin/assembly/'.$ended->id.'/board', '/admin/members', '/admin/members/by-post', '/admin/members/mailings',
            '/admin/members/mailings/new', '/admin/members/mailings/'.$mailing->id, '/admin/members/mailings/'.$mailing->id.'/send'];
        foreach ($addresses as $address) {
            $html[$address] = (string) $admin->get($address)->assertOk()->getContent();
        }

        return $html;
    }

    public function test_every_page_of_the_release_has_one_h1_a_title_no_skipped_heading_and_a_name_for_every_field(): void
    {
        foreach ($this->pages() as $address => $html) {
            $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html), $address.' should have exactly one h1');
            $this->assertSame(1, preg_match('#<title>\s*([^<]*\S)\s*</title>#', $html), $address.' should have a page title');

            $xpath = $this->xpath($html);
            $last = 0;
            foreach ($xpath->query('//h1|//h2|//h3|//h4') as $heading) {
                $level = (int) $heading->nodeName[1];
                $this->assertFalse($last > 0 && $level > $last + 1, $address.' skips a heading level before "'.trim($heading->textContent).'"');
                $last = $level;
            }
            foreach ($xpath->query('//main//input[not(@type="hidden" or @type="submit" or @type="button")]|//main//select|//main//textarea') as $field) {
                $id = $field->getAttribute('id');
                $named = $field->getAttribute('aria-label') !== '' || $field->getAttribute('aria-labelledby') !== ''
                    || ($id !== '' && $xpath->query('//label[@for="'.$id.'"]')->length > 0)
                    || $xpath->query('ancestor::label', $field)->length > 0;
                $this->assertTrue($named, $address.': the field "'.($field->getAttribute('name') ?: $id).'" has no label');
            }
            foreach ($xpath->query('//*[@aria-describedby]') as $described) {
                foreach (preg_split('/\s+/', trim($described->getAttribute('aria-describedby'))) as $target) {
                    if ($target !== '') {
                        $this->assertGreaterThan(0, $xpath->query('//*[@id="'.$target.'"]')->length, $address.': aria-describedby points to a missing id '.$target);
                    }
                }
            }
        }
    }

    public function test_the_ballot_is_a_fieldset_with_a_legend_and_a_refused_ballot_ties_its_error_to_the_fieldset(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $election = $this->vote($assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1]);
        $ids = [$this->candidate($election, null, 'Ada Alpha (example)', 1)->id, $this->candidate($election, null, 'Bo Beta (example)', 2)->id];
        $question = $this->vote($assembly, AssemblyVote::OPEN, ['position' => 2]);
        $voter = $this->voter($assembly);

        $page = (string) $this->actingAs($voter)->get('/members/assemblies/'.$assembly->id)->assertOk()->getContent();
        $xpath = $this->xpath($page);
        $this->assertSame(2, $xpath->query('//form[@data-ballot]//fieldset/legend')->length);

        $refused = (string) $this->actingAs($voter)->post('/members/assemblies/'.$assembly->id.'/votes/'.$election->id.'/ballot', ['ballot_end' => 'end', 'ballot_candidates' => $ids])
            ->assertStatus(422)->assertSee('Not counted.')->getContent();
        $xpath = $this->xpath($refused);
        $fieldset = $xpath->query('//fieldset[@id="ballot-'.$election->id.'"]')->item(0);
        $this->assertNotNull($fieldset);
        $this->assertSame('true', $fieldset->getAttribute('aria-invalid'));
        $this->assertSame('ballot-'.$election->id.'-err', $fieldset->getAttribute('aria-describedby'));
        $this->assertSame(1, $xpath->query('//*[@id="ballot-'.$election->id.'-err"][contains(@class,"x-err")]')->length);
        $this->assertSame(1, $xpath->query('//a[@href="#ballot-'.$election->id.'"]')->length, 'the notice at the top links to the fieldset');
        // The other ballot on the page is not marked.
        $this->assertSame(0, $xpath->query('//fieldset[@id="ballot-'.$question->id.'"][@aria-invalid]')->length);
    }

    public function test_a_refused_mailing_draft_says_not_saved_and_a_refused_send_says_not_sent(): void
    {
        $mailing = new MemberMailing(['subject' => 'Invented mailing', 'body' => 'Invented text.']);
        $mailing->forceFill(['kind' => 'general', 'status' => 'draft', 'created_by' => $this->admin->id])->save();
        $sent = new MemberMailing(['subject' => 'Invented sent mailing', 'body' => 'Invented text.']);
        $sent->forceFill(['kind' => 'general', 'status' => 'sent', 'created_by' => $this->admin->id])->save();
        $admin = fn () => $this->followingRedirects()->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);

        // A field is wrong: the notice is about saving.
        $admin()->from('/admin/members/mailings/new')->post('/admin/members/mailings', ['subject' => '', 'body' => ''])
            ->assertSee('Not saved.')->assertDontSee('Not sent.');
        $admin()->from('/admin/members/mailings/'.$mailing->id)->put('/admin/members/mailings/'.$mailing->id, ['subject' => '', 'body' => ''])
            ->assertSee('Not saved.')->assertDontSee('Not sent.');
        // No field is wrong, the mailing itself is refused (it has gone out already): the notice is about sending.
        $admin()->get('/admin/members/mailings/'.$sent->id.'/send')->assertSee('Not sent.')->assertDontSee('Not saved.');
        // The send page itself reports a refusal as "Not sent." too.
        $this->assertStringContainsString("'formerr' => 'sent'", (string) file_get_contents(resource_path('views/admin/members/mailing-send.blade.php')));
    }

    public function test_no_new_view_or_mail_prints_unescaped_values(): void
    {
        $files = array_merge(
            File::allFiles(resource_path('views/admin/assembly')),
            File::allFiles(resource_path('views/members/assemblies')),
            File::allFiles(resource_path('views/assembly')),
            [new \SplFileInfo(resource_path('views/admin/members/mailings.blade.php')), new \SplFileInfo(resource_path('views/admin/members/mailing.blade.php')),
                new \SplFileInfo(resource_path('views/admin/members/mailing-send.blade.php')), new \SplFileInfo(resource_path('views/admin/members/by-post.blade.php')),
                new \SplFileInfo(resource_path('views/admin/members/index.blade.php')), new \SplFileInfo(resource_path('views/admin/members/show.blade.php')),
                new \SplFileInfo(resource_path('views/about/about.blade.php')), new \SplFileInfo(resource_path('views/components/person-card.blade.php')),
                new \SplFileInfo(resource_path('views/members/_avatar.blade.php')), new \SplFileInfo(resource_path('views/members/profile.blade.php')),
                new \SplFileInfo(resource_path('views/members/directory.blade.php'))],
            File::glob(resource_path('views/mail/*assembly-invitation*')) ? array_map(fn ($f) => new \SplFileInfo($f), File::glob(resource_path('views/mail/*assembly-invitation*'))) : [],
            array_map(fn ($f) => new \SplFileInfo($f), File::glob(resource_path('views/mail/*member-mailing*'))),
        );
        $this->assertGreaterThan(15, count($files));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file->getPathname()), $file->getFilename().' prints unescaped');
        }
    }

    public function test_the_stylesheet_keeps_the_phone_rules_of_this_pass(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));

        // A table heading keeps its word whole, a name wraps, a checkbox or radio row is a target of 44 pixels on a phone.
        $this->assertMatchesRegularExpression('/\.x-plaintable th\s*\{[^}]*white-space:\s*nowrap/', $css);
        $this->assertMatchesRegularExpression('/\.x-member[^{]*#sec-history li[^{]*\{[^}]*overflow-wrap:\s*anywhere/', $css);
        $this->assertMatchesRegularExpression('/@media \(max-width: 639px\)\s*\{[^}]*form\[data-ballot\] \.x-check\s*\{[^}]*min-height:\s*2\.75rem/', $css);
        $this->assertMatchesRegularExpression('/form\[data-ballot\] \.btn\s*\{[^}]*min-height:\s*2\.75rem/', $css);
        $this->assertMatchesRegularExpression('/@media print\s*\{[^}]*\.site-header/', $css);
    }
}
