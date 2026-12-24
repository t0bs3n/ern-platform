<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\Event;
use App\Models\LectureSeries;
use App\Models\MemberMailing;
use App\Models\News;
use App\Models\Notice;
use App\Models\Page;
use App\Models\PressSource;
use App\Models\ReadingList;
use App\Models\SeriesLecture;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\SeenStamp;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-78: a form that was opened before somebody else saved the same thing saves nothing. Every form is opened and sent as a browser does it. */
class OldFormsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{\Closure(): Model, string, string}> the row, the address of the form, a text column the other person changes */
    public static function forms(): array
    {
        return [
            'news' => [fn () => self::row(News::class, ['slug' => 'invented', 'title' => 'Invented', 'summary' => 'A summary', 'body' => 'A text', 'status' => 'published', 'published_at' => now()]), '/admin/content/news/%d', 'summary'],
            'page' => [fn () => self::row(Page::class, ['slug' => 'invented', 'title' => 'Invented', 'body' => 'A text']), '/admin/content/pages/%d', 'body'],
            'event' => [fn () => self::row(Event::class, ['title' => 'Invented', 'kind' => Event::KINDS[0], 'all_day' => false, 'date' => '2027-05-04', 'starts_at' => '2027-05-04 08:00:00', 'ends_at' => '2027-05-04 09:00:00', 'timezone' => 'Europe/Berlin']), '/admin/content/events/%d', 'title'],
            'notice' => [fn () => self::row(Notice::class, ['kind' => 'Association', 'title' => 'Invented', 'body' => 'A text', 'status' => 'draft']), '/admin/content/notices/%d', 'body'],
            'person' => [fn () => self::row(TeamMember::class, ['group' => 'board', 'name' => 'Invented Person', 'role_title' => 'Board member', 'position' => 1]), '/admin/content/people/%d', 'role_title'],
            'press source' => [fn () => self::row(PressSource::class, ['name' => 'Invented News', 'feed_url' => 'https://news.example.com/feed', 'feed_hash' => PressSource::hashOf('https://news.example.com/feed'), 'site_url' => 'https://news.example.com/']), '/admin/content/press/sources/%d', 'name'],
            'reading list' => [fn () => self::row(ReadingList::class, ['slug' => 'invented', 'name' => 'Invented', 'note' => 'A line', 'position' => 1]), '/admin/database/lists/%d', 'note'],
            'series' => [fn () => LectureSeries::factory()->create(), '/admin/teaching/program/series/%d', 'schedule_note'],
            'lecture' => [fn () => SeriesLecture::factory()->for(LectureSeries::factory()->state(['year' => 2030]), 'series')->create(), '/admin/teaching/program/lectures/%d', 'topic'],
            'assembly' => [fn () => self::assembly(), '/admin/assembly/%d', 'title'],
            'vote' => [fn () => self::row(AssemblyVote::class, ['assembly_id' => self::assembly(Assembly::INVITED)->id, 'position' => 1, 'kind' => AssemblyVote::QUESTION, 'title' => 'Invented', 'topic' => 'general', 'majority' => 'simple', 'status' => AssemblyVote::DRAFT]), '/admin/assembly/{assembly}/votes/%d', 'title'],
            'e-mail to all' => [fn () => self::row(MemberMailing::class, ['kind' => MemberMailing::KIND_GENERAL, 'subject' => 'Invented', 'body' => 'A text', 'status' => 'draft']), '/admin/members/mailings/%d', 'body'],
        ];
    }

    /** @param  class-string<Model>  $class */
    private static function row(string $class, array $values): Model
    {
        $row = (new $class)->forceFill($values);
        $row->save();

        return $row;
    }

    private static function assembly(string $status = Assembly::DRAFT): Model
    {
        return self::row(Assembly::class, ['title' => 'Invented', 'format' => 'in_person', 'timezone' => 'Europe/Berlin', 'starts_at' => now()->addMonths(3)->startOfDay()->addHours(17),
            'place' => 'Invented hall, Example Street 1', 'agenda' => "Welcome\nReports", 'status' => $status]);
    }

    #[DataProvider('forms')]
    public function test_an_old_form_saves_nothing_and_a_new_one_saves(\Closure $make, string $address, string $column): void
    {
        $row = $make();
        $address = sprintf(str_replace('{assembly}', (string) ($row->assembly_id ?? ''), $address), $row->id);
        // The form of a series stands on the program page of its year.
        $shown = $row instanceof LectureSeries ? '/admin/teaching/program?year='.$row->year : $address;
        $this->actingAs(User::factory()->withRoles(...Role::cases())->create());
        [$action, $fields] = $this->form($shown);
        $this->assertArrayHasKey('seen', $fields);

        DB::table($row->getTable())->where('id', $row->id)->update([$column => 'Changed by somebody else']);
        $stored = DB::table($row->getTable())->find($row->id);

        $fields[$column] = 'What I typed';
        // The page says so, keeps what was typed, and stays old: a second press is refused too.
        $page = $this->from($shown)->followingRedirects()->post($action, $fields)->assertOk()->assertSee(SeenStamp::STALE)->assertSee('What I typed');
        $this->assertEquals($stored, DB::table($row->getTable())->find($row->id));
        $this->assertSame($fields['seen'], $this->fields($page->getContent(), $address)[1]['seen']);
        $this->from($shown)->post($action, $fields)->assertSessionHasErrors(['seen']);
        $this->assertEquals($stored, DB::table($row->getTable())->find($row->id));
        $this->flushSession();

        // Opened again, it saves.
        [$action, $fresh] = $this->form($shown);
        $this->assertNotSame($fields['seen'], $fresh['seen']);
        $this->post($action, [$column => 'What I typed'] + $fresh)->assertSessionHasNoErrors();
        $this->assertSame('What I typed', DB::table($row->getTable())->where('id', $row->id)->value($column));
    }

    /** @return array{string, array<string, string|list<string>>} */
    private function form(string $address): array
    {
        return $this->fields($this->get($address)->assertOk()->getContent(), $address);
    }

    /** The first form of the page that holds the mark: its address and what a browser would send. @return array{string, array<string, mixed>} */
    private function fields(string $html, string $address): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new DOMXPath($dom);
        $form = $xpath->query('//form[.//input[@name="seen"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form, 'No form with the mark on '.$address);

        $query = [];
        foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) as $field) {
            $name = $field->getAttribute('name');
            $type = $field->getAttribute('type');
            if ($type === 'file' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            if ($field->nodeName === 'select') {
                $chosen = $xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0);
                $value = $chosen?->getAttribute('value') ?? '';
            } else {
                $value = $field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value');
            }
            $query[] = urlencode($name).'='.urlencode($value);
        }
        parse_str(implode('&', $query), $fields);

        return [$form->getAttribute('action'), $fields];
    }
}
