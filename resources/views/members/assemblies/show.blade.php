@extends('layouts.site', ['nav' => 'members', 'title' => $assembly->title])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('members') }}">Member area</a></li><li><a href="{{ route('members.assemblies') }}">General Assemblies</a></li><li aria-current="page">{{ $assembly->dateText() }}</li></ol></nav>
                <h1>{{ $assembly->title }}</h1>
                <p><span class="x-tag @if ($assembly->status === \App\Models\Assembly::ENDED) x-grey @endif">{{ $assembly->memberStatusLabel() }}</span></p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if ($assembly->isOpen())
            <div class="x-row">
                <a class="btn btn-outline x-btn-sm" href="{{ route('members.assemblies.show', $assembly->id) }}">Reload</a>
            </div>
            <div class="x-card" role="status" hidden data-assembly-notice><p class="x-small" style="margin:0">Something changed. Reload the page.</p></div>
            <span hidden data-assembly-state="{{ route('members.assemblies.state', $assembly->id) }}" data-state="{{ $state }}"></span>
        @endif

        <div class="x-card">
            <dl class="x-facts">
                @php
                    $facts = ['Date' => $assembly->dateText(), 'Time' => $assembly->timeText(), 'Format' => $assembly->formatLabel()];
                    if ($assembly->format !== \App\Models\Assembly::ONLINE && filled($assembly->place)) {
                        $facts['Place'] = $assembly->place;
                    }
                @endphp
                @foreach ($facts as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
                @if ($assembly->format !== \App\Models\Assembly::IN_PERSON && str_starts_with((string) $assembly->video_link, 'https://'))
                    <div><dt>Video link</dt><dd><a class="x-link" href="{{ $assembly->video_link }}" rel="noopener noreferrer">{{ $assembly->video_link }}</a></dd></div>
                @endif
            </dl>
        </div>

        @if ($assembly->agendaItems() !== [])
            <div>
                <h2 class="x-h2">Agenda</h2>
                <ol>
                    @foreach ($assembly->agendaItems() as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ol>
            </div>
        @endif

        @if ($assembly->isOpen())
            <div class="x-card x-stack" style="gap:.75rem" id="attendance">
                <h2 class="x-card-h" style="margin:0">Attendance</h2>
                @if ($errors->has('attendance'))
                    <p class="x-small" role="alert" style="margin:0">{{ $errors->first('attendance') }}</p>
                @elseif (session('status'))
                    <p class="x-small" role="status" style="margin:0">{{ session('status') }}</p>
                @endif
                @if ($mine !== null && $mine->left_at === null)
                    <p style="margin:0">You are on the attendance list.</p>
                    <form method="POST" action="{{ route('members.assemblies.leave', $assembly->id) }}">
                        @csrf
                        <button class="btn btn-outline" type="submit">I am leaving the assembly</button>
                    </form>
                @elseif ($me->membership_end_requested_at !== null)
                    <p style="margin:0">{{ \App\Assembly\Attendance::LEFT_ERN }}</p>
                @else
                    @if ($mine !== null)
                        <p style="margin:0">You left the assembly. Press "I am present" when you are back.</p>
                    @endif
                    <form method="POST" action="{{ route('members.assemblies.present', $assembly->id) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">I am present</button>
                    </form>
                @endif
            </div>
        @endif

        @if ($assembly->status !== \App\Models\Assembly::ENDED)
            <div class="x-card">
                <h2 class="x-card-h">Your membership</h2>
                <p style="margin:0">
                    @if ($me->membership_end_requested_at !== null)
                        You left ERN on {{ $me->membership_end_requested_at->copy()->setTimezone($assembly->timezone ?: 'Europe/Berlin')->format('j F Y') }}. You do not vote at the assembly.
                    @elseif ($me->membership_kind === \App\Members\MembershipKind::Ordinary)
                        Your membership: Ordinary member, you may vote.
                    @elseif ($me->membership_kind === \App\Members\MembershipKind::Extraordinary)
                        Extraordinary member: you may attend and speak. Only ordinary members vote (statutes § 15).
                    @else
                        Your kind of membership is not set yet. Write to board@esportsresearch.net before the assembly.
                    @endif
                </p>
            </div>
        @endif
    </div>
@endsection
