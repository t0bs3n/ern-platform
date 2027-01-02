<?php

namespace App\Http\Controllers;

use App\Http\Requests\LectureProposalRequest;
use App\Models\User;
use App\Teaching\ProposalSpeaker;
use App\Teaching\SpeakerMaterials;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "My lectures" for a member (R3-15). A member sees and changes only the proposals sent from their own account: every
 * lookup starts from the signed-in user, so another member's proposal, a guest's proposal with the same e-mail
 * address and an unknown number all end in the same 404. The role is checked by the route (`can:use-member-area`).
 * Nothing here uses the "previous address" of the session: every answer redirects to a fixed address.
 */
class MyLecturesController extends Controller
{
    /** Visitors and signed-in accounts without the member role get the guest text. */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $proposals = collect();
        $member = $user instanceof User && $user->can('use-member-area');
        if ($member) {
            $proposals = $user->lectureProposals()->with(['series', 'feedback', 'seriesLecture.series'])
                ->orderByDesc('created_at')->orderByDesc('id')->get();
        }

        return response()->view('teaching.my-lectures', [
            'proposals' => $proposals,
            'viewer' => $member ? 'member' : 'guest',
            'limits' => LectureProposalRequest::LIMITS,
            'team' => (string) config('ern.lecture_team_email'),
        ]);
    }

    public function withdraw(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        $done = ProposalSpeaker::withdraw($proposal, $user->id);

        return $this->fixed($proposal->id)->with('status', $done
            ? 'Your proposal is withdrawn.'
            : 'This proposal can no longer be withdrawn here. Write to the lecture team at '.config('ern.lecture_team_email').'.');
    }

    public function revise(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        $validator = ProposalSpeaker::revisionValidator($request->all());
        if ($validator->fails()) {
            return $this->fixed($proposal->id)->withErrors($validator, 'revise'.$proposal->id)
                ->withInput($request->only(ProposalSpeaker::REVISE_FIELDS))->with('revise_card', $proposal->id);
        }

        if (! ProposalSpeaker::revise($proposal, $validator->validated(), $user->id)) {
            return $this->fixed($proposal->id)->withInput($request->only(ProposalSpeaker::REVISE_FIELDS))
                ->with('revise_card', $proposal->id)
                ->with('status', 'This proposal changed in the meantime. Reload the page to see its status.');
        }

        return $this->fixed($proposal->id)->with('status', 'Sent again. The lecture team reviews the revised proposal.');
    }

    public function permissions(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        $done = SpeakerPermissions::submit($proposal->id, $request->all(), $user->id);
        $bag = 'permissions'.$proposal->id;

        return match ($done['result']) {
            'invalid' => $this->fixed($proposal->id)->withErrors($done['validator'], $bag)
                ->withInput($request->only(SpeakerPermissions::FIELDS))
                ->with('permissions_card', $proposal->id),
            'refused' => $this->fixed($proposal->id)->withErrors($done['errors'], $bag),
            'same' => $this->fixed($proposal->id)->with('status', UnitPermissions::NOTHING_CHANGED),
            default => $this->fixed($proposal->id)->with('status', SpeakerPermissions::SAVED),
        };
    }

    public function slides(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        // Only the file is read: an id or a name in the post is ignored, and the file is never flashed back.
        return $this->answer($proposal->id, SpeakerMaterials::uploadSlides($proposal->id, $request->file('slides')));
    }

    public function texts(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        return $this->answer($proposal->id, SpeakerMaterials::saveTexts($proposal->id, $request->only(array_keys(SpeakerMaterials::TEXTS))), true);
    }

    public function send(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $proposal = $user->lectureProposals()->whereKey($id)->firstOrFail();

        return $this->answer($proposal->id, SpeakerMaterials::send($proposal->id, $user->id));
    }

    /**
     * @param  array{result: string, errors: array<string, string>, status: ?string}  $done
     */
    private function answer(int $id, array $done, bool $texts = false): RedirectResponse
    {
        $back = $this->fixed($id);
        if (in_array($done['result'], ['saved', 'same'], true)) {
            return $back->with('status', $done['status']);
        }
        $back = $back->withErrors($done['errors'], 'materials'.$id);

        // Only the three texts come back to the form, and only after a validation error.
        return $texts && $done['result'] === 'invalid'
            ? $back->withInput(request()->only(array_keys(SpeakerMaterials::TEXTS)))->with('materials_card', $id)
            : $back;
    }

    /** A fixed address, never the page the visitor came from. */
    private function fixed(int $id): RedirectResponse
    {
        return redirect('/teaching/my-lectures#proposal-'.$id);
    }
}
