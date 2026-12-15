{{-- The typed text of the page of a draft as hidden fields (R5-39), escaped by {{ }}. The address and the name of the stored row are never sent back. --}}
@foreach (\App\Conference\SubmissionForm::textFields() as $field)
    @continue(in_array($field, $skip, true))
    <input type="hidden" name="{{ $field }}" value="{{ $typed[$field] ?? '' }}">
@endforeach
@foreach (($typed['sub_days'] ?? []) as $day)
    <input type="hidden" name="sub_days[]" value="{{ $day }}">
@endforeach
@foreach (['sub_registration', 'sub_agreed'] as $box)
    @if (($typed[$box] ?? '') === '1')
        <input type="hidden" name="{{ $box }}" value="1">
    @endif
@endforeach
