<?php

namespace Tests\Feature;

use App\Conference\SubmissionForm;
use App\Enums\Role;
use App\Members\MemberImportFile;
use App\Models\Conference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-83: an address the mail server cannot use is refused wherever one is typed or read, with one plain sentence. */
class UnusableAddressTest extends TestCase
{
    use RefreshDatabase;

    private const SENTENCE = 'Enter an e-mail address, for example you@university.edu.';

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['no dot' => ['test@localhost'], 'umlaut before the @' => ['jörg@example.test'], 'no address' => ['nothing']];
    }

    #[DataProvider('addresses')]
    public function test_the_forms_refuse_it_with_one_sentence(string $address): void
    {
        Mail::fake();
        $member = User::factory()->create(['email' => 'member@example.test']);
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->post('/join', ['email' => $address])->assertSessionHasErrors(['email' => self::SENTENCE]);
        $this->post('/teaching/propose', ['email' => $address])->assertSessionHasErrors(['email' => self::SENTENCE]);
        $this->actingAs($team)->post('/admin/teaching/proposals', ['email' => $address])->assertSessionHasErrors(['email' => self::SENTENCE]);
        $this->actingAs($member)->post('/members/profile/email', ['new_email' => $address])->assertSessionHasErrors(['new_email' => self::SENTENCE]);
        $this->assertSame([self::SENTENCE], session('errors')->get('new_email'));
        Mail::assertNothingOutgoing();
    }

    #[DataProvider('addresses')]
    public function test_a_submission_and_a_draft_refuse_it(string $address): void
    {
        $conference = Conference::factory()->upcoming()->create();
        $typed = ['sub_email' => $address] + array_fill_keys(SubmissionForm::allFields(), null);

        $this->assertSame([self::SENTENCE], SubmissionForm::validator($conference, $typed, false)->errors()->get('sub_email'));
        $this->assertSame(['Enter your e-mail address. The link to your draft goes there.'],
            Validator::make($typed, SubmissionForm::draftRules($conference, false), SubmissionForm::draftMessages())->errors()->get('sub_email'));
    }

    #[DataProvider('addresses')]
    public function test_the_member_import_and_the_first_admin_refuse_it(string $address): void
    {
        $this->app['env'] = 'production';
        config(['app.env' => 'production']);
        Storage::fake('local');
        Storage::disk('local')->put(MemberImportFile::PATH, "first_name,last_name,email\nNora,Probe,".$address."\n");
        Artisan::call('ern:import-members', ['--dry-run' => true]);
        $this->assertStringContainsString('e-mail address not valid', Artisan::output());

        $this->artisan('ern:create-admin', ['email' => $address])->expectsOutput('This is not a valid e-mail address. Nothing was created.')->assertFailed();
        $this->assertSame(0, User::count());
    }
}
