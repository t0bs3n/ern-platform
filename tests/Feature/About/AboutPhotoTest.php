<?php

namespace Tests\Feature\About;

use App\Members\ProfilePhoto;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-18: the public photo address of a linked person. Every refusal answers 404, alike. Drawn pictures only. */
class AboutPhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private TeamMember $entry;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->member = User::factory()->create(['first_name' => 'Rafael', 'last_name' => 'Monteiro']);
        app(ProfilePhoto::class)->save($this->member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $this->member->forceFill(['show_photo_on_about' => true])->save();
        $this->entry = TeamMember::create(['group' => 'board', 'name' => 'Rafael Monteiro', 'role_title' => 'Treasurer']);
        $this->entry->forceFill(['user_id' => $this->member->id])->save();
    }

    private function get404(int $id): string
    {
        $response = $this->get('/about/people/'.$id.'/photo')->assertNotFound();
        $this->assertNotSame('image/jpeg', $response->headers->get('Content-Type'));

        return $response->getContent();
    }

    public function test_photo_address_headers_public_max_age_300_nosniff_jpeg(): void
    {
        $response = $this->get('/about/people/'.$this->entry->id.'/photo')->assertOk();

        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(Storage::disk('local')->get($this->member->fresh()->photo_path), $response->getContent());
    }

    /** R1-67: a shared cache may keep the answer, so no visitor's session cookie is in it. */
    public function test_photo_address_sends_no_cookie(): void
    {
        $address = '/about/people/'.$this->entry->id.'/photo';

        $this->assertSame([], $this->get($address)->assertOk()->headers->getCookies());
        $this->assertSame([], $this->actingAs($this->member)->get($address)->assertOk()->headers->getCookies());
    }

    public function test_photo_address_404_without_link(): void
    {
        $this->entry->forceFill(['user_id' => null])->save();
        $unknown = $this->get404(999999);

        $this->assertSame($unknown, $this->get404($this->entry->id));
    }

    public function test_photo_address_404_without_switch(): void
    {
        $this->member->forceFill(['show_photo_on_about' => false])->save();

        $this->get404($this->entry->id);
    }

    public function test_photo_address_404_without_photo(): void
    {
        app(ProfilePhoto::class)->remove($this->member);

        $this->get404($this->entry->id);
    }

    public function test_photo_address_404_with_missing_file(): void
    {
        Storage::disk('local')->delete($this->member->fresh()->photo_path);

        $this->get404($this->entry->id);
        $this->get('/about')->assertOk()->assertDontSee('/about/people/');
    }

    public function test_photo_address_404_for_ended_account(): void
    {
        $this->member->forceFill(['membership_ended_at' => now()])->save();

        $this->get404($this->entry->id);
    }

    public function test_photo_address_404_for_unapproved_account(): void
    {
        $this->member->forceFill(['approved_at' => null])->save();

        $this->get404($this->entry->id);
    }

    public function test_photo_address_404_for_unknown_entry(): void
    {
        $this->get404(999999);
    }

    public function test_non_numeric_entry_is_404(): void
    {
        $this->get('/about/people/abc/photo')->assertNotFound();
    }

    /** R1-72: gone as soon as the member asks to leave, not only when an admin confirms it. */
    public function test_the_photo_goes_when_the_member_asks_to_leave(): void
    {
        $this->get('/about/people/'.$this->entry->id.'/photo')->assertOk();
        $this->member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->get('/about/people/'.$this->entry->id.'/photo')->assertNotFound();
    }
}
