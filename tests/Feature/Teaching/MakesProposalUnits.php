<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\PermissionTexts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Helpers for the tests of "From proposal to teaching unit" (R3-24). Every person, title and text is invented. */
trait MakesProposalUnits
{
    private User $team;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private const READING = 'INVENTED-READING-TEXT Read the invented chapter.';

    private const QUESTIONS = 'INVENTED-QUESTIONS-TEXT What is invented?';

    private const ACTIVITY = 'INVENTED-ACTIVITY-TEXT Sort invented cards.';

    protected function setUpProposalUnits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        Storage::fake('local');
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    /** A proposal at "Materials in preparation" with all three permissions given online. */
    private function proposalAtMaterials(array $attrs = []): LectureProposal
    {
        return LectureProposal::factory()->create($attrs + [
            'step' => 4, 'title' => 'An invented lecture on tidy things', 'name' => 'Zora Invented', 'level' => 'Master',
            'outcomes' => "Explain an invented idea\nCompare two invented cases",
            'perm_recording' => true, 'perm_slides_share' => true, 'perm_slides_adapt' => false,
            'permissions_at' => '2026-12-01 09:00:00', 'permissions_text_version' => PermissionTexts::VERSION,
        ]);
    }

    /**
     * Stores slides and texts on the proposal, as the speaker would (uploaded and saved at 11:00 to 11:10, sent at 11:30).
     *
     * @param  array<string, mixed>  $options  slides, texts, send (all default true), content (the slides file's content)
     */
    private function withMaterials(LectureProposal $proposal, array $options = []): LectureProposal
    {
        $options += ['slides' => true, 'texts' => true, 'send' => true, 'content' => self::PDF];
        $values = ['materials_changed_at' => '2026-12-08 11:10:00'];
        if ($options['slides']) {
            $path = 'teaching/proposals/'.$proposal->id.'/slides-'.Str::random(40).'.pdf';
            Storage::disk('local')->put($path, $options['content']);
            $values += ['slides_path' => $path, 'slides_ext' => 'pdf', 'slides_uploaded_at' => '2026-12-08 11:00:00'];
        }
        if ($options['texts']) {
            $values += [
                'mat_reading' => self::READING, 'mat_questions' => self::QUESTIONS, 'mat_activity' => self::ACTIVITY,
                'mat_reading_at' => '2026-12-08 11:10:00', 'mat_questions_at' => '2026-12-08 11:10:00', 'mat_activity_at' => '2026-12-08 11:10:00',
            ];
        }
        if ($options['send']) {
            $values['materials_sent_at'] = '2026-12-08 11:30:00';
        }
        $proposal->forceFill($values)->save();

        return $proposal->fresh();
    }

    private function createUnit(LectureProposal $proposal, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/unit');
    }

    /** The unit made from the proposal, through the page. */
    private function unitFor(LectureProposal $proposal): TeachingUnit
    {
        $this->createUnit($proposal)->assertSessionHasNoErrors();

        return TeachingUnit::query()->where('lecture_proposal_id', $proposal->id)->firstOrFail();
    }

    private function accept(TeachingUnit $unit, ?string $sentAt = null, ?User $by = null): TestResponse
    {
        $sentAt ??= (string) LectureProposal::query()->whereKey($unit->lecture_proposal_id)->firstOrFail()->materials_sent_at?->getTimestamp();

        return $this->actingAs($by ?? $this->team)->post('/admin/teaching/units/'.$unit->id.'/accept', ['sent_at' => $sentAt]);
    }

    /** @return list<string> every path of a file on the fake private disk below a folder */
    private function filesIn(string $folder): array
    {
        return Storage::disk('local')->allFiles($folder);
    }
}
