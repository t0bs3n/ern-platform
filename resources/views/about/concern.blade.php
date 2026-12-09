@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'involved', 'title' => 'Report a Concern', 'description' => 'Report a concern to the ERN Ombudsperson, also anonymously.'])

@php
    $events = (array) config('ern.concern.events');
    $types = (array) config('ern.concern.types');
@endphp

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>ERN Concern Submission Form</h1>
                <p>Anonymous, and read by the ERN Ombudsperson.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        @if ($sent)
            <div class="x-stack" style="max-width:48rem">
                <div class="x-card" role="status">
                    <div class="x-success">
                        <x-icon name="check" />
                        <div>
                            <h2 class="x-card-h">Thank You</h2>
                            <p style="margin:0">Your concern has been submitted successfully. The ERN Ombudsperson will review your submission and take appropriate action as needed.</p>
                        </div>
                    </div>
                </div>
            </div>
        @else
            <div class="x-cols x-side-first">
                <div class="x-stack">
                    <div class="x-prose" style="font-size:1rem">
                        <p>Thank you for taking the time to share your experience with us. We understand that reporting concerns can be difficult, and we want to assure you that your feedback will be treated with care and confidentiality.</p>
                        <p>This form is completely anonymous and is designed to help us ensure a safe, respectful, and inclusive environment for all participants at our events. However, in some cases, particularly if a concern involves serious misconduct, threats to safety, or potential legal violations, information you provide may be shared with the ERN executive committee or appropriate authorities. Any such action will be handled responsibly, and identifying details will only be shared if necessary and in accordance with GDPR regulations.</p>
                        <p>The Esports Research Network (ERN), represented by its Chairperson, acts as the data controller for this form. While the form is designed to collect no personal data, should any personal information be provided voluntarily, ERN will ensure it is processed in compliance with GDPR.</p>
                        <p>This anonymous form is monitored by the ERN Ombudsperson.</p>
                    </div>
                    @if (! $ready)
                        <div class="x-card" role="status">
                            <h2 class="x-card-h">The form cannot send reports at the moment</h2>
                            <p style="margin:0">Please try again later, or write to {{ config('ern.concern.fallback_address') }}.</p>
                        </div>
                    @else
                        <form class="x-card x-form" method="POST" action="{{ route('concern.send') }}" novalidate>
                            @csrf
                            <p class="x-small x-muted" style="margin:0">Fields marked with <span class="x-req">*</span> are required.</p>

                            <fieldset class="x-fieldset">
                                <legend>Please select which ERN event or platform your concern relates to <span class="x-req" aria-hidden="true">*</span></legend>
                                @foreach ($events as $i => $event)
                                    <label class="x-check" for="{{ $i === 0 ? 'f-concern_events' : 'f-concern_events-'.$i }}">
                                        <input type="checkbox" id="{{ $i === 0 ? 'f-concern_events' : 'f-concern_events-'.$i }}" name="concern_events[]" value="{{ $event }}" @checked(in_array($event, $typed['events'], true)) @error('concern_events') aria-invalid="true" aria-describedby="f-concern_events-err" @enderror>
                                        <span>{{ $event }}</span>
                                    </label>
                                @endforeach
                                <x-field-error name="concern_events" id="f-concern_events" />
                            </fieldset>
                            <x-field name="concern_event_other" label="If you selected other, which ERN event?" :value="$typed['event_other']" autocomplete="off" />

                            <fieldset class="x-fieldset">
                                <legend>What type of concern would you like to share with us? <span class="x-req" aria-hidden="true">*</span></legend>
                                @foreach ($types as $i => $type)
                                    <label class="x-check" for="{{ $i === 0 ? 'f-concern_type' : 'f-concern_type-'.$i }}">
                                        <input type="radio" id="{{ $i === 0 ? 'f-concern_type' : 'f-concern_type-'.$i }}" name="concern_type" value="{{ $type }}" @checked($typed['type'] === $type) @error('concern_type') aria-invalid="true" aria-describedby="f-concern_type-err" @enderror>
                                        <span>{{ $type }}</span>
                                    </label>
                                @endforeach
                                <x-field-error name="concern_type" id="f-concern_type" />
                            </fieldset>
                            <x-field name="concern_type_other" label="If you selected other, please elaborate" :value="$typed['type_other']" autocomplete="off" />

                            <x-textarea name="concern_description" label="Could you please provide a detailed description of your concern or experience?" mark="required" rows="6" :value="$typed['description']" help="We encourage you to share any relevant information that could help us understand the situation. Details such as the time, location, people involved (if you feel comfortable sharing), or specific incidents are very helpful in order to be able to make informed decisions." />
                            <x-textarea name="concern_more" label="Is there anything else you would like us to know or take into account?" rows="4" :value="$typed['more']" help="Feel free to include any additional context, background, or thoughts that you believe are important." />

                            <fieldset class="x-fieldset">
                                <legend>Name (not required)</legend>
                                <div class="x-two">
                                    <label class="x-field" for="f-concern_first">
                                        <input class="x-input" id="f-concern_first" name="concern_first" type="text" value="{{ $typed['first'] }}" autocomplete="off" @error('concern_first') aria-invalid="true" aria-describedby="f-concern_first-err" @enderror>
                                        <small>First</small>
                                        <x-field-error name="concern_first" id="f-concern_first" />
                                    </label>
                                    <label class="x-field" for="f-concern_last">
                                        <input class="x-input" id="f-concern_last" name="concern_last" type="text" value="{{ $typed['last'] }}" autocomplete="off" @error('concern_last') aria-invalid="true" aria-describedby="f-concern_last-err" @enderror>
                                        <small>Last</small>
                                        <x-field-error name="concern_last" id="f-concern_last" />
                                    </label>
                                </div>
                            </fieldset>
                            <x-field name="concern_email" label="Email (not required)" type="email" :value="$typed['email']" autocomplete="off" />

                            {{-- For spam robots only: people never see or fill this field. --}}
                            <div class="x-hp" aria-hidden="true">
                                <label for="f-concern_trap_hp">Leave this empty</label>
                                <input id="f-concern_trap_hp" name="concern_trap_hp" type="text" value="" tabindex="-1" autocomplete="off">
                            </div>

                            <div><button class="btn btn-primary" type="submit">Submit</button></div>
                        </form>
                    @endif
                </div>
                <aside class="x-card">
                    <h2 class="x-card-h">Good to know</h2>
                    <ul class="x-plain">
                        <li>You do not have to give your name or e-mail address.</li>
                        <li>Reports may be made during or after an event.</li>
                        <li>The rules that apply are in the <a href="{{ route('conduct') }}" class="x-u">Code of Conduct</a>.</li>
                    </ul>
                </aside>
            </div>
        @endif
    </div>
@endsection
