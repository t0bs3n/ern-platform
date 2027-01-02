<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * What a speaker may do with the permissions of their own proposal (R3-22), in one place for the private link and the
 * member route, and the copy of the lecture team's change from the unit to the proposal.
 *
 * Giving needs "Scheduled" without an outcome. Taking away works at any step and with any outcome: a speaker must
 * always be able to withdraw. Every decision is made on the locked row, never on the form. Lock order everywhere: the
 * proposal first, then its unit. A change never throws for a withheld unit title (the model refuses to save such a
 * unit): the proposal is written, the unit is left alone. The log line holds ids, three flags, a word, a day and a
 * version, never a title, a name, a file name or a token.
 */
final class SpeakerPermissions
{
    public const STALE = 'Your permissions changed in the meantime. Check them and save again.';

    public const CANNOT_GIVE = 'Permissions can be given once your lecture is scheduled.';

    public const SAVED = 'Thank you. Your permissions are saved.';

    /** The three boxes: the unit's column and, as the name of the form field and the proposal's column, the same permission. */
    public const FIELDS = ['perm_recording', 'perm_slides_share', 'perm_slides_adapt'];

    public const FLAGS = [
        'permission_recording' => 'perm_recording',
        'permission_slides_share' => 'perm_slides_share',
        'permission_slides_adapt' => 'perm_slides_adapt',
    ];

    /** A fingerprint of what is stored, sent with the form to find a form that was loaded before another change. */
    public static function fingerprint(LectureProposal $proposal): string
    {
        return hash('sha256', json_encode([
            (bool) $proposal->perm_recording,
            (bool) $proposal->perm_slides_share,
            (bool) $proposal->perm_slides_adapt,
            $proposal->permissions_at?->getTimestamp(),
            $proposal->permissions_text_version,
            $proposal->permission_withdrawn_at?->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /** "Scheduled" or later, and no outcome. */
    public static function canGive(LectureProposal $proposal): bool
    {
        return ProposalStatus::outcome($proposal) === null && (int) $proposal->step >= 3;
    }

    public static function holdsPermission(LectureProposal $proposal): bool
    {
        return (bool) $proposal->perm_recording || (bool) $proposal->perm_slides_share || (bool) $proposal->perm_slides_adapt;
    }

    /** The section is shown when a permission can be given, or when one is held (so it can be withdrawn). */
    public static function shows(LectureProposal $proposal): bool
    {
        return self::canGive($proposal) || self::holdsPermission($proposal);
    }

    /** The validator of the form: the three boxes (nothing or 1) and the stamp. Anything else in the post is ignored. */
    public static function validator(array $input): ValidatorContract
    {
        $rules = ['perm_stamp' => ['required', 'string', 'size:64']];
        $messages = ['perm_stamp.*' => self::STALE];
        foreach (self::FLAGS as $field) {
            $rules[$field] = ['nullable', 'string', 'in:1'];
            $messages[$field.'.*'] = 'Please choose one.';
        }

        return Validator::make(collect($input)->only(array_keys($rules))->all(), $rules, $messages);
    }

    /**
     * The wanted values from a validated post: an unticked box sends nothing.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, bool> keyed by the unit's column names
     */
    public static function wantedFrom(array $validated): array
    {
        $wanted = [];
        foreach (self::FLAGS as $key => $field) {
            $wanted[$key] = ($validated[$field] ?? null) === '1';
        }

        return $wanted;
    }

    /**
     * The whole save for a controller: validates the post, changes under the lock and, after the commit, deletes the
     * slides files that were dropped. Both routes (member and private link) call this and nothing else.
     *
     * @return array{result: 'invalid'|'refused'|'same'|'saved', validator: ValidatorContract, errors: array<string, string>}
     */
    public static function submit(int $proposalId, array $input, ?int $actorId): array
    {
        $validator = self::validator($input);
        if ($validator->fails()) {
            return ['result' => 'invalid', 'validator' => $validator, 'errors' => []];
        }
        $valid = $validator->validated();
        $changed = self::change($proposalId, self::wantedFrom($valid), (string) $valid['perm_stamp'], $actorId);
        if ($changed['errors'] !== []) {
            // Pressing the button without a change is no mistake, so it gets a plain sentence and no red box (R1-97).
            return ['result' => in_array(UnitPermissions::NOTHING_CHANGED, $changed['errors'], true) ? 'same' : 'refused', 'validator' => $validator, 'errors' => $changed['errors']];
        }
        // After the commit, so that a file is never deleted and a line never written for a change that was rolled back.
        WithdrawalRecord::appendSafely($changed['withdrawals']);
        UnitSlides::deleteFiles($changed['unitFiles']);
        ProposalFiles::deleteFiles($changed['proposalFiles']);

        return ['result' => 'saved', 'validator' => $validator, 'errors' => []];
    }

    /**
     * Saves what the speaker wants, or says why not. One transaction; the files are deleted by the caller after it.
     *
     * @param  array<string, bool>  $wanted  keyed by the unit's column names (PermissionTexts::LABELS)
     * @return array{errors: array<string, string>, stale: bool, unitFiles: list<string>, proposalFiles: list<string>, withdrawals: list<array{0: string, 1: int, 2: int, 3: string, 4: string}>}
     */
    public static function change(int $proposalId, array $wanted, string $stamp, ?int $actorId): array
    {
        $none = ['errors' => [], 'stale' => false, 'unitFiles' => [], 'proposalFiles' => [], 'withdrawals' => []];

        return DB::transaction(function () use ($proposalId, $wanted, $stamp, $actorId, $none): array {
            $proposal = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
            $fail = fn (string $message, bool $stale = false): array => ['errors' => ['permissions' => $message], 'stale' => $stale] + $none;

            if (! hash_equals(self::fingerprint($proposal), $stamp)) {
                return $fail(self::STALE, true);
            }
            if (($wanted['permission_slides_adapt'] ?? false) && ! ($wanted['permission_slides_share'] ?? false)) {
                return $fail(UnitPermissions::ADAPT_NEEDS_SHARE);
            }

            $gives = false;
            $takes = false;
            $same = true;
            foreach (self::FLAGS as $key => $column) {
                $now = ($wanted[$key] ?? false) === true;
                $was = $proposal->getAttribute($column) === true;
                $same = $same && $now === $was;
                $gives = $gives || ($now && ! $was);
                $takes = $takes || (! $now && $was);
            }
            if ($same) {
                return $fail(UnitPermissions::NOTHING_CHANGED);
            }
            if ($gives && ! self::canGive($proposal)) {
                return $fail(self::CANNOT_GIVE);
            }

            // Second lock, always after the proposal (the lecture team's save in the editor uses the same order).
            $unit = TeachingUnit::query()->where('lecture_proposal_id', $proposal->id)->lockForUpdate()->first();
            $moment = now();
            $share = ($wanted['permission_slides_share'] ?? false) === true;

            $values = [];
            foreach (self::FLAGS as $key => $column) {
                $values[$column] = ($wanted[$key] ?? false) === true;
            }
            if ($gives) {
                $values += ['permissions_at' => $moment, 'permissions_text_version' => PermissionTexts::VERSION, 'permissions_source' => TeachingUnit::SOURCE_ONLINE];
            }
            if ($takes) {
                $values['permission_withdrawn_at'] = $moment;
            }
            $proposalFiles = [];
            if (! $share) {
                if (is_string($proposal->slides_path) && $proposal->slides_path !== '') {
                    $proposalFiles[] = $proposal->slides_path;
                }
                $values += ['slides_path' => null, 'slides_ext' => null, 'slides_uploaded_at' => null];
            }
            $withdrawals = [];
            foreach (self::FLAGS as $key => $column) {
                if ($proposal->getAttribute($column) === true && $values[$column] === false) {
                    $withdrawals[] = ['proposal', (int) $proposal->id, (int) $proposal->created_at?->getTimestamp(), WithdrawalRecord::WORDS[$key], 'speaker'];
                }
            }
            $proposal->forceFill($values)->save();

            $unitFiles = [];
            if ($unit !== null) {
                if (! UnitDraft::isWithheld($unit)) {
                    foreach (self::FLAGS as $key => $column) {
                        if ($unit->getAttribute($key) === true && $values[$column] === false) {
                            $withdrawals[] = ['unit', (int) $unit->id, (int) $unit->created_at?->getTimestamp(), WithdrawalRecord::WORDS[$key], 'speaker'];
                        }
                    }
                    // Only a unit that is written loses its files: a withheld unit keeps its columns, so it keeps its files.
                    $unitFiles = $share ? [] : UnitSlides::paths($unit);
                    $unitValues = $values;
                    foreach (self::FLAGS as $key => $column) {
                        $unitValues[$key] = $unitValues[$column];
                        unset($unitValues[$column]);
                    }
                    unset($unitValues['slides_path'], $unitValues['slides_ext'], $unitValues['slides_uploaded_at']);
                    $unit->forceFill($unitValues);
                    if (! $share) {
                        UnitPermissions::dropSlides($unit);
                    }
                    $unit->save();
                }
            }

            TeachingLog::write(TeachingLog::PERMISSIONS, $actorId, $unit?->id, $proposal->id, self::detail($proposal));

            return ['unitFiles' => $unitFiles, 'proposalFiles' => $proposalFiles, 'withdrawals' => $withdrawals] + $none;
        });
    }

    /**
     * After the lecture team recorded a change on a linked unit: the proposal follows, so that "My lectures", "Download
     * my data" and the paper notice show the truth. Both rows are locked by the caller (proposal first). The proposal's
     * `permission_withdrawn_at` is never touched. Returns the proposal's slides files to delete after the commit.
     *
     * @return list<string>
     */
    public static function mirrorFromUnit(LectureProposal $proposal, TeachingUnit $unit): array
    {
        $values = [
            'perm_recording' => (bool) $unit->permission_recording,
            'perm_slides_share' => (bool) $unit->permission_slides_share,
            'perm_slides_adapt' => (bool) $unit->permission_slides_adapt,
            'permissions_at' => $unit->permissions_at,
            'permissions_text_version' => $unit->permissions_text_version,
            'permissions_source' => $unit->permissions_source,
        ];
        $files = [];
        if (! $unit->permission_slides_share) {
            if (is_string($proposal->slides_path) && $proposal->slides_path !== '') {
                $files[] = $proposal->slides_path;
            }
            $values += ['slides_path' => null, 'slides_ext' => null, 'slides_uploaded_at' => null];
        }
        $proposal->forceFill($values)->save();

        return $files;
    }

    /** The values for the log line: only flags, a word, a day and a version. At most 60 characters. */
    public static function detail(LectureProposal $proposal): string
    {
        $text = 'rec='.(int) $proposal->perm_recording.' share='.(int) $proposal->perm_slides_share.' adapt='.(int) $proposal->perm_slides_adapt.' online';
        if ($proposal->permissions_at !== null) {
            $text .= ' '.CarbonImmutable::instance($proposal->permissions_at)->setTimezone(UnitDraft::TIMEZONE)->format('Y-m-d');
        }
        if ($proposal->permissions_text_version !== null) {
            $text .= ' '.$proposal->permissions_text_version;
        }

        return mb_substr($text, 0, 60);
    }
}
