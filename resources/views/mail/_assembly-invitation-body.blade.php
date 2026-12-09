{{-- The HTML part of the invitation to a General Assembly (R8-08). Used by the e-mail and by the admin preview, so the preview is exactly the e-mail. The values come from App\Mail\AssemblyInvitation::partialData(); $board is the converted Markdown of the board's words (raw HTML is already escaped) or null. Everything is printed with {{ }}. --}}
<div style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>The board of the Esports Research Network invites you to this General Assembly.</p>
    <p><strong>When:</strong> {{ $when }}</p>
    <p>
        <strong>Where:</strong>
        @if ($place !== null)In person at {{ $place }}@endif
        @if ($place !== null && $videoLink !== null)<br>@endif
        @if ($videoLink !== null)Online: <a href="{{ $videoLink }}">{{ $videoLink }}</a>@endif
    </p>
    <p><strong>Agenda</strong></p>
    <ol>
        @foreach ($agenda as $item)
            <li>{{ $item }}</li>
        @endforeach
    </ol>
    @if ($topics !== null)
        <p>The agenda includes {{ $topics }} (statutes § 13 (5)).</p>
    @endif
    @if ($board !== null)
        {{ $board }}
    @endif
    <p>Only ordinary members vote (statutes § 15). All members may attend and speak.</p>
    <p>To vote, sign in to the member area at <a href="{{ $memberUrl }}">{{ $memberUrl }}</a>. If you have not set a password yet, use "Forgot your password?" on the sign-in page.</p>
    <p style="margin-top: 2rem; font-size: .875rem; color: #5a6270;">{{ \App\Mail\MemberMailingMail::FOOTER }}</p>
</div>
