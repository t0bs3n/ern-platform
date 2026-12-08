{{-- A member's saved searches (R2-12). Personal data: only the member sees them. --}}
<section id="searches" class="x-stack" style="gap:.875rem">
    <h2 class="x-h2" style="margin:0" tabindex="-1">Saved searches ({{ $searches->count() }})</h2>
    @if (session('searches_status'))
        <p class="x-small" role="status" style="margin:0">{{ session('searches_status') }}</p>
    @endif
    @if ($searches->isEmpty())
        <div class="x-empty">No saved search yet. Search or filter the <a href="{{ route('database.index') }}">database</a>, then choose “Save this search”.</div>
    @else
        <ul class="x-list">
            @foreach ($searches as $search)
                @php
                    $searchQuery = $search->toQuery();
                    $params = $searchQuery->toParams();
                    $label = $searchQuery->label();
                @endphp
                <li class="x-item">
                    <div class="x-item-row x-admrow">
                        <div class="x-item-main">
                            <span class="x-item-meta">Search in the database</span>
                            <span class="x-item-title">{{ $label }}</span>
                            <span class="x-item-by">E-mails for new matches come later.</span>
                        </div>
                        <div class="x-row">
                            <a class="btn btn-outline x-btn-sm" href="{{ route('database.index', $params) }}">Run it</a>
                            <a class="x-link" type="application/rss+xml" href="{{ route('feed.database', $params) }}">Follow with a feed</a>
                            <form method="POST" action="{{ route('saved.searches.destroy', $search->id) }}" class="x-inline">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="x-link x-rm" aria-label="Remove the search {{ $label }} from my library">Remove</button>
                            </form>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
