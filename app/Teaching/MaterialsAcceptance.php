<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Carbon\CarbonImmutable;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Accept the changes" (R3-24): the speaker's materials go into the unit's draft, never into a public column.
 *
 * - The slides are COPIED (never moved) into `teaching/units/{id}/` under a new random name, only when they changed
 *   since the last acceptance and only while both the proposal and the unit have "The slides may be shared".
 *   A copy that is not committed is deleted. A draft-only file that the copy replaces is deleted after the commit.
 * - The three texts go under the draft key `from_speaker`, beside the editor. That key is not a content field, so
 *   publishing never copies it; publishing clears the draft and with it the key.
 * - Refused while the speaker has unsent changes: the proposal keeps only the newest file and text, so the version
 *   the team reviewed may be gone.
 *
 * Lock order: the proposal, then the unit. Every decision is made on the locked rows, never on the form.
 */
final class MaterialsAcceptance
{
    public const ACCEPTED = 'Accepted. The materials of the speaker are in the unit draft now. Publish the unit to make them public.';

    public const NOTHING = 'Nothing to accept: there are no new changes from the speaker.';

    public const STALE = 'The speaker sent new changes in the meantime. Check them, then accept again.';

    public const UNSENT = 'The speaker changed the materials after sending them. Accept them once the speaker sends them again.';

    public const FILE_MISSING = 'The slides file of the speaker is missing. Ask the speaker to upload it again.';

    public const HAS_OUTCOME = 'This proposal has an outcome. Its materials cannot be accepted.';

    public const NO_PROPOSAL = 'This teaching unit has no proposal.';

    public const NOT_ALLOWED = 'The speaker has not allowed the slides to be shared. Record the permission first.';

    /** The key of the draft that holds the speaker's texts. */
    public const DRAFT_KEY = 'from_speaker';

    /** What the library and the overview read of a proposal to know whether changes wait: ids and times only, never a name. */
    public const COLUMNS = [
        'id', 'outcome', 'slides_path', 'slides_uploaded_at', 'mat_reading_at', 'mat_questions_at', 'mat_activity_at',
        'materials_sent_at', 'materials_accepted_at',
    ];

    private const DISK = 'local';

    /**
     * True when the speaker sent something that the team has not accepted yet, and nothing has been changed since:
     * the same rule for the tag in the library and for the button.
     */
    public static function waiting(LectureProposal $proposal): bool
    {
        $sent = $proposal->materials_sent_at;
        if ($sent === null || ProposalStatus::outcome($proposal) !== null) {
            return false;
        }
        $accepted = $proposal->materials_accepted_at;

        return ($accepted === null || $sent > $accepted) && self::items($proposal) !== [];
    }

    /**
     * The items changed since the last acceptance (a cleared text counts), as the words of the log line. Slides only
     * while a file is stored.
     *
     * @return list<string>
     */
    public static function items(LectureProposal $proposal): array
    {
        $accepted = $proposal->materials_accepted_at;
        $items = [];
        foreach (SpeakerMaterials::ITEMS as $item => $label) {
            $at = $item === SpeakerMaterials::SLIDES
                ? (SpeakerMaterials::hasSlides($proposal) ? $proposal->slides_uploaded_at : null)
                : $proposal->{SpeakerMaterials::TEXTS[array_search($item, SpeakerMaterials::ITEM_OF, true)]};
            if ($at !== null && ($accepted === null || $at > $accepted)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Accepts the materials the speaker sent. `$seenSentAt` is the Unix time of "sent for review" as the page showed it.
     *
     * @return array{replaced: ?string, items: list<string>} `replaced` is a draft-only file that the caller deletes after the commit (this method does it already).
     *
     * @throws ProposalRefused
     */
    public static function accept(int $unitId, mixed $seenSentAt, int $actorId): array
    {
        // Read before the transaction, so that the proposal is locked first, then the unit.
        $proposalId = TeachingUnit::query()->whereKey($unitId)->value('lecture_proposal_id');
        if ($proposalId === null) {
            throw new ProposalRefused('materials', self::NO_PROPOSAL);
        }
        $proposalId = (int) $proposalId;

        $copy = null;
        try {
            $done = DB::transaction(function () use ($unitId, $proposalId, $seenSentAt, $actorId, &$copy): array {
                $proposal = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
                $unit = TeachingUnit::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();

                if ((int) $unit->lecture_proposal_id !== $proposalId) {
                    throw new ProposalRefused('materials', self::STALE);
                }
                if (UnitDraft::isWithheld($unit)) {
                    throw new ProposalRefused('materials', WithheldTalks::MESSAGE);
                }
                if (ProposalStatus::outcome($proposal) !== null) {
                    throw new ProposalRefused('materials', self::HAS_OUTCOME);
                }
                $sent = $proposal->materials_sent_at;
                if ($sent === null) {
                    throw new ProposalRefused('materials', self::NOTHING);
                }
                if (! self::isWholeNumber($seenSentAt) || (int) $seenSentAt !== $sent->getTimestamp()) {
                    throw new ProposalRefused('materials', self::STALE);
                }
                if (! self::waiting($proposal)) {
                    throw new ProposalRefused('materials', self::NOTHING);
                }
                // Changes saved after the last "Submit changes for review": the team has not seen them.
                if (SpeakerMaterials::pendingItems($proposal) !== []) {
                    throw new ProposalRefused('materials', self::UNSENT);
                }

                $items = self::items($proposal);
                $draft = UnitDraft::merge($unit, []);
                $replaced = null;
                if (in_array(SpeakerMaterials::SLIDES, $items, true)) {
                    $replaced = self::draftOnlyFile($unit);
                    $copy = self::copySlides($proposal, $unit);
                    $draft['slides_path'] = $copy;
                    $draft['slides_ext'] = (string) pathinfo($copy, PATHINFO_EXTENSION);
                }

                $moment = CarbonImmutable::instance(now()->startOfSecond());
                if ($moment < $sent) {
                    $moment = CarbonImmutable::instance($sent);
                }
                $draft[self::DRAFT_KEY] = [
                    'reading' => $proposal->mat_reading,
                    'questions' => $proposal->mat_questions,
                    'activity' => $proposal->mat_activity,
                    'accepted_at' => $moment->getTimestamp(),
                ];
                DraftSaver::write($unit, $draft, $actorId);

                $proposal->forceFill(['materials_accepted_at' => $moment])->save();
                TeachingLog::write(TeachingLog::MATERIALS_ACCEPTED, $actorId, $unit->id, $proposal->id, implode(' ', $items));

                return ['replaced' => $replaced, 'items' => $items];
            });
        } catch (Throwable $e) {
            // Whatever went wrong, the copy belongs to no draft: never leave it behind.
            UnitSlides::deleteFiles([$copy]);
            throw $e;
        }

        // After the commit, so that a file is never deleted for a change that was rolled back.
        UnitSlides::deleteFiles([$done['replaced']]);

        return $done;
    }

    /**
     * What the editor shows in the box "From the speaker": the draft key, checked for its shape, or null.
     *
     * @return array{reading: ?string, questions: ?string, activity: ?string, accepted_at: CarbonImmutable}|null
     */
    public static function fromSpeaker(TeachingUnit $unit): ?array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $box = $draft[self::DRAFT_KEY] ?? null;
        if (! is_array($box) || ! is_int($box['accepted_at'] ?? null)) {
            return null;
        }
        $out = ['accepted_at' => CarbonImmutable::createFromTimestampUTC($box['accepted_at'])];
        foreach (['reading', 'questions', 'activity'] as $key) {
            $out[$key] = is_string($box[$key] ?? null) && trim($box[$key]) !== '' ? $box[$key] : null;
        }

        return $out;
    }

    private static function isWholeNumber(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/\A[0-9]{1,12}\z/', $value) === 1);
    }

    /** The draft's slides file when it is not the published one: the only file that goes when the draft changes. */
    private static function draftOnlyFile(TeachingUnit $unit): ?string
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $path = $draft['slides_path'] ?? null;

        return is_string($path) && $path !== $unit->slides_path ? $path : null;
    }

    /**
     * Copies the proposal's slides file into the unit's folder under a new random name and returns the new path.
     * The proposal keeps its file. The checks run on the locked rows: both permissions, the path, the file and its type.
     *
     * @throws ProposalRefused
     */
    private static function copySlides(LectureProposal $proposal, TeachingUnit $unit): string
    {
        if (! $proposal->perm_slides_share || $unit->permission_slides_share !== true) {
            throw new ProposalRefused('materials', self::NOT_ALLOWED);
        }
        $from = $proposal->slides_path;
        $disk = Storage::disk(self::DISK);
        if (! ProposalFiles::belongsTo($from, $proposal->id) || ! $disk->exists($from)) {
            throw new ProposalRefused('materials', self::FILE_MISSING);
        }
        // The type is read from the content again, as when the speaker uploaded it, and must match the stored extension.
        $extension = (string) pathinfo($from, PATHINFO_EXTENSION);
        try {
            $type = (new File($disk->path($from)))->getMimeType();
        } catch (Throwable) {
            $type = null;
        }
        if (! is_string($type) || (UnitSlides::TYPES[$type] ?? null) !== $extension) {
            throw new ProposalRefused('materials', self::FILE_MISSING);
        }

        $to = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.'.$extension;
        if (! $disk->copy($from, $to)) {
            throw new ProposalRefused('materials', self::FILE_MISSING);
        }

        return $to;
    }
}
