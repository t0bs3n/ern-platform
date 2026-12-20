<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Press\PressCheck;
use App\Press\PressCheckOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * The editor's check of press headlines (R6-04). The routes carry can:edit-content; every action checks it again. The id of a headline
 * goes to PressCheck as a number (no model binding), so a headline that vanished gives a sentence and not a 404 page. Every answer is a
 * redirect to the list.
 */
class PressCheckController extends Controller
{
    public const PER_PAGE = 50;

    public const MAX_SHOW_ALL = 50;

    public function index(Request $request): View
    {
        $sourceId = $this->sourceId($request->query('source'));
        $filter = fn ($query) => $sourceId === null ? $query : $query->where('press_source_id', $sourceId);

        $waiting = $filter(PressItem::query()->with('source')->where('status', PressItem::WAITING))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();
        $shown = $filter(PressItem::query()->with('source')->where('status', PressItem::SHOWN))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::PER_PAGE)->get();
        $leftOut = $filter(PressItem::query()->with('source')->where('status', PressItem::LEFT_OUT)->where('decided_at', '>=', now()->subDays(7)))
            ->orderByDesc('decided_at')->orderByDesc('id')->limit(self::PER_PAGE)->get();

        return view('admin.content.press', [
            'sources' => PressSource::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'sourceId' => $sourceId,
            'waiting' => $waiting,
            'shown' => $shown,
            'leftOut' => $leftOut,
            'showable' => $waiting->getCollection()->filter(fn (PressItem $item) => $item->safeUrl() !== null)->pluck('id')->all(),
        ]);
    }

    public function show(Request $request, int $item, PressCheck $check): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        return $this->answer($request, $check->show($item, $request->user()->id), 'Shown to members.');
    }

    public function leaveOut(Request $request, int $item, PressCheck $check): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        return $this->answer($request, $check->leaveOut($item, $request->user()->id), 'Left out.');
    }

    public function takeDown(Request $request, int $item, PressCheck $check): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        return $this->answer($request, $check->takeDown($item, $request->user()->id), 'Taken down.');
    }

    public function showPage(Request $request, PressCheck $check): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);
        $valid = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_SHOW_ALL],
            'items.*' => ['integer', 'min:1', 'distinct'],
        ]);
        if ($valid->fails()) {
            return $this->back($request)->with('status', 'Nothing changed.');
        }
        $ids = array_map('intval', array_values((array) $request->input('items')));
        $result = $check->showMany($ids, $request->user()->id);

        if ($result['shown'] === 0) {
            return $this->back($request)->with('status', 'Nothing changed: these headlines were checked already.');
        }
        $sentence = $result['shown'] === 1 ? '1 headline shown to members.' : $result['shown'].' headlines shown to members.';
        if ($result['skipped'] > 0) {
            $sentence .= ' '.$result['skipped'].' stayed as they were.';
        }

        return $this->back($request)->with('status', $sentence);
    }

    private function answer(Request $request, PressCheckOutcome $outcome, string $done): RedirectResponse
    {
        return $this->back($request)->with('status', match ($outcome) {
            PressCheckOutcome::Done => $done,
            PressCheckOutcome::Skipped => 'Nothing changed: this headline was checked already.',
            PressCheckOutcome::Missing => 'This headline is not in the list any more.',
            PressCheckOutcome::LinkRefused => "Nothing changed: the link does not lead to this source's website. Leave it out.",
        });
    }

    private function back(Request $request): RedirectResponse
    {
        $source = $this->sourceId($request->input('source'));

        return redirect()->route('admin.content.press.index', $source === null ? [] : ['source' => $source]);
    }

    /** A source id from the address or the form: only digits and only a source that exists, else all sources. */
    private function sourceId(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\d{1,10}$/D', $value) !== 1) {
            return null;
        }

        return PressSource::query()->whereKey((int) $value)->exists() ? (int) $value : null;
    }
}
