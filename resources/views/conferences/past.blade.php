@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name, 'description' => $conference->name.': '.$conference->theme])

@section('content')
    @include('conferences._past-head', ['active' => 'summary'])
    <div class="container-ern content-wrap x-stack">
        <div class="x-cols x-side-first">
            <article class="entry-content x-prose">
                <h2>Conference Overview</h2>
                @if (blank((string) $conference->summaryHtml()) && empty($conference->facts))
                    <p>No summary has been published yet.</p>
                @endif
                {{ $conference->summaryHtml() }}
                @if (! empty($conference->facts))
                    <dl class="x-facts" style="font-size:1rem">
                        @foreach ($conference->facts as [$label, $value])
                            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                @endif
            </article>
            @if ($abstractCount > 0 || $book || $conference->videos_url || ($conference->old_summary_url && ! \App\Support\OwnAddresses::isOwnDomain($conference->old_summary_url)))
            <aside class="x-card">
                <h2 class="x-card-h">Abstracts and recordings</h2>
                <div class="x-stack" style="gap:.625rem;align-items:flex-start">
                    @if ($abstractCount > 0)
                        <a href="{{ route('conferences.show', [$conference, 'abstracts']) }}" class="btn btn-primary x-btn-sm"><x-icon name="search" />Search the abstracts</a>
                    @endif
                    @if ($book)
                        <a href="{{ $book['url'] }}" target="_blank" rel="noopener{{ $book['own'] ? '' : ' noreferrer' }}" class="btn btn-primary x-btn-sm"><x-icon name="book" />Read the Book of Abstracts<span class="x-vh"> (PDF, opens in a new tab)</span></a>
                    @endif
                    @if ($conference->videos_url)
                        <a href="{{ $conference->videos_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline x-btn-sm"><x-icon name="video" />Videos on YouTube<span class="x-vh"> (opens in a new tab)</span></a>
                    @endif
                </div>
                @if ($conference->old_summary_url && ! \App\Support\OwnAddresses::isOwnDomain($conference->old_summary_url))
                    <p class="x-small" style="margin-top:1rem"><a href="{{ $conference->old_summary_url }}" target="_blank" rel="noopener noreferrer">Full summary on the current site<span class="x-vh"> (opens in a new tab)</span></a></p>
                @endif
            </aside>
            @endif
        </div>
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
