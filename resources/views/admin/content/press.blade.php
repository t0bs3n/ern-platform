@extends('admin.layout', ['tab' => 'content', 'pageTitle' => 'Press headlines | Admin area'])

@section('panel')
    <div>
        <h2 class="x-h2">Press headlines</h2>
        <p class="x-small x-muted" style="margin:-.5rem 0 .75rem">Members see a headline only after you press "Show to members". Check that it is about esports and that the link opens the right article.</p>
        <p class="x-small" style="margin:0 0 1rem"><a class="x-link" href="{{ route('admin.content.press.sources.index') }}">Open the press sources</a></p>

        <nav class="x-chips" aria-label="Source" style="margin-bottom:1.5rem">
            <a class="x-chip" href="{{ route('admin.content.press.index') }}"{!! $sourceId === null ? ' aria-current="page"' : '' !!}>All sources</a>
            @foreach ($sources as $source)
                <a class="x-chip" href="{{ route('admin.content.press.index', ['source' => $source->id]) }}"{!! $sourceId === $source->id ? ' aria-current="page"' : '' !!}>{{ $source->name }}</a>
            @endforeach
        </nav>

        <h2 class="x-h2">Waiting for a check ({{ $waiting->total() }})</h2>
        @if ($waiting->isEmpty())
            <div class="x-empty">No headlines wait for a check.</div>
        @else
            <ul class="x-list">
                @foreach ($waiting as $item)
                    @include('admin.content._press-row', ['item' => $item, 'mode' => 'waiting', 'sourceId' => $sourceId])
                @endforeach
            </ul>
            @if (count($showable) > 0)
                <form method="POST" action="{{ route('admin.content.press.show-page') }}" style="margin-top:1rem">
                    @csrf
                    <input type="hidden" name="source" value="{{ $sourceId }}">
                    @foreach ($showable as $id)
                        <input type="hidden" name="items[]" value="{{ $id }}">
                    @endforeach
                    <button class="btn btn-primary x-btn-sm" type="submit">Show all {{ count($showable) }} on this page</button>
                </form>
            @endif
            @if ($waiting->hasPages())
                <nav class="news-pagination" aria-label="Waiting pages">
                    @if (! $waiting->onFirstPage())<a class="page-numbers" href="{{ $waiting->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $waiting->currentPage() }}</span>
                    @if ($waiting->hasMorePages())<a class="page-numbers" href="{{ $waiting->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif

        <h2 class="x-h2" style="margin-top:2rem">Shown to members</h2>
        @if ($shown->isEmpty())
            <div class="x-empty">No headlines are shown to members.</div>
        @else
            <ul class="x-list">
                @foreach ($shown as $item)
                    @include('admin.content._press-row', ['item' => $item, 'mode' => 'shown', 'sourceId' => $sourceId])
                @endforeach
            </ul>
        @endif

        @if ($leftOut->isNotEmpty())
            <h2 class="x-h2" style="margin-top:2rem">Left out in the last 7 days</h2>
            <ul class="x-list">
                @foreach ($leftOut as $item)
                    @include('admin.content._press-row', ['item' => $item, 'mode' => 'left_out', 'sourceId' => $sourceId])
                @endforeach
            </ul>
        @endif
    </div>
@endsection
