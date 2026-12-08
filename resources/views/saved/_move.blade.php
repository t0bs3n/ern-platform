{{-- A member with items saved in this browser may move them into the account (R2-11). Hidden until the script finds items. --}}
@if (! empty(session('browser_forget')))
    <div hidden data-browser-forget="{{ json_encode(session('browser_forget')) }}"></div>
@endif
@if (! empty(session('browser_forget_searches')))
    <div hidden data-browser-forget-searches="{{ json_encode(session('browser_forget_searches')) }}"></div>
@endif
<form method="POST" action="{{ route('saved.move') }}" class="x-card x-notice" data-browser-move hidden data-label="Move the :n items saved in this browser into your account" data-label-one="Move the 1 item saved in this browser into your account">
    @csrf
    <x-icon name="save" />
    <div>
        <strong>Saved in this browser</strong>
        <p style="margin:.5rem 0 0"><button type="submit" class="btn btn-primary x-btn-sm" data-browser-move-label>Move the items saved in this browser into your account</button></p>
    </div>
</form>
