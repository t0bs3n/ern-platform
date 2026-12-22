{{-- What was typed, after a send that came too late: to copy, not stored. --}}
@if ($abstract !== null)
    <div class="x-card">
        <p class="x-small x-muted" style="margin-bottom:.75rem">Your text is still here, so that you can copy it. Nothing was stored.</p>
        @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
    </div>
@endif
