@props(['name', 'id', 'bag' => 'default', 'target' => null])
{{-- A hand-written error message (R1-52). It also tells the notice at the top of the page where to link. --}}
@php
    $message = $errors->getBag($bag)->first($name);
    if ($message) {
        \App\Support\FormErrorTargets::mark($target ?? $id);
    }
@endphp
@if ($message)
<span class="x-err" id="{{ $id }}-err">{{ $message }}</span>
@endif
