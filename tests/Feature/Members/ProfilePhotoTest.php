<?php

namespace Tests\Feature\Members;

use App\Members\AnonymizeMember;
use App\Members\ProfilePhoto;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-17: a member adds, replaces and removes the own photo. Invented members and drawn pictures only. */
class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->member = User::factory()->create(['first_name' => 'Maja', 'last_name' => 'Lindqvist', 'slug' => 'maja-lindqvist']);
    }

    private function jpeg(int $width = 600, int $height = 600): UploadedFile
    {
        return TestImages::upload(TestImages::jpegBytes(TestImages::draw($width, $height)));
    }

    private function upload(?User $as = null, ?UploadedFile $file = null, array $extra = [])
    {
        return $this->actingAs($as ?? $this->member)->post('/members/profile/photo', ['photo' => $file ?? $this->jpeg()] + $extra);
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk('local')->allFiles('photos');
    }

    public function test_a_member_saves_a_photo_and_sees_it_on_the_profile(): void
    {
        $this->upload()->assertRedirect('/members/profile')->assertSessionHas('status', 'Photo saved.');

        $member = $this->member->fresh();
        $this->assertNotNull($member->photo_path);
        $this->assertNotNull($member->photo_updated_at);
        $this->assertFalse((bool) $member->show_photo_on_about);

        $page = $this->actingAs($member)->get('/members/profile')->assertOk();
        $page->assertSee('Photo saved.');
        $page->assertSee('<img src="'.url('/members/profile/photo').'" alt="Your photo"', false);
        $page->assertSee('Remove the photo');
        $page->assertSee('Choose a photo');
        $page->assertSee('Optional. JPG or PNG, up to 5 MB. We make it small and remove location and camera data. Signed-in members see it in the directory and on your page if you are listed.');
        $page->assertSee('enctype="multipart/form-data"', false);
        $this->assertStringNotContainsString($member->photo_path, $page->getContent());
    }

    public function test_the_profile_without_a_photo_shows_the_initials_and_no_remove_button(): void
    {
        $page = $this->actingAs($this->member)->get('/members/profile')->assertOk();

        $page->assertSee('Choose a photo');
        $page->assertDontSee('Remove the photo');
        $page->assertDontSee('alt="Your photo"', false);
    }

    public function test_the_file_has_a_random_name_under_photos_on_the_private_disk(): void
    {
        $this->upload(file: TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300)), 'Maja Holiday 2026.JPG'));

        $path = $this->member->fresh()->photo_path;
        $this->assertTrue(ProfilePhoto::isStoredPath($path));
        $this->assertMatchesRegularExpression('#\Aphotos/[A-Za-z0-9]{40}\.jpg\z#', $path);
        $this->assertSame([$path], $this->files());
        $this->assertStringNotContainsString('Holiday', $path);
        $this->assertSame([400, 400], array_slice(getimagesizefromstring(Storage::disk('local')->get($path)), 0, 2));
        $this->assertFileDoesNotExist(public_path($path));
    }

    public function test_replacing_deletes_the_old_file_after_the_commit(): void
    {
        $this->upload();
        $old = $this->member->fresh()->photo_path;

        // While the new row is saved (inside the transaction) the old file must still be there.
        $seen = null;
        User::saved(function () use ($old, &$seen) {
            $seen = Storage::disk('local')->exists($old);
        });

        $this->upload(file: TestImages::upload(TestImages::pngBytes(TestImages::draw(200, 200)), 'x.png'));

        $this->assertTrue($seen);
        $new = $this->member->fresh()->photo_path;
        $this->assertNotSame($old, $new);
        $this->assertSame([$new], $this->files());
    }

    public function test_removing_deletes_the_file_and_empties_the_columns(): void
    {
        $this->upload();

        $this->actingAs($this->member)->delete('/members/profile/photo')->assertRedirect('/members/profile')->assertSessionHas('status', 'Photo removed.');

        $member = $this->member->fresh();
        $this->assertNull($member->photo_path);
        $this->assertNull($member->photo_updated_at);
        $this->assertSame([], $this->files());
        $this->actingAs($member)->get('/members/profile/photo')->assertNotFound();
    }

    public function test_removing_without_a_photo_is_no_error(): void
    {
        $this->actingAs($this->member)->delete('/members/profile/photo')->assertRedirect('/members/profile')
            ->assertSessionHas('status', 'Photo removed.')->assertSessionHasNoErrors();
    }

    public function test_a_failed_save_keeps_the_old_photo_and_deletes_the_new_file(): void
    {
        $this->upload();
        $old = $this->member->fresh()->photo_path;

        User::updating(fn () => throw new RuntimeException('The database refused.'));

        try {
            app(ProfilePhoto::class)->save($this->member->fresh(), $this->jpeg());
            $this->fail('The save should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('The database refused.', $e->getMessage());
        }

        $this->assertSame($old, User::whereKey($this->member->id)->value('photo_path'));
        $this->assertSame([$old], $this->files());
    }

    public function test_a_save_that_races_the_end_of_the_membership_stores_nothing(): void
    {
        $stale = User::find($this->member->id);
        app(AnonymizeMember::class)($this->member->fresh(), now());

        try {
            app(ProfilePhoto::class)->save($stale, $this->jpeg());
            $this->fail('The save should have been refused.');
        } catch (RuntimeException) {
            // refused
        }

        $this->assertSame([], $this->files());
        $this->assertNull(User::whereKey($this->member->id)->value('photo_path'));
    }

    public function test_a_row_whose_file_is_missing_shows_the_initials(): void
    {
        $this->upload();
        $member = $this->member->fresh();
        $this->assertTrue($member->hasPhoto());

        Storage::disk('local')->delete($member->photo_path);

        $this->assertFalse($member->hasPhoto());
        $this->actingAs($member)->get('/members/profile')->assertOk()->assertDontSee('alt="Your photo"', false)->assertSee($member->initials());
    }

    public static function refusals(): array
    {
        return [
            'text renamed to jpg' => [fn () => TestImages::upload("not a picture\n", 'photo.jpg'), 'This file is not a JPG or PNG photo.'],
            'html renamed to png' => [fn () => TestImages::upload('<html><script>alert(1)</script></html>', 'photo.png'), 'This file is not a JPG or PNG photo.'],
            'a gif' => [function () {
                ob_start();
                imagegif(TestImages::draw(50, 50));

                return TestImages::upload((string) ob_get_clean(), 'photo.jpg');
            }, 'This file is not a JPG or PNG photo.'],
            'a broken jpeg' => [fn () => TestImages::upload("\xFF\xD8\xFF\xE0garbage", 'photo.jpg'), 'This file is not a JPG or PNG photo.'],
            'over 5 MB' => [function () {
                $jpeg = TestImages::jpegBytes(TestImages::draw(50, 50));

                return TestImages::upload($jpeg.str_repeat("\0", 5 * 1024 * 1024 + 1 - strlen($jpeg)));
            }, 'The photo is too large. Choose one under 5 MB.'],
            'over 4000 pixels' => [fn () => TestImages::upload("\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 4001, 5)."\x08\x02\x00\x00\x00".pack('N', 0), 'big.png'), 'The photo is too large. Choose one up to 4,000 by 4,000 pixels.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_each_refusal_shows_its_message_and_stores_nothing(callable $make, string $message): void
    {
        $this->upload(file: $make())->assertRedirect('/members/profile')->assertSessionHasErrors(['photo' => $message]);

        $this->assertSame([], $this->files());
        $this->assertNull($this->member->fresh()->photo_path);
        $page = $this->followingRedirects()->actingAs($this->member)->post('/members/profile/photo', ['photo' => $make()]);
        $page->assertSee($message);
        $page->assertSee('Not saved.');
        $this->assertSame([], session()->getOldInput());
    }

    public function test_no_file_at_all_and_a_list_instead_of_a_file_are_refused(): void
    {
        $this->actingAs($this->member)->post('/members/profile/photo', [])->assertSessionHasErrors(['photo' => 'This file is not a JPG or PNG photo.']);
        $this->actingAs($this->member)->post('/members/profile/photo', ['photo' => [$this->jpeg(), $this->jpeg()]])->assertSessionHasErrors(['photo' => 'This file is not a JPG or PNG photo.']);
        $this->actingAs($this->member)->post('/members/profile/photo', ['photo' => 'text'])->assertSessionHasErrors(['photo' => 'This file is not a JPG or PNG photo.']);

        $this->assertSame([], $this->files());
    }

    public function test_an_upload_over_the_php_limit_shows_the_too_large_message(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ern-img-');
        file_put_contents($path, 'x');

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $error) {
            $this->upload(file: new UploadedFile($path, 'a.jpg', null, $error, true))
                ->assertRedirect('/members/profile')->assertSessionHasErrors(['photo' => 'The photo is too large. Choose one under 5 MB.']);
        }
        $this->assertSame([], $this->files());
    }

    public function test_a_post_larger_than_the_servers_post_limit_comes_back_to_the_profile_with_the_message(): void
    {
        $limit = ini_get('post_max_size');
        if ($limit === false || (int) $limit === 0) {
            $this->markTestSkipped('This PHP has no post size limit.');
        }

        $response = $this->actingAs($this->member)->call('POST', '/members/profile/photo', [], [], [], ['CONTENT_LENGTH' => 4_000_000_000]);

        $response->assertRedirect('/members/profile?photo=too-large');
        $response->assertHeader('X-Frame-Options');
        $this->actingAs($this->member)->get('/members/profile?photo=too-large')->assertOk()
            ->assertSee('The photo is too large. Choose one under 5 MB.')->assertSee('Not saved.');
        // Another post to another address keeps the framework's plain answer.
        $plain = $this->actingAs($this->member)->call('POST', '/members/profile/email', [], [], [], ['CONTENT_LENGTH' => 4_000_000_000]);
        $plain->assertStatus(413);
        $this->assertStringContainsString('no-store', (string) $plain->headers->get('Cache-Control'));
        // A get with another word shows no message.
        $this->actingAs($this->member)->get('/members/profile?photo=anything')->assertDontSee('The photo is too large');
    }

    public function test_the_eleventh_upload_in_an_hour_is_refused(): void
    {
        $other = User::factory()->create();
        for ($i = 0; $i < 10; $i++) {
            $this->upload(file: TestImages::upload(TestImages::jpegBytes(TestImages::draw(40, 40))))->assertSessionHas('status', 'Photo saved.');
        }
        $before = $this->member->fresh()->photo_path;

        $this->upload()->assertRedirect('/members/profile')
            ->assertSessionHasErrors(['photo' => 'You changed your photo ten times in the last hour. Please try again later.']);

        $this->assertSame($before, $this->member->fresh()->photo_path);
        $this->assertCount(1, $this->files());
        // Another member is not slowed down.
        $this->upload($other)->assertSessionHas('status', 'Photo saved.');
    }

    public function test_another_members_photo_cannot_be_changed(): void
    {
        $other = User::factory()->create(['slug' => 'other-person']);
        $this->upload($other);
        $otherPath = $other->fresh()->photo_path;

        $this->upload(extra: ['user_id' => $other->id, 'id' => $other->id, 'member' => $other->id, 'slug' => 'other-person', 'photo_path' => 'photos/'.str_repeat('a', 40).'.jpg']);
        $this->actingAs($this->member)->delete('/members/profile/photo', ['user_id' => $other->id, 'slug' => 'other-person']);

        $this->assertSame($otherPath, $other->fresh()->photo_path);
        $this->assertTrue(Storage::disk('local')->exists($otherPath));
        $this->assertNull($this->member->fresh()->photo_path);
        // The forms and addresses carry no member id.
        $this->actingAs($this->member)->get('/members/profile')->assertDontSee('name="user_id"', false)->assertDontSee('other-person');
        $this->actingAs($this->member)->put('/members/profile/photo')->assertStatus(405);
    }

    public function test_the_profile_form_cannot_set_photo_columns(): void
    {
        $this->actingAs($this->member)->put('/members/profile', [
            'first_name' => 'Maja', 'last_name' => 'Lindqvist',
            'photo_path' => 'photos/'.str_repeat('b', 40).'.jpg', 'photo_updated_at' => '2026-12-01 10:00:00', 'show_photo_on_about' => '1',
        ])->assertRedirect('/members/profile');

        $member = $this->member->fresh();
        $this->assertNull($member->photo_path);
        $this->assertNull($member->photo_updated_at);
        $this->assertFalse((bool) $member->show_photo_on_about);
        $this->assertNotContains('photo_path', $member->getFillable());
        $this->assertNotContains('show_photo_on_about', $member->getFillable());
    }

    public function test_the_photo_path_is_never_part_of_the_models_array_or_json(): void
    {
        $this->upload();
        $member = $this->member->fresh();

        $this->assertArrayNotHasKey('photo_path', $member->toArray());
        $this->assertStringNotContainsString('photos/', $member->toJson());
    }

    public function test_the_own_photo_address_answers_with_jpeg_no_store_and_nosniff(): void
    {
        $this->upload();
        $path = $this->member->fresh()->photo_path;

        $response = $this->actingAs($this->member->fresh())->get('/members/profile/photo')->assertOk();

        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(Storage::disk('local')->get($path), $response->getContent());
    }

    public function test_the_own_photo_address_answers_404_without_a_photo(): void
    {
        $this->actingAs($this->member)->get('/members/profile/photo')->assertNotFound();
    }

    public function test_the_own_photo_address_answers_404_when_the_file_is_gone_or_the_path_is_not_ours(): void
    {
        $this->upload();
        Storage::disk('local')->delete($this->member->fresh()->photo_path);
        $this->actingAs($this->member->fresh())->get('/members/profile/photo')->assertNotFound();

        Storage::disk('local')->put('secret.txt', 'secret');
        $this->member->forceFill(['photo_path' => 'secret.txt'])->save();
        $this->actingAs($this->member->fresh())->get('/members/profile/photo')->assertNotFound();
    }

    public function test_a_guest_posting_deleting_or_reading_is_sent_to_sign_in(): void
    {
        $this->post('/members/profile/photo', ['photo' => $this->jpeg()])->assertRedirect('/members/sign-in');
        $this->delete('/members/profile/photo')->assertRedirect('/members/sign-in');
        $this->get('/members/profile/photo')->assertRedirect('/members/sign-in');
        $this->assertSame([], $this->files());
    }

    public function test_an_applicant_and_an_ended_account_cannot_reach_the_photo_addresses(): void
    {
        $applicant = User::factory()->unapproved()->create();
        $ended = User::factory()->create(['membership_ended_at' => now()]);

        foreach ([$applicant, $ended] as $account) {
            $this->actingAs($account)->post('/members/profile/photo', ['photo' => $this->jpeg()])->assertForbidden();
            $this->actingAs($account)->delete('/members/profile/photo')->assertForbidden();
            $this->actingAs($account)->get('/members/profile/photo')->assertForbidden();
        }
        $this->assertSame([], $this->files());
        $this->assertNull($applicant->fresh()->photo_path);
    }

    public function test_the_overview_shows_the_own_photo_and_otherwise_the_initials(): void
    {
        $this->actingAs($this->member)->get('/members')->assertOk()->assertDontSee('/members/profile/photo')->assertSee('ML');

        $this->upload();

        $this->actingAs($this->member->fresh())->get('/members')->assertOk()
            ->assertSee('<img src="'.url('/members/profile/photo').'" alt=""', false);
    }

    public function test_the_security_policy_still_allows_images_only_from_the_site_itself(): void
    {
        $this->upload();

        $csp = $this->actingAs($this->member->fresh())->get('/members/profile/photo')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("img-src 'self' data:", $csp);
    }

    public function test_photo_files_that_no_account_names_are_deleted_after_60_days(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $path = fn (string $letter) => 'photos/'.str_repeat($letter, 40).'.jpg';
        $age = function (string $file, int $days) use ($disk): void {
            $disk->put($file, 'x');
            touch($disk->path($file), now()->subDays($days)->getTimestamp());
        };
        $age($path('a'), 400); // in use, however old
        User::factory()->create()->forceFill(['photo_path' => $path('a'), 'photo_updated_at' => now()->subDays(400)])->save();
        $age($path('b'), 61);
        $age($path('c'), 59); // a restore may still be undone
        $age('photos/readme.txt', 400);
        $age('teaching/slides.pdf', 400);

        // During a restore: the site is down, or the accounts are not back yet. Every photo would look unused then.
        Artisan::call('down');
        try {
            $this->artisan('ern:delete-unnamed-photos')->expectsOutput('Deleted 0 photo file(s) without an account.')->assertSuccessful();
        } finally {
            Artisan::call('up');
        }
        $disk->assertExists($path('b'));

        $this->artisan('ern:delete-unnamed-photos')->expectsOutput('Deleted 1 photo file(s) without an account.')->assertSuccessful();

        $disk->assertMissing($path('b'));
        $disk->assertExists([$path('a'), $path('c'), 'photos/readme.txt', 'teaching/slides.pdf']);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'ern:delete-unnamed-photos')));
    }

    public function test_without_any_account_no_photo_file_is_deleted(): void
    {
        Storage::fake('local');
        $file = 'photos/'.str_repeat('a', 40).'.jpg';
        Storage::disk('local')->put($file, 'x');
        touch(Storage::disk('local')->path($file), now()->subDays(400)->getTimestamp());
        User::query()->delete();

        $this->artisan('ern:delete-unnamed-photos')->assertSuccessful();

        Storage::disk('local')->assertExists($file);
    }
}
