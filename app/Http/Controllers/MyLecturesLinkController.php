<?php

namespace App\Http\Controllers;

use App\Http\Requests\LectureProposalRequest;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalSpeaker;
use App\Teaching\SpeakerMaterials;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The speaker's private link (R3-15). The token is the only key: the proposal is found by it and by nothing the form
 * sends. Opening the page changes nothing (e-mail scanners open links). The token is never written to the log, the
 * session, a cache, a queue or the page itself: the forms have no address of their own and post to this address, and
 * every answer redirects to a fixed address built from the token in the Location header only. Never the page the visitor came from.
 */
class MyLecturesLinkController extends Controller
{
    public function show(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $proposal = ProposalLink::find($token);
        if ($proposal === null) {
            return $this->invalid();
        }

        $proposal->load(['series', 'feedback', 'seriesLecture.series']);

        return response()->view('teaching.my-lectures', [
            'proposals' => collect([$proposal]),
            'viewer' => 'link',
            'limits' => LectureProposalRequest::LIMITS,
            'team' => (string) config('ern.lecture_team_email'),
        ]);
    }

    public function act(Request $request, #[\SensitiveParameter] string $token): Response|RedirectResponse
    {
        $proposal = ProposalLink::find($token);
        if ($proposal === null) {
            return $this->invalid();
        }

        // Only the word "do", the seven revision fields, the permission fields, the slides file and the three texts are read. An id, a step, an outcome, a name or an address in the post is ignored.
        $do = $request->input('do');
        $own = $this->own($token);

        if ($do === 'withdraw') {
            $done = ProposalSpeaker::withdraw($proposal, null);

            return $own->with('status', $done
                ? 'Your proposal is withdrawn.'
                : 'This proposal can no longer be withdrawn here. Write to the lecture team at '.config('ern.lecture_team_email').'.');
        }

        if ($do === 'revise') {
            $validator = ProposalSpeaker::revisionValidator($request->all());
            $card = 'revise'.$proposal->id;
            if ($validator->fails()) {
                return $own->withErrors($validator, $card)
                    ->withInput($request->only(ProposalSpeaker::REVISE_FIELDS))->with('revise_card', $proposal->id);
            }
            if (! ProposalSpeaker::revise($proposal, $validator->validated(), null)) {
                return $own->withInput($request->only(ProposalSpeaker::REVISE_FIELDS))->with('revise_card', $proposal->id)
                    ->with('status', 'This proposal changed in the meantime. Reload the page to see its status.');
            }

            return $own->with('status', 'Sent again. The lecture team reviews the revised proposal.');
        }

        if ($do === 'permissions') {
            // The proposal is the one of the token. An id in the post is never read.
            $done = SpeakerPermissions::submit($proposal->id, $request->all(), null);
            $bag = 'permissions'.$proposal->id;

            return match ($done['result']) {
                'invalid' => $own->withErrors($done['validator'], $bag)->withInput($request->only(SpeakerPermissions::FIELDS))
                    ->with('permissions_card', $proposal->id),
                'refused' => $own->withErrors($done['errors'], $bag),
                'same' => $own->with('status', UnitPermissions::NOTHING_CHANGED),
                default => $own->with('status', SpeakerPermissions::SAVED),
            };
        }

        if ($do === 'slides' || $do === 'texts' || $do === 'send') {
            // The proposal is the one of the token. An id in the post is never read; the file is never flashed back.
            $done = match ($do) {
                'slides' => SpeakerMaterials::uploadSlides($proposal->id, $request->file('slides')),
                'texts' => SpeakerMaterials::saveTexts($proposal->id, $request->only(array_keys(SpeakerMaterials::TEXTS))),
                default => SpeakerMaterials::send($proposal->id, null),
            };
            if (in_array($done['result'], ['saved', 'same'], true)) {
                return $own->with('status', $done['status']);
            }
            $answer = $own->withErrors($done['errors'], 'materials'.$proposal->id);

            return $do === 'texts' && $done['result'] === 'invalid'
                ? $answer->withInput($request->only(array_keys(SpeakerMaterials::TEXTS)))->with('materials_card', $proposal->id)
                : $answer;
        }

        return $own->withErrors(['do' => 'This field is needed.']);
    }

    /** The page of the link again: the token goes into the Location header only. */
    private function own(#[\SensitiveParameter] string $token): RedirectResponse
    {
        return redirect('/teaching/my-lectures/'.$token);
    }

    private function invalid(): Response
    {
        return response()->view('teaching.my-lectures-invalid', [
            'team' => (string) config('ern.lecture_team_email'),
        ], 404);
    }
}
