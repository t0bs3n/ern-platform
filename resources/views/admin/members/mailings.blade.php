@extends('admin.layout', ['tab' => 'members', 'pageTitle' => 'E-mails to all members | Admin area'])

@section('panel')
    <div style="min-width:0">
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">E-mails to all members</h2>
            <div class="x-row">
                <a class="x-link" href="{{ route('admin.members.index') }}">Back to the member list</a>
                <a class="btn btn-primary x-btn-sm" href="{{ route('admin.members.mailings.create') }}">Write an e-mail to all members</a>
            </div>
        </div>
        @if ($mailings->isEmpty())
            <div class="x-empty">No e-mail to all members yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable">
                    <thead><tr><th>Subject</th><th>Status</th><th>Started</th><th>Sent</th><th>By</th></tr></thead>
                    <tbody>
                        @foreach ($mailings as $mailing)
                            @php
                                $by = $mailing->isDraft() ? $mailing->creator : ($mailing->sender ?? $mailing->creator);
                            @endphp
                            <tr>
                                <td><a class="x-link" href="{{ route('admin.members.mailings.edit', $mailing) }}">{{ $mailing->subject }}</a></td>
                                <td>{{ $mailing->statusLabel() }}</td>
                                <td>{{ $mailing->started_at ? $mailing->started_at->utc()->format('j F Y, H:i').' UTC' : 'Not started' }}</td>
                                <td>{{ $mailing->recipients_count !== null ? 'sent to '.$mailing->sent_count.' of '.$mailing->recipients_count : 'Not sent' }}</td>
                                <td>{{ $by !== null && filled($by->full_name) ? $by->full_name : 'A member who has since left' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $mailings->links() }}
        @endif
    </div>
@endsection
