@php
    $draft = $assembly === null || $assembly->isDraft();
    $canceled = $assembly?->status === \App\Models\Assembly::CANCELED;
    $local = $assembly?->localStart();
    $formats = \App\Models\Assembly::FORMATS;
    $chosenFormat = old('format', $assembly?->format);
@endphp
@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => ($assembly === null ? 'Prepare an assembly' : 'General Assembly').' | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <div>
                @if ($assembly !== null)
                    <span class="x-item-meta">{{ $assembly->statusLabel() }}</span>
                @endif
                <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $assembly === null ? 'Prepare an assembly' : $assembly->title }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.assembly.index') }}">Back to the assemblies</a>
        </div>

        @if ($errors->has('assembly'))
            <div class="x-card" role="alert"><p class="x-small" style="margin:0">{{ $errors->first('assembly') }}</p></div>
        @endif

        @if ($canceled)
            <div class="x-card x-stack" style="gap:.75rem">
                <p style="margin:0">This assembly was canceled. It can no longer be changed.</p>
                <p style="margin:0">Tell the members with an e-mail to all members.</p>
            </div>
        @endif

        @if ($assembly !== null && ! $draft)
            <div class="x-card x-stack" style="gap:1rem">
                @unless ($canceled)
                    <p class="x-small" style="margin:0">The invitation has gone out. To change date, place or agenda, cancel this assembly and invite again.</p>
                @endunless
                <dl class="x-facts x-small">
                    <div><dt>Date</dt><dd>{{ $local->format('j F Y') }}</dd></div>
                    <div><dt>Time</dt><dd>{{ $local->format('H:i') }} ({{ \App\Calendar\CalendarEntry::zoneName($assembly->timezone) }})</dd></div>
                    <div><dt>Format</dt><dd>{{ $assembly->formatLabel() }}</dd></div>
                    @if (filled($assembly->place))
                        <div><dt>Place</dt><dd>{{ $assembly->place }}</dd></div>
                    @endif
                    @if (filled($assembly->video_link))
                        <div><dt>Video link</dt><dd style="overflow-wrap:anywhere">{{ $assembly->video_link }}</dd></div>
                    @endif
                    <div><dt>Agenda</dt><dd><ol style="margin:0;padding-left:1.25rem">@foreach ($assembly->agendaItems() as $item)<li>{{ $item }}</li>@endforeach</ol></dd></div>
                    <div><dt>The agenda names</dt><dd>
                        @foreach (\App\Models\Assembly::TOPIC_BOXES as $column => $label)
                            {{ $label }}: {{ $assembly->{$column} ? 'yes' : 'no' }}<br>
                        @endforeach
                    </dd></div>
                </dl>
            </div>
        @endif

        @if ($draft || ! $canceled)
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ $assembly === null ? route('admin.assembly.store') : route('admin.assembly.update', $assembly) }}">
                @csrf
                @if ($assembly !== null)
                    @method('PUT')
                    <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($assembly, \App\Http\Controllers\Admin\AssemblyAdminController::FORM_COLUMNS) }}">
                @endif
                <x-field name="title" label="Title" :value="old('title', $assembly?->title)" mark="required" />
                @if ($draft)
                    <div class="x-two">
                        <x-field name="date" type="date" label="Date" :value="old('date', $local?->format('Y-m-d'))" mark="required" />
                        <x-field name="time" type="time" label="Time" :value="old('time', $local?->format('H:i') ?? '18:00')" mark="required" />
                    </div>
                    <x-select name="timezone" label="Time zone" :options="DateTimeZone::listIdentifiers()" :value="old('timezone', $assembly?->timezone ?? \App\Models\Assembly::DEFAULT_TIMEZONE)" mark="required" placeholder="Choose a time zone" />
                    <fieldset class="x-fieldset">
                        <legend>Format <span class="x-req" aria-hidden="true">*</span></legend>
                        @foreach ($formats as $value => $text)
                            <label class="x-check" for="f-format-{{ $value }}"><input type="radio" id="f-format-{{ $value }}" name="format" value="{{ $value }}" @checked($chosenFormat === $value) @if ($errors->has('format')) aria-invalid="true" aria-describedby="f-format-err" @endif><span>{{ $text }}</span></label>
                        @endforeach
                        @if ($errors->has('format'))
                            @php \App\Support\FormErrorTargets::mark('f-format-in_person'); @endphp
                            <span class="x-err" id="f-format-err">{{ $errors->first('format') }}</span>
                        @endif
                    </fieldset>
                    <x-field name="place" label="Place" :value="old('place', $assembly?->place)" mark="optional" help="Needed for in-person and hybrid assemblies." />
                    <x-field name="video_link" type="text" label="Video link" :value="old('video_link', $assembly?->video_link)" mark="optional" help="Needed for hybrid and online assemblies. It must start with https://." autocomplete="off" />
                    <x-textarea name="agenda" label="Agenda" :value="old('agenda', $assembly?->agenda)" rows="8" mark="required" help="One item per line. The invitation lists them with numbers." />
                    <fieldset class="x-fieldset">
                        <legend>The agenda names</legend>
                        @foreach (\App\Models\Assembly::TOPIC_BOXES as $column => $label)
                            <input type="hidden" name="{{ $column }}" value="0">
                            <label class="x-check" for="f-{{ $column }}"><input type="checkbox" id="f-{{ $column }}" name="{{ $column }}" value="1" @checked(old($column, $assembly?->{$column}) ? true : false)><span>{{ $label }}</span></label>
                        @endforeach
                        <small class="x-muted">A decision on these is only possible when the invitation names it (statutes § 13 (5)).</small>
                    </fieldset>
                @endif
                <x-textarea name="board_message" label="Words of the board in the invitation" :value="old('board_message', $assembly?->board_message)" rows="6" mark="optional" :help="$draft ? null : 'The invitation has gone out. Changes here do not change it.'" />
                <div class="x-row">
                    <button class="btn btn-primary" type="submit">Save the assembly</button>
                    @if ($assembly !== null && $draft)
                        <button class="btn btn-outline" type="submit" name="do" value="preview">Preview the invitation</button>
                    @endif
                </div>
            </form>
        @endif

        @if ($assembly !== null && $mailing !== null)
            @php
                $time = fn ($at) => $at === null ? 'an unknown time' : $at->copy()->utc()->format('j F Y, H:i').' UTC';
                $of = 'Sent to '.(int) $mailing->sent_count.' of '.(int) $mailing->recipients_count.' '.((int) $mailing->recipients_count === 1 ? 'member' : 'members').' by e-mail';
            @endphp
            <section class="x-card x-stack" style="gap:.5rem" aria-labelledby="invitation-h">
                <h3 class="x-card-h" id="invitation-h" style="margin:0">Invitation</h3>
                @if ($mailing->isActive() && ! $enabled)
                    <p class="x-small" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingSendController::OFF_MESSAGE }}</p>
                @endif
                @if ($mailing->status === \App\Models\MemberMailing::WAITING)
                    <p class="x-small" style="margin:0">Waiting to start. Sending begins within a few minutes.</p>
                @elseif ($mailing->status === \App\Models\MemberMailing::SENDING)
                    <p class="x-small" style="margin:0">Started {{ $time($mailing->started_at) }}. {{ $of }} so far.</p>
                @elseif ($mailing->status === \App\Models\MemberMailing::PAUSED)
                    <p class="x-small" style="margin:0">Paused since {{ $time($mailing->paused_at ?? $mailing->updated_at) }}: {{ $mailing->pauseWords() }}</p>
                    @if ($stuck = $mailing->stuckAt())
                        <p class="x-small" style="margin:0">The mail server has refused the e-mail to <a class="x-link" href="{{ route('admin.members.show', $stuck) }}">{{ $stuck->full_name }}</a> three times, and the one before it as well. It may be blocking all e-mails of the platform: send a test e-mail from the System page. If the test arrives, tick "Send assembly invitations by post, not by e-mail" on this member's page and invite them by letter. Sending then goes on.</p>
                    @endif
                    <p class="x-small" style="margin:0">Started {{ $time($mailing->started_at) }}. {{ $of }} so far.</p>
                @elseif ($mailing->status === \App\Models\MemberMailing::SENT)
                    <p class="x-small" style="margin:0">Started {{ $time($mailing->started_at) }}, finished {{ $time($mailing->finished_at) }}. {{ $of }}.</p>
                @elseif ($mailing->status === \App\Models\MemberMailing::CANCELED)
                    <p class="x-small" style="margin:0">Started {{ $time($mailing->started_at) }}, stopped {{ $time($mailing->finished_at) }}. {{ $of }}.</p>
                @endif
                <p class="x-small" style="margin:0">Invited by letter: {{ (int) $mailing->by_post_count }}.</p>
                @if ($unusableCount > 0)
                    <p class="x-small" style="margin:0">Could not be sent, or was not confirmed by the mail server: {{ $unusableCount }}.</p>
                @endif
                @can('manage-members')
                    <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.members.by-post') }}">Invite in writing</a></p>
                @endcan
                @if ($assembly->invitationLate())
                    <p class="x-small" role="alert" style="margin:0">Some invitations went out fewer than 14 days before the assembly, so it is not properly called (statutes § 13 (4)). Move the date, or cancel the assembly and invite again.</p>
                @endif
                @if ($assembly->invitationStopped())
                    <p class="x-small" role="alert" style="margin:0">Sending the invitation was stopped after {{ (int) $mailing->sent_count }} of {{ (int) $mailing->recipients_count }} members. The others were not invited by e-mail. Cancel this assembly and prepare it again, or ask the board how to invite the others.</p>
                @endif
            </section>
        @endif

        @if ($assembly !== null && ($draft || $mailing !== null))
            <section id="preview" class="x-card x-stack" style="gap:1rem" aria-labelledby="preview-h">
                <h3 class="x-card-h" id="preview-h" style="margin:0">{{ $draft ? 'Preview the invitation' : 'The invitation as sent' }}</h3>
                @if ($draft)
                    <p class="x-small x-muted" style="margin:0">This is the saved version. Save the assembly after a change to see it here.</p>
                @endif
                <p class="x-small" style="margin:0"><strong>Subject:</strong> {{ $inviteSubject }}</p>
                <div class="x-two">
                    <div style="min-width:0">
                        <h4 class="x-small" style="margin:0 0 .5rem"><strong>As HTML</strong></h4>
                        <div style="border:1px solid #d8dbe0;border-radius:.375rem;padding:1rem;overflow-wrap:anywhere">
                            @include('mail._assembly-invitation-body', $invitePartial)
                        </div>
                    </div>
                    <div style="min-width:0">
                        <h4 class="x-small" style="margin:0 0 .5rem"><strong>As plain text</strong></h4>
                        {{-- $invitationPlain is a string and is escaped here. It is never the HtmlString of the mail. --}}
                        <pre class="x-pre">{{ $invitationPlain }}</pre>
                    </div>
                </div>
            </section>
        @endif

        @if ($assembly !== null && $draft)
            <div class="x-row"><a class="btn btn-primary" href="{{ route('admin.assembly.invite', $assembly) }}">Send the invitation</a></div>
        @endif

        @if ($assembly !== null && $draft)
            <form method="POST" action="{{ route('admin.assembly.destroy', $assembly) }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-outline" type="submit">Delete the draft</button>
            </form>
        @endif

        @if ($assembly?->status === \App\Models\Assembly::INVITED)
            <div class="x-card x-stack" style="gap:.75rem">
                <h3 class="x-card-h" style="margin:0">The assembly day</h3>
                <p class="x-small" style="margin:0">The assembly can be started on its day: {{ $assembly->dateText() }}.</p>
                <form method="POST" action="{{ route('admin.assembly.open', $assembly) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Start the assembly</button>
                </form>
            </div>
            <div class="x-row"><a class="btn btn-outline" href="{{ route('admin.assembly.cancel', $assembly) }}">Cancel the assembly</a></div>
        @endif

        @if ($assembly?->status === \App\Models\Assembly::OPEN)
            <div class="x-card x-stack" style="gap:.75rem">
                <h3 class="x-card-h" style="margin:0">The assembly is in session</h3>
                <p class="x-row" style="margin:0"><a class="x-link" href="{{ route('admin.assembly.attendance', $assembly) }}">Attendance</a></p>
                <form method="POST" action="{{ route('admin.assembly.end', $assembly) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">End the assembly</button>
                </form>
            </div>
        @endif

        @if ($assembly?->status === \App\Models\Assembly::ENDED)
            <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.assembly.attendance', $assembly) }}">Attendance</a></p>
        @endif

        @if (in_array($assembly?->status, [\App\Models\Assembly::OPEN, \App\Models\Assembly::ENDED], true))
            <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.assembly.result-sheet', $assembly) }}">Result sheet</a></p>
        @endif

        @if (in_array($assembly?->status, [\App\Models\Assembly::INVITED, \App\Models\Assembly::OPEN, \App\Models\Assembly::ENDED], true))
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.assembly.record-names', $assembly) }}" id="record-names" aria-labelledby="names-h">
                @csrf
                @method('PUT')
                <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($assembly, \App\Http\Controllers\Admin\AssemblyRecordController::NAME_COLUMNS) }}">
                <h3 class="x-card-h" id="names-h" style="margin:0">For the minutes</h3>
                <x-field name="chair_name" label="Chair of the assembly" :value="old('chair_name', $assembly->chair_name)" mark="optional" maxlength="150" />
                <x-field name="minute_taker_name" label="Minute taker" :value="old('minute_taker_name', $assembly->minute_taker_name)" mark="optional" maxlength="150" />
                <div class="x-row"><button class="btn btn-outline" type="submit">Save the names</button></div>
            </form>
        @endif

        @if ($assembly?->status === \App\Models\Assembly::ENDED)
            @php($hasMinutes = filled($assembly->minutes_path))
            <section class="x-card x-stack" style="gap:1rem" id="minutes" aria-labelledby="minutes-h">
                <h3 class="x-card-h" id="minutes-h" style="margin:0">Signed minutes</h3>
                @if ($errors->has('minutes'))
                    <p class="x-small" role="alert" style="margin:0">{{ $errors->first('minutes') }}</p>
                @endif
                @if (! $hasMinutes)
                    <p class="x-small" style="margin:0">Not uploaded yet.</p>
                @elseif (! \App\Assembly\SignedMinutes::exists($assembly->minutes_path, $assembly->id))
                    <p class="x-small" role="alert" style="margin:0">{{ \App\Assembly\SignedMinutes::MISSING }}</p>
                @else
                    <p class="x-small" style="margin:0">Uploaded on {{ $assembly->minutes_uploaded_at?->setTimezone($local->getTimezone())->format('j F Y') }}. <a class="x-link" href="{{ route('members.assemblies.minutes', $assembly->id) }}">Download the signed minutes</a></p>
                @endif
                <form class="x-stack" style="gap:1rem" method="POST" enctype="multipart/form-data" action="{{ route('admin.assembly.minutes', $assembly) }}">
                    @csrf
                    <label class="x-field" for="f-minutes"><span>Signed minutes (PDF)</span><input class="x-input" id="f-minutes" name="minutes" type="file" accept=".pdf,application/pdf" required></label>
                    <small class="x-muted">PDF only, up to 10 MB. Signed by the chair and the minute taker (statutes § 15 (6)). Members can download it from the assembly page.</small>
                    <div class="x-row"><button class="btn btn-primary" type="submit">{{ $hasMinutes ? 'Replace the signed minutes' : 'Upload the signed minutes' }}</button></div>
                </form>
            </section>
        @endif

        @if ($assembly !== null && in_array($assembly->status, [\App\Models\Assembly::INVITED, \App\Models\Assembly::OPEN, \App\Models\Assembly::ENDED], true))
            @include('admin.assembly._votes')
        @endif
    </div>
@endsection
