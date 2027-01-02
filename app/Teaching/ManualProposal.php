<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A proposal that the lecture team adds by hand (R3-20), for a speaker selected outside the platform. It is never
 * linked to a member account. The private link is issued here and returned: it is only for the e-mail.
 */
final class ManualProposal
{
    private const TEXT_FIELDS = ['title', 'description', 'level', 'format', 'outcomes', 'expertise', 'availability', 'timezone_note', 'materials_offer', 'support_wish'];

    /** The proposal with the same address and the same title (case and spacing ignored), at any time and with any outcome. */
    public static function duplicateOf(string $email, string $title): ?LectureProposal
    {
        $wanted = self::plain($title);

        return LectureProposal::where('email', Str::lower(trim($email)))->orderBy('id')->get()
            ->first(fn (LectureProposal $known) => self::plain((string) $known->title) === $wanted);
    }

    /**
     * Saves the proposal and its first private link in one transaction.
     *
     * @param  array<string, mixed>  $values  The validated form: the ten texts, name and e-mail address. The form request has made sure that the box of the speaker's agreement is ticked (R3-34); the time is stored.
     * @param  int  $step  0, 2 or 3 (the step numbers of Proposed, Selected and Scheduled).
     * @return array{0: LectureProposal, 1: string} The proposal and its token.
     */
    public static function add(array $values, int $step, ?int $seriesId, int $actorId): array
    {
        return DB::transaction(function () use ($values, $step, $seriesId, $actorId) {
            $proposal = new LectureProposal;
            $proposal->forceFill([
                'lecture_series_id' => $seriesId,
                'user_id' => null,
                'owner_id' => null,
                'source' => LectureProposal::SOURCE_MANUAL,
                'publish_agreed_at' => now(),
                'name' => trim((string) $values['name']),
                'email' => Str::lower(trim((string) $values['email'])),
                'step' => $step,
                'outcome' => null,
                // Set at once, replaced by issue() in the same transaction: the column has no default.
                'token_hash' => hash('sha256', Str::random(48)),
            ] + collect(self::TEXT_FIELDS)->mapWithKeys(fn (string $field) => [$field => filled($values[$field] ?? null) ? trim((string) $values[$field]) : null])->all());
            $proposal->save();
            $token = ProposalLink::issue($proposal);
            TeachingLog::write(TeachingLog::ADDED, $actorId, proposal: $proposal->id, detail: 'at '.($step + 1));

            return [$proposal, $token];
        });
    }

    /** A title for comparing: small letters, single spaces. Also used for the titles of sent proposals and abstracts. */
    public static function plain(string $title): string
    {
        return Str::lower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }
}
