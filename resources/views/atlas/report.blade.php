@extends('layouts.site', ['nav' => 'atlas', 'title' => 'Report a problem in the atlas'])

@php use App\Models\PublicationReport; @endphp

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part">
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li><li aria-current="page">Report a problem</li></ol></nav>
            <h1>Report a problem</h1>
        </div>
        @if ($sent !== null)
            <div class="x-card" role="status">
                @if ($sent === 'objection')
                    <p>Thank you. The Database Lead reads your note and takes the name out.</p>
                    <p class="x-small">If the name is still there after a month, write to <a href="mailto:board@esportsresearch.net">board@esportsresearch.net</a>.</p>
                @else
                    <p>Thank you. The Database Lead reads your note.</p>
                @endif
                <p><a href="{{ route('atlas') }}">Back to the atlas</a></p>
            </div>
        @else
            @if ($errors->has('notice'))
                <div class="x-notice" style="padding:0" role="alert"><x-icon name="x" /><div>{{ $errors->first('notice') }}</div></div>
            @endif
            <form method="POST" action="{{ route('atlas.report.send') }}" class="x-form x-atlas-report" novalidate>
                @csrf
                @if ($person)
                    <p>About: <strong>{{ $person->name }}</strong>@if (filled($person->institution)), {{ $person->institution }}@endif</p>
                    <input type="hidden" name="report_person" value="{{ $person->slug }}">
                @elseif ($work)
                    <p>About: <strong>{{ $work->title }}</strong></p>
                    <input type="hidden" name="report_work" value="{{ $work->slug }}">
                @endif
                <fieldset class="x-fieldset">
                    <legend>What is it about? <span class="x-req" aria-hidden="true">*</span></legend>
                    @foreach (PublicationReport::CHOICES as $key => $choice)
                        <label class="x-check" for="f-report_about-{{ $key }}">
                            <input type="radio" id="f-report_about-{{ $key }}" name="report_about" value="{{ $key }}" @checked($typed['about'] === $key) @if ($key === PublicationReport::OBJECTION) aria-describedby="objection-means" @endif @error('report_about') aria-invalid="true" @enderror>
                            <span>{{ $choice }}</span>
                        </label>
                    @endforeach
                    <x-field-error name="report_about" id="f-report_about" target="f-report_about-wrong" />
                </fieldset>
                <div class="x-card x-small" id="objection-means">
                    <h2 class="x-card-h">If you do not want to be listed</h2>
                    <ul>
                        <li>Your name disappears for good from "Who studies it?", from the lists, from the drawing of the co-authors, and your own page is gone. A later import does not bring it back.</li>
                        <li>Your works stay in the Database, with your name in the citation, as in a library catalog.</li>
                        <li>Your name stays in a closed list that only the database team and the import read. Without it, the next import would bring you back.</li>
                        <li>You do not have to give a reason.</li>
                    </ul>
                </div>
                <x-textarea name="report_note" label="What is wrong?" rows="4" :value="$typed['note']" maxlength="{{ $max }}" placeholder="For example a wrong year, a broken link, a missing author."
                    help="{{ $person ? 'Not needed if you do not want to be listed.' : 'If you do not want to be listed, write the name as it stands in the atlas.' }}" />
                <p class="x-small x-muted">Nothing about you as the sender is stored, so there is no answer. If you want one, write to <a href="mailto:board@esportsresearch.net">board@esportsresearch.net</a>.</p>
                {{-- For spam robots only: people never see or fill this field. --}}
                <div class="x-hp" aria-hidden="true">
                    <label for="f-website">Leave this empty</label>
                    <input id="f-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                </div>
                <div><button class="btn btn-primary" type="submit">Send the note</button></div>
            </form>
        @endif
    </div>
@endsection
