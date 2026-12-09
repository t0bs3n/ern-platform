{{-- What this page showed of the proposal (R3-17). The server refuses the change if the stored step or outcome differs. --}}
<input type="hidden" name="at_step" value="{{ (int) $proposal->step }}">
<input type="hidden" name="at_outcome" value="{{ $outcome ?? '' }}">
