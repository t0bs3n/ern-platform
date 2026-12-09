<?php

namespace Tests\Feature\Members;

use App\Members\ProfilePhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-17: the photo of a listed member, for signed-in members only. Invented members and drawn pictures only. */
class DirectoryPhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $listed;

    private User $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->me = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Viewer', 'slug' => 'ada-viewer', 'listed_in_directory' => true]);
        $this->listed = User::factory()->create(['first_name' => 'Rafael', 'last_name' => 'Monteiro', 'slug' => 'rafael-monteiro', 'listed_in_directory' => true]);
        $this->hidden = User::factory()->create(['first_name' => 'Hidden', 'last_name' => 'Person', 'slug' => 'hidden-person', 'listed_in_directory' => false]);
    }

    private function photoFor(User $member): string
    {
        app(ProfilePhoto::class)->save($member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(500, 500))));

        return $member->fresh()->photo_path;
    }

    public function test_the_photo_of_a_listed_member_answers_for_a_member(): void
    {
        $path = $this->photoFor($this->listed);

        $response = $this->actingAs($this->me)->get('/members/directory/rafael-monteiro/photo')->assertOk();

        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(Storage::disk('local')->get($path), $response->getContent());
    }

    public function test_an_unlisted_member_answers_404_like_an_unknown_slug(): void
    {
        $this->photoFor($this->hidden);

        $unlisted = $this->actingAs($this->me)->get('/members/directory/hidden-person/photo');
        $unknown = $this->actingAs($this->me)->get('/members/directory/nobody-here/photo');

        $unlisted->assertNotFound();
        $unknown->assertNotFound();
        $this->assertSame($unknown->getContent(), $unlisted->getContent());
        $this->assertNotSame('image/jpeg', $unlisted->headers->get('Content-Type'));
    }

    public function test_an_unapproved_listed_account_is_not_in_the_directory(): void
    {
        // A photo cannot be saved for an account that is not approved, so it is approved for the upload and set back.
        $applicant = User::factory()->create(['slug' => 'not-yet', 'listed_in_directory' => true]);
        $this->photoFor($applicant);
        $applicant->forceFill(['approved_at' => null])->save();

        $this->actingAs($this->me)->get('/members/directory/not-yet/photo')->assertNotFound();
    }

    public function test_a_listed_member_without_a_photo_or_with_a_missing_file_answers_404(): void
    {
        $this->actingAs($this->me)->get('/members/directory/rafael-monteiro/photo')->assertNotFound();

        Storage::disk('local')->delete($this->photoFor($this->listed));
        $this->actingAs($this->me)->get('/members/directory/rafael-monteiro/photo')->assertNotFound();
    }

    public function test_a_path_not_made_by_the_platform_is_never_read(): void
    {
        Storage::disk('local')->put('secret.txt', 'secret');
        Storage::disk('local')->put('photos/short.jpg', 'secret');
        Storage::disk('local')->put('other/'.str_repeat('a', 40).'.jpg', 'secret');

        foreach (['secret.txt', 'photos/short.jpg', 'other/'.str_repeat('a', 40).'.jpg', 'photos/../secret.txt', '../../.env', 'photos/'.str_repeat('a', 40).'.jpg/../../secret.txt', 'photos/'.str_repeat('a', 40).".jpg\n"] as $path) {
            $this->listed->forceFill(['photo_path' => $path])->save();
            $this->actingAs($this->me)->get('/members/directory/rafael-monteiro/photo')->assertNotFound();
            $this->assertNull(ProfilePhoto::bytes($path));
            ProfilePhoto::deleteFile($path);
        }

        // Nothing of those was deleted.
        $this->assertTrue(Storage::disk('local')->exists('secret.txt'));
        $this->assertTrue(Storage::disk('local')->exists('photos/short.jpg'));
    }

    public function test_a_guest_is_sent_to_sign_in_and_an_ended_account_is_refused(): void
    {
        $this->photoFor($this->listed);

        $this->get('/members/directory/rafael-monteiro/photo')->assertRedirect('/members/sign-in');
        $this->get('/members/directory/hidden-person/photo')->assertRedirect('/members/sign-in');
        $this->get('/members/directory/nobody-here/photo')->assertRedirect('/members/sign-in');

        $this->actingAs(User::factory()->unapproved()->create())->get('/members/directory/rafael-monteiro/photo')->assertForbidden();
        $this->actingAs(User::factory()->create(['membership_ended_at' => now()]))->get('/members/directory/rafael-monteiro/photo')->assertForbidden();
    }

    public function test_directory_card_and_researcher_page_show_the_photo_with_empty_alt_and_otherwise_the_initials(): void
    {
        $this->photoFor($this->listed);
        $other = User::factory()->create(['first_name' => 'Cleo', 'last_name' => 'Plain', 'slug' => 'cleo-plain', 'listed_in_directory' => true]);

        $card = $this->actingAs($this->me)->get('/members/directory')->assertOk();
        $card->assertSee('<img src="'.url('/members/directory/rafael-monteiro/photo').'" alt=""', false);
        $card->assertDontSee('/members/directory/cleo-plain/photo');
        $card->assertDontSee('/members/directory/ada-viewer/photo');
        $card->assertSee('CP');
        $this->assertStringNotContainsString('photos/', $card->getContent());

        $page = $this->actingAs($this->me)->get('/members/rafael-monteiro')->assertOk();
        $page->assertSee('<img src="'.url('/members/directory/rafael-monteiro/photo').'" alt=""', false);
        $this->assertStringNotContainsString('photos/', $page->getContent());

        $plain = $this->actingAs($this->me)->get('/members/cleo-plain')->assertOk();
        $plain->assertDontSee('<img src="'.url('/members/directory/cleo-plain/photo'), false);
        $plain->assertSee('CP');
        $this->assertSame($other->slug, 'cleo-plain');
    }

    public function test_the_photo_columns_are_not_in_the_directory_output_beyond_knowing_there_is_one(): void
    {
        $this->assertContains('photo_path', User::DIRECTORY_COLUMNS);
        $this->assertNotContains('photo_updated_at', User::DIRECTORY_COLUMNS);
        $this->assertNotContains('show_photo_on_about', User::DIRECTORY_COLUMNS);
        $this->assertNotContains('show_photo_on_about', (new User)->getFillable());
    }
}
