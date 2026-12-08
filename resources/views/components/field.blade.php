@props(['mark' => null, 'name', 'label', 'type' => 'text', 'value' => null, 'help' => null, 'autocomplete' => null, 'placeholder' => null, 'id' => null, 'bag' => 'default'])
@php
    // A list sent where one value belongs (a forged form) is shown as empty, never as an error.
    $value = is_scalar($value) ? $value : null;
    $id = $id ?? 'f-'.$name;
    $bagErrors = $errors->getBag($bag);
    $error = $bagErrors->first($name);
    // "key_dates.0.label" (for errors) is sent as "key_dates[0][label]".
    $htmlName = str_contains($name, '.') ? preg_replace('/\.([^.]+)/', '[$1]', $name) : $name;
    if ($error) {
        \App\Support\FormErrorTargets::mark($id);
    }
    $describedBy = trim(($help ? $id.'-help ' : '').($error ? $id.'-err' : ''));
@endphp
<label class="x-field" for="{{ $id }}">
    <span>{{ $label }}@if ($mark === 'required') <span class="x-req" aria-hidden="true">*</span>@elseif ($mark === 'optional') <small>(optional)</small>@endif</span>
    <input class="x-input" id="{{ $id }}" name="{{ $htmlName }}" type="{{ $type }}"
        @if ($value !== null) value="{{ $value }}" @endif
        @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
        @if ($placeholder) placeholder="{{ $placeholder }}" @endif
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        @if ($error) aria-invalid="true" @endif
        {{-- After a failed send the first field with an error gets the focus, so its message is read out. --}}
        @if ($error && ($bagErrors->keys()[0] ?? null) === $name) autofocus @endif
        @if ($mark === 'required') aria-required="true" @endif
        {{ $attributes }}>
    @if ($help)
        <small id="{{ $id }}-help">{{ $help }}</small>
    @endif
    @if ($error)
        <span class="x-err" id="{{ $id }}-err">{{ $error }}</span>
    @endif
</label>
