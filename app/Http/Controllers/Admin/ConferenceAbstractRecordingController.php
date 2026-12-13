<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AbstractRecording;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceAbstractRecordingRequest;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractAgreement;
use App\Models\ContentLog;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * The recording, the transcript and the presenters' agreement of an abstract (R4-09), for the conference team (the route
 * carries `can:manage-conference`). The abstract has no draft: a save shows at once, once the abstract is public.
 *
 * Nothing shows without the agreement (see `ConferenceAbstract::showsRecording()`). Unticking changes the agreement only: link,
 * transcript, source and date stay stored so the team can tick again. Each change of the agreement adds a row of the history.
 * A withheld title is refused first, again on the locked row, and last by the model. The status, the title and the content
 * fields are never read here. The log and the status texts hold ids and words only (the session table is backed up).
 */
class ConferenceAbstractRecordingController extends Controller
{
    public function update(ConferenceAbstractRecordingRequest $request, Conference $conference, ConferenceAbstract $abstract): RedirectResponse
    {
        $values = $request->recordingValues();
        $actor = $request->user()->id;
        $back = redirect()->to(route('admin.conference.abstracts.edit', [$conference, $abstract]).'#recording');

        $record = null;
        try {
            $outcome = DB::transaction(function () use ($abstract, $values, $actor, &$record): string {
                $row = ConferenceAbstract::query()->whereKey($abstract->id)->lockForUpdate()->firstOrFail();
                if ($row->isWithheld()) {
                    return 'withheld';
                }
                if (! hash_equals(AbstractRecording::fingerprint($row), $values['stamp'])) {
                    return 'stale';
                }

                $wasAgreed = $row->recording_agreed === true;
                $hasLink = $values['recording_id'] !== null;
                $row->forceFill([
                    'recording_provider' => $values['recording_provider'],
                    'recording_id' => $values['recording_id'],
                    'recording_minutes' => $values['recording_minutes'],
                    // A saved link ends "in preparation", so it cannot come back when the link is removed later.
                    'recording_soon' => $values['recording_soon'] && ! $hasLink,
                    'transcript' => $values['transcript'],
                    'transcript_checked' => $values['transcript_checked'],
                    'recording_agreed' => $values['agreed'],
                ]);
                if ($values['agreed']) {
                    $row->forceFill(['recording_agreed_source' => $values['source'], 'recording_agreed_on' => $values['agreed_on']]);
                }

                $recordingChanged = $row->isDirty(AbstractRecording::RECORDING_PART);
                $agreementChanged = $row->isDirty(AbstractRecording::AGREEMENT_PART);
                $row->save();

                if ($recordingChanged) {
                    ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::EDITED, $actor, $row->id);
                }
                if ($agreementChanged) {
                    ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::AGREEMENT, $actor, $row->id);
                    (new ConferenceAbstractAgreement)->forceFill([
                        'conference_abstract_id' => $row->id,
                        'agreed' => $values['agreed'],
                        'source' => $values['agreed'] ? $values['source'] : null,
                        'agreed_on' => $values['agreed'] ? $values['agreed_on'] : null,
                        'changed_by' => $actor,
                    ])->save();
                }

                // Only the box itself is recorded: a new source or date alone changes nothing a restore must keep.
                if ($wasAgreed !== $values['agreed']) {
                    $record = [$row->id, (int) $row->created_at?->getTimestamp(), $values['agreed'] ? 'agreed' : 'withdrawn'];
                }

                return $wasAgreed && ! $values['agreed'] ? 'withdrawn' : 'saved';
            });
        } catch (WithheldTalkException) {
            $outcome = 'withheld';
        }

        // After the commit (R4-37): the restore applies a withdrawal again, and a later tick ends it. A failure never blocks the save.
        if ($record !== null && in_array($outcome, ['withdrawn', 'saved'], true)) {
            WithdrawalRecord::appendAbstractSafely([$record]);
        }

        return match ($outcome) {
            'withheld' => $back->withErrors(['recording' => WithheldTalks::RECORDING_MESSAGE]),
            'stale' => $back->withErrors(['recording_stamp' => AbstractRecording::STALE_MESSAGE]),
            'withdrawn' => $back->with('status', AbstractRecording::WITHDRAWN_MESSAGE),
            default => $back->with('status', AbstractRecording::SAVED_MESSAGE),
        };
    }
}
