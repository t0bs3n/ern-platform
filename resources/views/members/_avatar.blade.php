{{-- The circle with a photo or the initials (R8-17). $url is the photo's address or null; the name stands next to the circle, so the picture has no alt text. --}}
<span class="x-av {{ $class ?? '' }}" aria-hidden="true"@isset($style) style="{{ $style }}"@endisset>@if ($url ?? null)<img src="{{ $url }}" alt="" width="400" height="400" loading="lazy">@else{{ $person->initials() }}@endif</span>
