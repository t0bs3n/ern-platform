<?php

namespace Tests\Feature\Database;

use App\Models\Assembly;
use App\Models\MemberMailing;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R8-08: the migration that links assemblies and invitations runs both ways, and the key is unique. */
class InvitationLinksMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_rolls_back_and_migrates_again(): void
    {
        $this->assertTrue(Schema::hasColumn('member_mailings', 'assembly_id'));
        $this->assertTrue(Schema::hasColumn('assemblies', 'invitation_mailing_id'));
        $this->assertTrue(Schema::hasColumn('member_mailing_failures', 'reason'));

        // By path, so a later migration does not change what this test rolls back.
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_24_100000_link_assemblies_and_invitations.php', '--force' => true]);

        $this->assertFalse(Schema::hasColumn('member_mailings', 'assembly_id'));
        $this->assertFalse(Schema::hasColumn('assemblies', 'invitation_mailing_id'));
        $this->assertFalse(Schema::hasColumn('member_mailing_failures', 'reason'));
        $this->assertTrue(Schema::hasColumn('member_mailings', 'paused_at'), 'only this migration went');

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(Schema::hasColumn('member_mailings', 'assembly_id'));
        $this->assertTrue(Schema::hasColumn('assemblies', 'invitation_mailing_id'));
        $this->assertTrue(Schema::hasColumn('member_mailing_failures', 'reason'));
    }

    public function test_a_second_invitation_of_the_same_assembly_is_impossible_in_the_database_and_empty_values_repeat(): void
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented', 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-03-12 17:00:00',
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => Assembly::DRAFT]);
        $assembly->save();
        $make = fn (?int $assemblyId, string $kind) => (new MemberMailing)->fill(['subject' => 'S', 'body' => ''])->forceFill(['kind' => $kind, 'assembly_id' => $assemblyId, 'status' => 'draft'])->save();

        $make(null, 'general');
        $make(null, 'general');
        $make($assembly->id, 'invitation');

        $this->expectException(UniqueConstraintViolationException::class);
        $make($assembly->id, 'invitation');
    }
}
