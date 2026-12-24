<?php

namespace App\Http\Controllers;

use App\Models\Publication;
use App\Models\PublicationReport;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "Report a problem with this entry" (R2-14). Anyone may send a note. Only the entry and the
 * note are stored, never who sent it; the rate limit lives in the cache only.
 */
class PublicationReportController extends Controller
{
    public function store(Request $request, string $slug): RedirectResponse
    {
        $publication = Publication::published()->where('slug', $slug)->firstOrFail();
        $back = route('database.show', $publication->slug).'#report';

        $validator = Validator::make($request->only('note', 'website'), [
            'note' => ['required', 'string', 'min:5', 'max:1000'],
            'website' => ['nullable', 'string', 'max:500'],
        ], [
            'note.required' => 'Say in a few words what is wrong.',
            'note.string' => 'Say in a few words what is wrong.',
            'note.min' => 'Say in a few words what is wrong.',
            'note.max' => 'This is too long.',
        ]);
        if ($validator->fails()) {
            return redirect()->to($back)->withErrors($validator, 'report')->withInput($request->only('note'));
        }

        // A robot filled the hidden field: the same answer, nothing stored.
        if (blank($request->input('website'))) {
            (new PublicationReport)->forceFill([
                'publication_id' => $publication->id,
                'note' => trim(Input::text($request->input('note'))),
                'status' => PublicationReport::OPEN,
            ])->save();
        }

        return redirect()->to($back)->with('reported', true);
    }
}
