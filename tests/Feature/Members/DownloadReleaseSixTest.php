<?php

namespace Tests\Feature\Members;

use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use App\Enums\Role;
use App\Models\PressItem;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/** R6-09: "Download my data" holds the release 6 values of the member only, and nothing of the team's press work. Invented people. */
class DownloadReleaseSixTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    private function search(User $user, string $word, string $frequency): void
    {
        $params = PublicationQuery::fromArray(['q' => $word])->toParams();
        DB::table('saved_searches')->insert([
            'user_id' => $user->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => $frequency, 'digest_checked_at' => $frequency === 'none' ? null : '2027-01-20 06:00:00',
            'created_at' => '2027-01-15 08:00:00', 'updated_at' => '2027-01-15 08:00:00',
        ]);
    }

    public function test_an_editors_download_holds_no_press_data(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $editor = User::factory()->withRoles(Role::Editor)->create(['first_name' => 'Edda', 'last_name' => 'Pressmaker']);
        $source = $this->makeSource(['name' => 'Zorblax Radar (example)', 'created_by' => $editor->id]);
        $item = $this->makeItem($source, ['status' => PressItem::SHOWN, 'title' => 'Zorblax invented headline (example)', 'decided_by' => $editor->id, 'decided_at' => '2027-01-30 10:00:00']);

        $response = $this->actingAs($editor)->get('/members/profile/data')->assertOk();

        $raw = $response->getContent();
        $this->assertArrayNotHasKey('press', $response->json());
        foreach (['Zorblax', 'press', 'headline', (string) $item->url, 'decided_by', 'created_by', $item->guid_hash, $item->url_hash] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }

    public function test_the_download_holds_the_release_six_values_of_the_member_only(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->search($member, 'mine', 'month');
        $this->search($other, 'theirs', 'week');
        $token = DigestStopLink::issue($member);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $token))->update(['created_at' => '2027-01-12 09:00:00']);
        $theirs = DigestStopLink::issue($other);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $theirs))->update(['created_at' => '2027-01-20 10:00:00']);

        $json = $this->actingAs($member)->get('/members/profile/data')->assertOk()->json();

        $this->assertCount(1, $json['saved_searches']);
        $this->assertSame('Every month', $json['saved_searches'][0]['emails']);
        $this->assertSame('2027-01-20T06:00:00+00:00', $json['saved_searches'][0]['emails_checked_at']);
        $this->assertSame(['2027-01-12'], $json['saved_search_emails_sent_on']);
        $raw = json_encode($json);
        foreach (['theirs', 'Every week', '2027-01-20T10', $token, $theirs] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }
}
