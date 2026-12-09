@props(['kind' => 'saved'])
{{-- The notice at the top of the page after a refused form (R1-52). The first word depends on what the form does. --}}
@php
    $lead = ['saved' => 'Not saved.', 'signin' => 'Not signed in.', 'sent' => 'Not sent.', 'confirmed' => 'Not confirmed.', 'counted' => 'Not counted.'][$kind] ?? 'Not saved.';
    $bags = ($errors ?? new \Illuminate\Support\ViewErrorBag)->getBags();
    $targets = \App\Support\FormErrorTargets::all();
    $fallback = null;
    if ($targets === []) {
        foreach ($bags as $bag) {
            if ($bag->any()) {
                $fallback = $bag->first();
                break;
            }
        }
    }
@endphp
@if ($targets !== [] || $fallback)
<div class="container-ern x-formerr-wrap">
    <div class="x-card x-formerr" role="alert">
        @if ($targets !== [])
            <p><strong>{{ $lead }}</strong> <a href="#{{ $targets[0] }}">Please check the marked {{ count($targets) === 1 ? 'field' : 'fields' }}.</a></p>
        @else
            <p><strong>{{ $lead }}</strong> {{ $fallback }}</p>
        @endif
    </div>
</div>
@endif
