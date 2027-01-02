{{-- One publication in a list (R2-03). Opens in place without JavaScript (<details>). --}}
@php
    use App\Atlas\Topics;
    use App\Database\Citation;
    use App\Support\Highlight;
    $isNew = $member && $publication->added_at && $publication->added_at->gte($newSince);
    $id = 'pub-'.$publication->id;
    $topicKeys = $publication->topicKeys();
@endphp
<li class="x-item" id="pub-{{ $publication->id }}">
    <details class="x-pub"{{ session('saved_slug') === $publication->slug ? ' open' : '' }}>
        <summary class="x-item-row">
            <span class="x-item-main">
                <span class="x-item-meta">{{ $publication->typeLabel().' · '.$publication->year.($isNew ? ' · added '.$publication->added_at->format('j F Y') : '') }}</span>
                <span class="x-item-title">{{ Highlight::mark($publication->title, $words) }}</span>
                <span class="x-item-by">{{ Highlight::mark($publication->authors, $words) }}{{ $publication->venue !== '' ? ' · '.$publication->venue : '' }}</span>
                <span class="x-item-tags">
                    @if ($isNew)
                        <span class="x-tag">New</span>
                    @endif
                    @if ($publication->awaitsReview())
                        <span class="x-tag x-grey">Not reviewed yet</span>
                    @endif
                    {{-- Plain tags here: a link inside a summary would fight with opening the row. The links stand in the opened entry. --}}
                    @foreach ($topicKeys as $key)
                        <span class="x-tag x-grey">{{ Topics::short($key) }}</span>
                    @endforeach
                    @if ($publication->open_access)
                        <span class="x-tag x-grey">Open access</span>
                    @endif
                </span>
            </span>
            <span class="x-item-side"><x-icon name="down" /></span>
        </summary>
        <div class="x-detail">
            @if ($publication->summary)
                <p>{{ $publication->summary }}</p>
            @endif
            <p class="x-cite" id="{{ $id }}-cite">{{ Citation::apa($publication) }}</p>
            <div class="x-row" style="margin:.75rem 0">
                @include('database._save', ['publication' => $publication, 'variant' => 'row'])
                {{-- Members only, as on the page of the publication (R2-06). The list never holds the abstract itself. --}}
                @if ($member && filled($publication->abstract))
                    <a class="btn btn-outline x-btn-sm" href="{{ url('/database/'.$publication->slug) }}#abstract">Read the abstract<span class="x-vh">: {{ $publication->title }}</span></a>
                @endif
                <button type="button" class="btn btn-primary x-btn-sm" data-copy="{{ $id }}-cite" data-copied="Citation copied" data-blocked="Copying is blocked here. Select the citation and copy it." hidden>Copy citation</button>
                @if ($publication->publisherUrl())
                    <a class="btn btn-outline x-btn-sm" href="{{ $publication->publisherUrl() }}" rel="noopener noreferrer" target="_blank">Open at the publisher<span class="x-vh"> (opens in a new tab)</span></a>
                @endif
            </div>
            <details class="x-details">
                <summary>BibTeX</summary>
                <pre class="x-cite x-pre" id="{{ $id }}-bib">{{ Citation::bibtex($publication) }}</pre>
                <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-bib" data-copied="BibTeX entry copied. It is also shown above." data-blocked="The BibTeX entry is shown above. Select it and copy it." hidden>Copy BibTeX</button>
            </details>
            <p class="x-small" style="margin:.625rem 0"><a href="{{ url('/database/'.$publication->slug) }}">Open the page of this publication</a>, with a link you can share</p>
            @if ($topicKeys !== [])
                <p class="x-small" style="margin:0 0 .25rem"><span class="x-muted">Topics </span>@foreach ($topicKeys as $key)<a href="{{ route('database.index', ['topic' => $key]) }}">{{ Topics::short($key) }}</a>@if (! $loop->last), @endif
@endforeach</p>
            @endif
            @php $surnames = Citation::surnames($publication); @endphp
            @if ($surnames)
                <p class="x-small" style="margin:0"><span class="x-muted">More by </span>@foreach ($surnames as $name)<a href="{{ route('database.index', ['author' => $name]) }}">{{ $name }}</a>@if (! $loop->last), @endif
@endforeach</p>
            @endif
        </div>
    </details>
</li>
