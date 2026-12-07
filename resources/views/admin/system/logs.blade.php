@php
    $titles = ['members' => 'Members', 'database' => 'Database', 'content' => 'Content', 'sign-ins' => 'Sign-ins'];
@endphp
@extends('admin.layout', ['tab' => 'system', 'pageTitle' => 'Logs | System | Admin area'])

@section('panel')
    @include('admin.system._nav', ['part' => 'logs'])
    <div>
        <h2 class="x-h2">Logs</h2>
        <p class="x-small x-muted">Who did what, newest first. Lines are deleted after 2 years, sign-ins of team accounts after 90 days.</p>
        <nav class="x-chips" aria-label="Logs" style="margin-bottom:1rem">
            @foreach ($titles as $key => $title)
                <a class="x-chip" href="{{ route('admin.system.logs.show', $key) }}"{!! $key === $log ? ' aria-current="page"' : '' !!}>{{ $title }}</a>
            @endforeach
        </nav>
        @if ($lines->isEmpty())
            <div class="x-empty">No lines yet.</div>
        @else
            <ul class="x-list">
                @foreach ($lines as $line)
                    @php
                        $who = $log === 'sign-ins' ? ['id' => $line->member_id, 'user' => $line->member] : ['id' => $line->actor_id, 'user' => $line->actor];
                        $parts = preg_split('/(\{member\}|\{entry\})/', \App\Admin\LogLines::describe($log, $line), -1, PREG_SPLIT_DELIM_CAPTURE);
                        $detail = \App\Admin\LogLines::detail($line);
                    @endphp
                    <li class="x-item x-slim">
                        <div class="x-item-main">
                            <span class="x-item-meta">{{ $line->created_at->utc()->format('j F Y, H:i') }} UTC</span>
                            <span class="x-item-title" style="font-size:.9375rem">@include('admin.system._person', $who)</span>
                            <span class="x-item-by">
                                @foreach ($parts as $part)
                                    @if ($part === '{member}')
                                        @include('admin.system._person', ['id' => $line->member_id, 'user' => $line->member])
                                    @elseif ($part === '{entry}')
                                        @if ($line->publication !== null)
                                            <a class="x-link" href="{{ route('admin.database.edit', $line->publication->id) }}">entry {{ $line->publication->id }}</a>
                                        @elseif ($line->publication_id !== null)
                                            entry {{ $line->publication_id }}
                                        @else
                                            an entry
                                        @endif
                                    @else
                                        {{ $part }}
                                    @endif
                                @endforeach
                                @if ($detail !== null)
                                    <span class="x-muted">{{ $detail }}</span>
                                @endif
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($lines->hasPages())
                <nav class="news-pagination" aria-label="Log pages">
                    @if (! $lines->onFirstPage())<a class="page-numbers" href="{{ $lines->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $lines->currentPage() }}</span>
                    @if ($lines->hasMorePages())<a class="page-numbers" href="{{ $lines->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
    </div>
@endsection
