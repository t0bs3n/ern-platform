@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Problem reports | Database | Admin area'])

@php
    use App\Models\Publication;
    use App\Models\PublicationReport;
@endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'reports'])
    <div>
        <h2 class="x-h2">Problem reports</h2>
        <p class="x-small x-muted">Notes from visitors about the Database and the atlas. People who do not want to be listed come first, then the oldest. Notes do not say who sent them. A note marked as done is deleted after {{ PublicationReport::KEEP_CLOSED_DAYS }} days.</p>
        @if ($reports->isEmpty())
            <div class="x-empty">No open problem reports.</div>
        @else
            <ul class="x-list">
                @foreach ($reports as $report)
                    @php
                        $title = $report->publication?->title ?? $report->researcher?->name;
                        $where = $title ?? 'the atlas';
                        $taken = $report->researcher?->objected_at !== null;
                    @endphp
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Sent on {{ $report->created_at->format('j F Y') }}</span>
                                @if ($report->about !== PublicationReport::ENTRY)
                                    <span class="x-item-tags"><span class="x-tag{{ $report->isObjection() ? '' : ' x-grey' }}">{{ PublicationReport::CHOICES[$report->about] ?? $report->about }}</span></span>
                                @endif
                                <span class="x-item-title" style="font-size:.9375rem">
                                    @if ($report->publication)
                                        @if ($report->publication->status === Publication::PUBLISHED)<a href="{{ route('database.show', $report->publication->slug) }}">{{ $title }}</a>@else{{ $title }} (not public)@endif
                                    @elseif ($report->researcher)
                                        <a href="{{ route('admin.database.people.show', $report->researcher->id) }}">{{ $title }}</a>
                                    @else
                                        About the atlas
                                    @endif
                                </span>
                                @if (filled($report->note))
                                    <span class="x-item-by" style="white-space:pre-line">{{ $report->note }}</span>
                                @endif
                                @if ($taken)
                                    <span class="x-small">This person is taken out already. The note stays until somebody has read it.</span>
                                @endif
                                @if ($report->isObjection())
                                    <span class="x-small x-muted">After taking somebody out, the person must also be marked in the people file, the same day.</span>
                                @endif
                            </div>
                            <div class="x-row">
                                @if ($report->isObjection() && ! $report->researcher)
                                    <a class="btn btn-primary x-btn-sm" href="{{ route('admin.database.people', ['list' => 'all']) }}">Look for the person</a>
                                @elseif ($report->publication)
                                    <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.edit', $report->publication) }}">Edit the entry<span class="x-vh"> {{ $title }}</span></a>
                                @elseif ($report->researcher)
                                    <a class="btn {{ $report->isObjection() ? 'btn-primary' : 'btn-outline' }} x-btn-sm" href="{{ route('admin.database.people.show', $report->researcher->id) }}">Open the person<span class="x-vh"> {{ $title }}</span></a>
                                @endif
                                <form method="POST" action="{{ route('admin.database.reports.done', $report) }}">
                                    @csrf
                                    @if ($report->isObjection())
                                        <input type="hidden" name="keep" value="1">
                                        <button class="btn btn-outline x-btn-sm" type="submit">{{ $report->researcher === null ? 'Close: taken out or not found' : ($taken ? 'Close: note read' : 'Close without taking out') }}<span class="x-vh">: {{ $where }}</span></button>
                                    @else
                                        <button class="btn btn-primary x-btn-sm" type="submit">Mark as done<span class="x-vh">: note on {{ $where }}</span></button>
                                    @endif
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
