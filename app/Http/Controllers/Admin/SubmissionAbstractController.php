<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AbstractFromSubmission;
use App\Conference\AbstractFromSubmissionRefused;
use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Abstract drafts from the accepted submissions (R5-14): the confirmation page and the button. The routes carry
 * `can:manage-conference`; the role is read again inside the transaction (App\Conference\AbstractFromSubmission). Nothing is read
 * from the post except the CSRF token. The page never changes anything on GET.
 */
class SubmissionAbstractController extends Controller
{
    public const NONE_WAITING = 'There is no accepted submission without an abstract draft.';

    public const CLASH = 'Someone changed the abstracts in the meantime. Nothing was created. Please try again.';

    public function __construct(private readonly AbstractFromSubmission $abstracts) {}

    public function confirm(Request $request, Conference $conference): View
    {
        return view('admin.conference.submissions.abstracts', [
            'conference' => $conference,
            'waiting' => AbstractFromSubmission::count($conference, $request->user()),
            'ownWaiting' => AbstractFromSubmission::ownWaiting($conference, $request->user()),
        ]);
    }

    public function store(Request $request, Conference $conference): RedirectResponse
    {
        try {
            $done = $this->abstracts->createAll($conference, $request->user());
        } catch (AbstractFromSubmissionRefused $refusal) {
            abort($refusal->abort);
        } catch (UniqueConstraintViolationException) {
            return redirect()->to(route('admin.conference.submissions.index', $conference))->with('status', self::CLASH);
        }

        $parts = [];
        if ($done['created'] > 0) {
            $parts[] = 'Created '.$done['created'].' abstract '.($done['created'] === 1 ? 'draft' : 'drafts').'. Check each one before you publish it.';
        }
        if ($done['existing'] > 0) {
            $parts[] = $done['existing'].' skipped: an abstract with the same reference number exists.';
        }
        if ($done['unfit'] > 0) {
            $parts[] = $done['unfit'].' could not be made: the text does not fit an abstract. Add '.($done['unfit'] === 1 ? 'it' : 'them').' by hand.';
        }
        if ($parts === []) {
            $parts[] = self::NONE_WAITING;
        }

        return redirect()->to(route('admin.conference.abstracts.index', [$conference, 'status' => ConferenceAbstract::DRAFT]))->with('status', implode(' ', $parts));
    }
}
