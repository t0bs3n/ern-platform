{{-- "Abstracts and talks" on a researcher page (R4-35): the confirmed claims of this member on public abstracts. --}}
<div>
    <h2 style="font-size:1.0625rem;margin-bottom:.5rem">Abstracts and talks</h2>
    <ul class="x-stack" style="gap:.5rem;list-style:none;margin:0;padding:0">
        @foreach ($claims as $claim)
            @php $abstract = $claim->conferenceAbstract; @endphp
            <li><a class="x-link" href="{{ route('conferences.abstract', [$abstract->conference->slug, $abstract->id]) }}">{{ $abstract->title }}</a><br><span class="x-small x-muted">{{ $abstract->conference->name }} · {{ $abstract->formatLabel() }}</span></li>
        @endforeach
    </ul>
</div>
