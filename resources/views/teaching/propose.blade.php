@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'teaching', 'title' => 'Propose a lecture', 'description' => 'Propose a lecture for the ERN autumn series. Open to ERN members and to speakers from outside the network.'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('teaching.index') }}">Teaching library</a></li><li aria-current="page">Propose a lecture</li></ol></nav>
                <h1>Propose a lecture</h1>
                <p>For the autumn series. Open to ERN members and to speakers from outside the network.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-cols">
            <div class="x-stack">
                @if ($proposed)
                    <div class="x-card">
                        <div class="x-success">
                            <x-icon name="check" />
                            <div>
                                <h2 class="x-card-h">Thank you, your proposal is with the lecture team</h2>
                                <p style="margin-bottom:.25rem"><strong>{{ $proposed }}</strong></p>
                                <p class="x-small x-muted" style="margin:0" role="status">Status: Proposed. You hear from us by e-mail after the review.</p>
                            </div>
                        </div>
                    </div>
                @else
                    <form class="x-card x-form" method="POST" action="{{ route('teaching.propose.store') }}" novalidate>
                        @csrf
                        <p class="x-small x-muted" style="margin:0">Fields marked with <span class="x-req">*</span> are required.</p>

                        <h2 class="x-formhead">1. The lecture</h2>
                        <x-field name="title" label="Topic or working title" mark="required" :value="old('title')" maxlength="{{ $limits['title'] }}" />
                        <x-textarea name="description" label="Short description" mark="required" rows="3" :value="old('description')" help="What is the lecture about, and why does it matter for students?" maxlength="{{ $limits['description'] }}" />
                        <div class="x-two">
                            <x-select name="level" label="Intended students" mark="required" :options="\App\Models\LectureProposal::LEVELS" :value="old('level')" />
                            <x-select name="format" label="Format and length" mark="required" :options="\App\Models\LectureProposal::FORMATS" :value="old('format')" />
                        </div>
                        <x-textarea name="outcomes" label="What should students be able to do afterwards?" rows="2" :value="old('outcomes')" help="Two or three learning outcomes. Rough notes are fine." maxlength="{{ $limits['outcomes'] }}" />

                        <h2 class="x-formhead">2. You</h2>
                        @if ($member)
                            <p class="x-small" style="margin:0">We use the name and e-mail address of your account.</p>
                            <p style="margin:0"><strong>{{ $member->full_name }}</strong><br>{{ $member->email }}</p>
                        @else
                            <div class="x-two">
                                <x-field name="name" label="Name" mark="required" :value="old('name')" autocomplete="name" maxlength="{{ $limits['name'] }}" />
                                <x-field name="email" label="E-mail address" mark="required" type="email" :value="old('email')" placeholder="you@university.edu" autocomplete="email" maxlength="{{ $limits['email'] }}" />
                            </div>
                        @endif
                        <x-textarea name="expertise" label="Your expertise on the topic" rows="2" :value="old('expertise')" maxlength="{{ $limits['expertise'] }}" />
                        <div class="x-two">
                            <x-field name="availability" label="Availability in autumn" :value="old('availability')" placeholder="For example: October, not on 20 October" maxlength="{{ $limits['availability'] }}" />
                            <x-field name="timezone_note" label="Your time zone" :value="old('timezone_note')" placeholder="For example: Eastern Time" maxlength="{{ $limits['timezone_note'] }}" />
                        </div>

                        <h2 class="x-formhead">3. Materials and support</h2>
                        <x-textarea name="materials_offer" label="Materials you can contribute" rows="2" :value="old('materials_offer')" help="For example slides, a reading list, a case or an exercise." maxlength="{{ $limits['materials_offer'] }}" />
                        <x-textarea name="support_wish" label="Support you would like from ERN" rows="2" :value="old('support_wish')" maxlength="{{ $limits['support_wish'] }}" />

                        {{-- For spam robots only: people never see or fill this field. --}}
                        <div class="x-hp" aria-hidden="true">
                            <label for="f-website">Leave this field empty</label>
                            <input id="f-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                        </div>

                        <p class="x-small x-muted" style="margin:0">We use your details only for this proposal. See the <a href="{{ route('privacy') }}">privacy policy</a>.</p>
                        <div><button class="btn btn-primary" type="submit">Send the proposal</button></div>
                    </form>
                @endif
            </div>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    @if ($series)
                        <h2 class="x-card-h">The call for autumn {{ $series->year }}</h2>
                        <dl class="x-facts x-small">
                            @if ($series->call_closes_on)
                                <div style="grid-template-columns:7rem minmax(0,1fr)"><dt>Proposals</dt><dd>Until {{ $series->call_closes_on->format('j F Y') }}</dd></div>
                            @endif
                            @if (filled($series->selection_period))
                                <div style="grid-template-columns:7rem minmax(0,1fr)"><dt>Selection</dt><dd>{{ $series->selection_period }}</dd></div>
                            @endif
                            @if ($series->answer_by)
                                <div style="grid-template-columns:7rem minmax(0,1fr)"><dt>Your answer</dt><dd>By {{ $series->answer_by->format('j F Y') }}, with feedback either way</dd></div>
                            @endif
                            @if ($lecturesText)
                                <div style="grid-template-columns:7rem minmax(0,1fr)"><dt>Lectures</dt><dd>{{ $lecturesText }}</dd></div>
                            @endif
                        </dl>
                    @else
                        <h2 class="x-card-h">The call for the autumn series</h2>
                        <p class="x-small" style="margin:0">The dates of the next call follow.</p>
                    @endif
                </div>
                <div class="x-card">
                    <h2 class="x-card-h">What happens next</h2>
                    <ol class="x-steps">
                        <li>You receive a confirmation by e-mail, with a link to “My lectures”.</li>
                        <li>The lecture team reviews all proposals together.</li>
                        <li>You get an answer by e-mail, with feedback either way.</li>
                        <li>If selected, we agree a date with you.</li>
                        <li>ERN helps you turn the lecture into a teaching unit.</li>
                    </ol>
                </div>
                <div class="x-card">
                    <h2 class="x-card-h">You do not need a finished package</h2>
                    <p class="x-small x-muted" style="margin:0">A topic and a short description are enough. Slides, questions and activities are built together after the selection. Nothing is published without a review.</p>
                </div>
            </aside>
        </div>
    </div>
@endsection
