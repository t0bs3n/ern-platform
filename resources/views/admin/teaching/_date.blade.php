{{-- The date of a scheduled proposal in the draft program (R3-21). Nothing here is public. Lectures that lie ahead only;
     a lecture that has started keeps its date. Every title is the series' own text, printed with {{ }}. --}}
@php
    $dateError = $errors->first('lecture_id');
    if ($dateError) {
        \App\Support\FormErrorTargets::mark('f-lecture_id');
    }
@endphp
<div id="date" class="x-stack" style="gap:.5rem;max-width:30rem;margin-top:.75rem">
    @if ($proposal->publishAgreementMissing())
        <p class="x-small" style="margin:0"><strong>{{ \App\Teaching\ProgramPlan::AGREEMENT_MISSING }}</strong></p>
    @endif
    @if ($lecture !== null && $lectureStarted)
        <p class="x-small" style="margin:0">Date: {{ $lecture->whenText() }}. The lecture has taken place.</p>
    @else
        <form class="x-stack" style="gap:.5rem" method="POST" novalidate action="{{ route('admin.teaching.proposals.date', $proposal) }}">
            @csrf
            @method('PUT')
            @include('admin.teaching._stamp')
            <input type="hidden" name="at_lecture" value="{{ $lecture?->id }}">
            <label class="x-field" for="f-lecture_id">
                <span>Date</span>
                <select class="x-input" id="f-lecture_id" name="lecture_id" aria-describedby="f-lecture_id-help{{ $dateError ? ' f-lecture_id-err' : '' }}"@if ($dateError) aria-invalid="true" autofocus @endif>
                    <option value="" @selected($lecture === null)>No date</option>
                    @foreach ($dateOptions as $group)
                        <optgroup label="Autumn series {{ $group['series']->year }}">
                            @foreach ($group['lectures'] as $option)
                                <option value="{{ $option['lecture']->id }}" @selected($lecture !== null && $lecture->id === $option['lecture']->id)>{{ $option['label'] }}{{ $option['taken'] ? ' (taken)' : '' }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <small id="f-lecture_id-help">A proposal enters the draft program when it has a date. Nothing is public until the program is published.</small>
                @if ($dateError)<span class="x-err" id="f-lecture_id-err">{{ $dateError }}</span>@endif
            </label>
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Save the date</button></div>
        </form>
    @endif
</div>
