{{-- One sponsor as a logo, or as its name when there is no logo or its file is missing (R4-20). $size: l, m or s. The logo comes from this platform only; the link opens in a new tab. --}}
@php
    $logoUrl = $sponsor->hasLogoFile() ? $sponsor->logoUrl() : null;
    $class = $logoUrl !== null ? 'x-splogo x-splogo-'.$size : 'x-sp x-sp-host x-sp-name x-sp-'.$size;
@endphp
@if (filled($sponsor->link))
    <a class="{{ $class }}" href="{{ $sponsor->link }}" target="_blank" rel="noopener noreferrer sponsored">
@else
    <span class="{{ $class }}">
@endif
@if ($logoUrl !== null)<img src="{{ $logoUrl }}" alt="{{ $sponsor->name }}" width="{{ $sponsor->logo_width }}" height="{{ $sponsor->logo_height }}" loading="lazy">@else{{ $sponsor->name }}@endif
@if (filled($sponsor->link))<span class="x-vh"> (opens in a new tab)</span></a>@else</span>@endif
