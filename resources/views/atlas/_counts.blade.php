{{-- A short list with numbers: topics, themes, methods or countries. $link makes the address of one, or is null. --}}
@if ($rows !== [])
    <section>
        <h2 class="x-atlas-h">{{ $title }}</h2>
        <ul class="x-atlas-counts">
            @foreach (array_slice($rows, 0, 20, true) as $key => $works)
                <li>@if ($link)<a href="{{ $link($key) }}">{{ $label($key) }}</a>@else<span>{{ $label($key) }}</span>@endif<span class="x-muted">{{ number_format($works) }}<span class="x-vh"> {{ $works === 1 ? 'work' : 'works' }}</span></span></li>
            @endforeach
        </ul>
        @if (count($rows) > 20)
            <p class="x-small x-muted">The 20 with most works.</p>
        @endif
    </section>
@endif
