@props(['mark' => null, 'name', 'label', 'options' => [], 'value' => null, 'help' => null, 'placeholder' => 'Please choose', 'id' => null, 'bag' => 'default'])
@php
    $id = $id ?? 'f-'.$name;
    $bagErrors = $errors->getBag($bag);
    $error = $bagErrors->first($name);
    if ($error) {
        \App\Support\FormErrorTargets::mark($id);
    }
    $describedBy = trim(($help ? $id.'-help ' : '').($error ? $id.'-err' : ''));
@endphp
<label class="x-field" for="{{ $id }}">
    <span>{{ $label }}@if ($mark === 'required') <span class="x-req" aria-hidden="true">*</span>@elseif ($mark === 'optional') <small>(optional)</small>@endif</span>
    <select class="x-input" id="{{ $id }}" name="{{ $name }}"
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        @if ($error) aria-invalid="true" @endif
        {{-- After a failed send the first field with an error gets the focus, so its message is read out. --}}
        @if ($error && ($bagErrors->keys()[0] ?? null) === $name) autofocus @endif
        @if ($mark === 'required') aria-required="true" @endif
        {{ $attributes }}>
        <option value="">{{ $placeholder }}</option>
        {{-- A plain list shows its values; a value => label array shows the labels (its keys must not be 0, 1, 2...). --}}
        @foreach (array_is_list($options) ? array_combine($options, $options) : $options as $optionValue => $optionLabel)
            <option value="{{ $optionValue }}" @selected(is_scalar($value) && (string) $value === (string) $optionValue)>{{ $optionLabel }}</option>
        @endforeach
    </select>
    @if ($help)
        <small id="{{ $id }}-help">{{ $help }}</small>
    @endif
    @if ($error)
        <span class="x-err" id="{{ $id }}-err">{{ $error }}</span>
    @endif
</label>
