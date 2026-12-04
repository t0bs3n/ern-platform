@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Problem reports | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'reports'])
    <div>
        <h2 class="x-h2">Problem reports</h2>
        <p class="x-small x-muted">Notes from visitors about mistakes in an entry, oldest first. Notes do not say who sent them. A note marked as done is deleted after {{ \App\Models\PublicationReport::KEEP_CLOSED_DAYS }} days.</p>
        @if ($reports->isEmpty())
            <div class="x-empty">No open problem reports.</div>
        @else
            <ul class="x-list">
                @foreach ($reports as $report)
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Sent on {{ $report->created_at->format('j F Y') }}</span>
                                <span class="x-item-title" style="font-size:.9375rem">@if ($report->publication->status === \App\Models\Publication::PUBLISHED)<a href="{{ route('database.show', $report->publication->slug) }}">{{ $report->publication->title }}</a>@else{{ $report->publication->title }} (not public)@endif</span>
                                <span class="x-item-by" style="white-space:pre-line">{{ $report->note }}</span>
                            </div>
                            <div class="x-row">
                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.edit', $report->publication) }}">Edit the entry<span class="x-vh"> {{ $report->publication->title }}</span></a>
                                <form method="POST" action="{{ route('admin.database.reports.done', $report) }}">
                                    @csrf
                                    <button class="btn btn-primary x-btn-sm" type="submit">Mark as done<span class="x-vh">: note on {{ $report->publication->title }}</span></button>
                                </form>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($reports->hasPages())
                <nav class="news-pagination" aria-label="Problem report pages">
                    @if (! $reports->onFirstPage())<a class="page-numbers" href="{{ $reports->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $reports->currentPage() }}</span>
                    @if ($reports->hasMorePages())<a class="page-numbers" href="{{ $reports->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
    </div>
@endsection
