@php
    $draft = $mailing === null || $mailing->isDraft();
    $count = $recipientCount.' approved '.($recipientCount === 1 ? 'member' : 'members');
@endphp
@extends('admin.layout', ['tab' => 'members', 'pageTitle' => ($mailing === null ? 'Write an e-mail to all members' : 'E-mail to all members').' | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:56rem">
        <div class="x-row x-between">
            <div>
                @if ($mailing !== null)
                    <span class="x-item-meta">{{ $mailing->statusLabel() }}</span>
                @endif
                <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $mailing === null ? 'Write an e-mail to all members' : $mailing->subject }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.members.mailings.index') }}">Back to the e-mails</a>
        </div>

        @if ($errors->has('mailing'))
            <div class="x-card" role="alert"><p class="x-small" style="margin:0">{{ $errors->first('mailing') }}</p></div>
        @endif

        @if (! $draft)
            <div class="x-card"><p class="x-small" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingController::LOCKED_MESSAGE }}</p></div>
        @else
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ $mailing === null ? route('admin.members.mailings.store') : route('admin.members.mailings.update', $mailing) }}">
                @csrf
                @if ($mailing !== null)
                    @method('PUT')
                @endif
                <x-field name="subject" label="Subject" :value="old('subject', $mailing?->subject)" mark="required" />
                <x-textarea name="body" label="Message" :value="old('body', $mailing?->body)" rows="14" mark="required" help="Plain text. Lines starting with - become a list. Links are written as https://..." />
                <p class="x-small" style="margin:0">This goes to {{ $count }}, one e-mail each. Nobody sees another member's address.</p>
                <div class="x-row">
                    <button class="btn btn-primary" type="submit" name="do" value="save">Save the draft</button>
                    <button class="btn btn-outline" type="submit" name="do" value="preview">Preview</button>
                </div>
            </form>
        @endif

        @if ($mailing !== null)
            <section id="preview" class="x-card x-stack" style="gap:1rem" aria-labelledby="preview-h">
                <h3 class="x-card-h" id="preview-h" style="margin:0">Preview</h3>
                @if ($draft)
                    <p class="x-small x-muted" style="margin:0">This is the saved version. Save the draft after a change to see it here.</p>
                @endif
                <div class="x-two">
                    <div style="min-width:0">
                        <h4 class="x-small" style="margin:0 0 .5rem"><strong>As HTML</strong></h4>
                        <div style="border:1px solid #d8dbe0;border-radius:.375rem;padding:1rem;overflow-wrap:anywhere">
                            @include('mail._member-mailing-body', ['html' => $html])
                        </div>
                    </div>
                    <div style="min-width:0">
                        <h4 class="x-small" style="margin:0 0 .5rem"><strong>As plain text</strong></h4>
                        {{-- $plainText is a string and is escaped here. It is never the HtmlString of the mail. --}}
                        <pre class="x-pre">{{ $plainText }}</pre>
                    </div>
                </div>
            </section>

            @if ($draft)
                <form class="x-card x-stack" style="gap:.75rem" method="POST" action="{{ route('admin.members.mailings.test', $mailing) }}">
                    @csrf
                    <p class="x-small" style="margin:0">The test goes to your own address, with [Test] before the subject.</p>
                    <div class="x-row"><button class="btn btn-outline" type="submit">Send a test to me</button></div>
                </form>

                <form method="POST" action="{{ route('admin.members.mailings.destroy', $mailing) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline" type="submit">Delete the draft</button>
                </form>
            @endif
        @endif
    </div>
@endsection
