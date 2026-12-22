@extends('admin.layout', ['tab' => 'members', 'formerr' => 'sent', 'pageTitle' => 'Send to all members | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:56rem">
        <h2 class="x-card-h" style="margin:0">Send to all members</h2>
        <dl class="x-facts x-small">
            <div><dt>Subject</dt><dd>{{ $mailing->subject }}</dd></div>
        </dl>
        <div style="border:1px solid #d8dbe0;border-radius:.375rem;padding:1rem;overflow-wrap:anywhere">
            @include('mail._member-mailing-body', ['html' => $html])
        </div>
        @if (! $enabled)
            <p class="x-small" role="alert" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingSendController::OFF_MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.members.mailings.edit', $mailing) }}">Back to the e-mail</a>
        @elseif ($recipientCount === 0)
            <p class="x-small" role="alert" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingSendController::NO_MEMBERS_MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.members.mailings.edit', $mailing) }}">Back to the e-mail</a>
        @else
            <form method="POST" action="{{ route('admin.members.mailings.send.store', $mailing) }}">
                @csrf
                <input type="hidden" name="seen" value="{{ $seen }}">
                <p class="x-small">Send this e-mail to {{ $recipientCount }} {{ $recipientCount === 1 ? 'member' : 'members' }} now? It goes out in small batches over the next minutes and cannot be called back.</p>
                <div class="x-row">
                    <button class="btn btn-primary" type="submit">Send to all members</button>
                    <a class="x-link" href="{{ route('admin.members.mailings.edit', $mailing) }}">Back to the e-mail</a>
                </div>
            </form>
        @endif
    </div>
@endsection
