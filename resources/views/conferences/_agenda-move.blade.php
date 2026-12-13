{{-- A member with talks of this conference kept in the browser may move them into the account (R4-15). Hidden until the script
     finds talks; the script never submits it. After a move, the marker names the ids the browser may forget. --}}
@php $forget = session('agenda_forget'); @endphp
@if (is_array($forget) && ($forget['conference'] ?? null) === $conference->slug && is_array($forget['ids'] ?? null))
    <div hidden data-agenda-forget="{{ json_encode($forget) }}"></div>
@endif
<form method="POST" action="{{ route('conferences.agenda.move', $conference->slug) }}" class="x-card x-notice" data-agenda-move data-conference="{{ $conference->slug }}" hidden data-label="Move the :n talks saved in this browser into your account" data-label-one="Move the 1 talk saved in this browser into your account">
    @csrf
    <x-icon name="save" />
    <div>
        <strong>Saved in this browser</strong>
        <p style="margin:.5rem 0 0"><button type="submit" class="btn btn-primary x-btn-sm" data-agenda-move-label>Move the talks saved in this browser into your account</button></p>
    </div>
</form>
