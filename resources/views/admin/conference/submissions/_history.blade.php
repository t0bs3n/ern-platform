{{-- R5-11. The history under section 2: every decision that was sent, with its date, oldest first. Read only, for everybody who sees
     the page. $history is a list of ['on' => date, 'result' => the editor's word]; everything goes through {{ }}. --}}
@if ($history !== [])
    <div style="margin-top:1rem">
        <p class="x-small" style="margin:0 0 .25rem"><strong>History</strong></p>
        <ul class="x-small" style="margin:0;padding-left:1.25rem">
            @foreach ($history as $line)
                <li>{{ $line['on'] }}: “{{ $line['result'] }}” sent to the corresponding author</li>
            @endforeach
        </ul>
    </div>
@endif
