<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NewsRequest;
use App\Models\ContentLog;
use App\Models\News;
use App\Support\CleanImage;
use App\Support\ImageRefused;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Editors write news posts (R1-01). Routes carry can:edit-content; the request checks it again. */
class NewsController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['title', 'category', 'summary', 'body', 'image_path', 'image_alt', 'status', 'published_at'];

    public function create(): View
    {
        return view('admin.content.news-form', ['news' => new News(['status' => News::DRAFT])]);
    }

    public function store(NewsRequest $request): View|RedirectResponse
    {
        if ($request->boolean('preview')) {
            return $this->preview($request, new News);
        }

        $news = new News;
        $news->slug = News::uniqueSlug($request->string('title'));
        $this->fill($news, $request, ContentLog::CREATED);

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$news->title);
    }

    public function edit(News $news): View
    {
        return view('admin.content.news-form', ['news' => $news]);
    }

    public function update(NewsRequest $request, News $news): View|RedirectResponse
    {
        if ($request->boolean('preview')) {
            return $this->preview($request, $news);
        }

        $this->fill($news, $request, ContentLog::EDITED);

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$news->title);
    }

    /** Show the entered text as it will look, without saving anything. */
    private function preview(NewsRequest $request, News $news): View
    {
        // Old input for this page only, so it cannot spill into the next form.
        $request->session()->now('_old_input', $request->except(['image', '_token', '_method']));
        $draft = (clone $news)->fill($request->safe()->except(['image', 'remove_image', 'published_at']));

        return view('admin.content.news-form', ['news' => $news, 'preview' => $draft]);
    }

    private function fill(News $news, NewsRequest $request, string $logAction): void
    {
        $news->fill($request->safe()->only(['title', 'category', 'summary', 'body', 'status']));
        $news->image_alt = $request->filled('image_alt') ? $request->string('image_alt')->toString() : null;

        $date = $request->date('published_at');
        // The form shows only the day. Saving the same day again keeps the time it was published.
        if ($date !== null && $news->published_at?->toDateString() === $date->toDateString()) {
            $date = $news->published_at;
        } elseif ($date !== null && $date->isFuture() && $date->toDateString() === now(config('ern.event_timezone'))->toDateString()) {
            // Shortly after midnight in Germany "today" is still ahead in UTC: the post would wait one or two hours (R1-86).
            $date = now();
        }
        $news->published_at = $date ?? ($news->status === News::PUBLISHED ? ($news->published_at ?? now()) : null);

        // The new image is stored first. The old one goes only when the post is saved (R1-66).
        $changesImage = $request->boolean('remove_image') || $request->hasFile('image');
        $stored = null;
        if ($request->hasFile('image')) {
            // Saved again without its metadata (R1-50): a photo can say where it was taken.
            try {
                $image = CleanImage::picture($request->file('image'));
            } catch (ImageRefused $e) {
                throw ValidationException::withMessages(['image' => $e->reason === ImageRefused::IMAGE_TOO_LARGE
                    ? 'The image may be at most '.CleanImage::MAX_NEWS_PIXELS.' pixels wide and high.' : 'Choose a JPG, PNG or WebP image.']);
            }
            // Private storage; served by NewsImageController, which checks who may see it. The disk says false when it could not write.
            $path = 'news-images/'.Str::random(40).'.'.$image['extension'];
            $stored = Storage::disk('local')->put($path, $image['bytes']) ? $path : null;
            if (! is_string($stored)) {
                throw ValidationException::withMessages(['image' => 'The image could not be saved. Nothing was changed. Please try again.']);
            }
        }
        if ($changesImage) {
            $news->image_path = $stored;
        }

        if ($news->image_path === null) {
            $news->image_alt = null;
        }

        try {
            DB::transaction(function () use ($news, $request, $logAction, $changesImage) {
                if ($news->exists) {
                    SeenStamp::checkStored($request, $news, self::FORM_COLUMNS);
                }
                // Read under the lock: another editor may have replaced the image since this form was opened.
                $old = $changesImage && $news->exists ? News::query()->whereKey($news->id)->lockForUpdate()->value('image_path') : null;
                $news->save();
                ContentLog::write(ContentLog::KIND_NEWS, $logAction, $request->user()->id, $news->id);
                // An image that another editor added a moment ago, and that this form did not know, stays.
                if ($old !== null && $news->wasChanged('image_path')) {
                    DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete($old)));
                }
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                rescue(fn () => Storage::disk('local')->delete($stored));
            }
            throw $e;
        }
    }
}
