{{-- The sponsor band (R4-20): host, partners and the logos of Main sponsor and Sponsors. Nothing at all when nothing is shown.
     $foot: at the foot of a conference tab, inside its content container (as the mockup); otherwise a full-width section (/conferences, /live). --}}
@php $band = \App\Conference\SponsorBand::for($conference); @endphp
@if ($band)
    @if ($foot ?? false)
        <div class="x-sponsorfoot" role="region" aria-label="Sponsors of {{ $conference->name }}">
    @else
    <section class="x-sponsorband" aria-label="Sponsors of {{ $conference->name }}">
        <div class="container-ern">
    @endif
            <div class="x-sponsorstrip">
                @if ($band->hosts->isNotEmpty())
                    <span class="x-small x-muted">{{ $conference->name }} is hosted by</span>
                    @foreach ($band->hosts as $sponsor)@include('conferences._sponsor', ['size' => 'm'])@endforeach
                    @if ($band->partners->isNotEmpty())<span class="x-small x-muted">with</span>@endif
                @elseif ($band->partners->isNotEmpty())
                    <span class="x-small x-muted">{{ $conference->name }} is supported by</span>
                @endif
                @foreach ($band->partners as $sponsor)@include('conferences._sponsor', ['size' => 'm'])@endforeach
                @foreach ($band->logos as $sponsor)@include('conferences._sponsor', ['size' => 'm'])@endforeach
                <a class="x-small" href="{{ route('conferences.show', [$conference, 'sponsors']) }}">All sponsors<span class="x-vh"> of {{ $conference->name }}</span></a>
            </div>
    @if ($foot ?? false)
        </div>
    @else
        </div>
    </section>
    @endif
@endif
