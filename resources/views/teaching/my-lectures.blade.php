@extends('layouts.site', ['nav' => 'teaching', 'title' => 'My lectures', 'formerr' => 'sent', 'description' => 'Your lecture proposals, the feedback of the lecture team and your teaching materials.'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('teaching.index') }}">Teaching library</a></li><li aria-current="page">My lectures</li></ol></nav>
                <h1>My lectures</h1>
                <p>Your proposals, the feedback of the lecture team and your teaching materials.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        @if (session('status'))
            <div class="x-card" role="status" style="margin-bottom:1.5rem" data-follow-jump><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif
        @if ($proposals->isEmpty())
            <div class="x-stack" style="max-width:38rem">
                <p>This page opens from the link in your confirmation e-mail, or from the member area.</p>
                @if ($viewer === 'guest')
                    @include('teaching.partials.resend-form')
                @endif
                <div><a href="{{ route('teaching.propose') }}" class="btn btn-primary">Propose a lecture</a></div>
            </div>
        @else
            <div class="x-cols">
                <div class="x-stack" style="gap:1.5rem">
                    @if ($viewer === 'link')
                        <p class="x-small" style="margin:0"><strong>Anyone with this link can see and change this proposal. Do not forward it.</strong></p>
                    @endif
                    @foreach ($proposals as $proposal)
                        @include('teaching.partials.proposal-card', ['proposal' => $proposal])
                    @endforeach
                </div>
                <aside class="x-stack" style="gap:1rem">
                    <div class="x-card">
                        <h3>Questions?</h3>
                        <p class="x-small" style="margin:0">Write to the lecture team at <strong>{{ $team }}</strong>.</p>
                    </div>
                </aside>
            </div>
        @endif
    </div>
@endsection
