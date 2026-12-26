{{-- R5-11. The card "Send decisions" on the list page, only for people who may send. $card has the counts (never a row of the person's
     own submission). The button is a link to the confirmation page: nothing is sent from here. --}}
@if ($card !== null)
    <div class="x-card x-stack" style="gap:.5rem">
        <h3 class="x-h4" style="margin:0">Send decisions</h3>
        <p class="x-small x-muted" style="margin:0">{{ $card['saved'] }} saved and not sent. Sends every saved decision in one go{{ $decisionsOn ? ', for example on '.$decisionsOn : '' }}.</p>
        @if ($card['waiting'] > 0)
            <p class="x-small" style="margin:0" role="status"><strong>Sending: {{ $card['sentOf'] }} of {{ $card['markedOf'] }}</strong></p>
        @endif
        @if ($card['paused'])
            <p class="x-small" style="margin:0">Paused: the mail server did not confirm the last e-mails. Sending tries again once an hour, with the next decision. You do not have to start it again.</p>
        @endif
        @if ($card['listed'] !== [])
            <p class="x-small" style="margin:0">Could not be sent: {{ implode(', ', $card['listed']) }}@if ($card['listedMore'] > 0) and {{ $card['listedMore'] }} more @endif</p>
            <p class="x-small x-muted" style="margin:0">Send each one from its page, or press Send all saved decisions again.</p>
        @endif
        @if ($card['unclear'] !== [])
            <p class="x-small" style="margin:0">Being sent, or not confirmed by the mail server: {{ implode(', ', $card['unclear']) }}@if ($card['unclearMore'] > 0) and {{ $card['unclearMore'] }} more @endif</p>
            <p class="x-small x-muted" style="margin:0">The author may have it already. Ask the author, then send it from its own page. Send all saved decisions leaves it out.</p>
        @endif
        <div class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.send-all', $conference) }}">Send all saved decisions</a></div>
    </div>
@endif
