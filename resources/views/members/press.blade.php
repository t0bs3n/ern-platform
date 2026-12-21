@extends('layouts.site', ['nav' => 'members', 'title' => 'Press'])

@section('content')
    <div class="container-ern content-wrap x-stack">
        <h1 style="font-size:1.75rem">Press</h1>

        @include('members._tabs', ['active' => 'press', 'newArticlesCount' => $newArticlesCount, 'pressCount' => $pressCount])

        <div class="x-stack" style="gap:1rem">
            <p class="x-small x-muted x-lead" style="margin:0">Collected automatically from the sources below{{ $lastCollected ? ', last on '.$lastCollected->format('j F Y') : '' }}. Each headline opens the original article at its source.</p>

            @if ($sources->isNotEmpty())
                <nav class="x-chips" aria-label="Source">
                    <a class="x-chip" href="{{ route('members.press') }}"@if ($sourceId === null) aria-current="page"@endif>All sources</a>
                    @foreach ($sources as $source)
                        <a class="x-chip" href="{{ route('members.press', ['source' => $source->id]) }}"@if ($sourceId === $source->id) aria-current="page"@endif>{{ $source->name }}</a>
                    @endforeach
                </nav>
            @endif

            @if ($items->isEmpty())
                <div class="x-empty">No headlines yet.</div>
            @else
                <ul class="x-list">
                    @foreach ($items as $item)
                        @php($link = $item->safeUrl())
                        <li class="x-item"><div class="x-item-row">
                            @if ($link)
                                <a class="x-item-main" href="{{ $link }}" target="_blank" rel="noopener noreferrer"><span class="x-item-meta">{{ $item->source->name }} · {{ $item->published_at?->format('j F Y') }}</span><span class="x-item-title">{{ $item->title }}</span>@if ($item->category)<span class="x-item-tags"><span class="x-tag x-grey">{{ $item->category }}</span></span>@endif<span class="x-vh"> (opens in a new tab)</span></a><span class="x-item-side"><x-icon name="ext" /></span>
                            @else
                                <div class="x-item-main"><span class="x-item-meta">{{ $item->source->name }} · {{ $item->published_at?->format('j F Y') }}</span><span class="x-item-title">{{ $item->title }}</span>@if ($item->category)<span class="x-item-tags"><span class="x-tag x-grey">{{ $item->category }}</span></span>@endif</div>
                            @endif
                        </div></li>
                    @endforeach
                </ul>
                @if ($items->hasPages())
                    <nav class="news-pagination" aria-label="Headline pages">
                        @if (! $items->onFirstPage())
                            <a class="page-numbers" href="{{ $items->previousPageUrl() }}" rel="prev">Newer headlines</a>
                        @endif
                        @if ($items->hasMorePages())
                            <a class="page-numbers" href="{{ $items->nextPageUrl() }}" rel="next">Older headlines</a>
                        @endif
                    </nav>
                @endif
            @endif
        </div>
    </div>
@endsection
