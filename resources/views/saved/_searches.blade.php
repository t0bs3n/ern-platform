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
                <li class="x-item" id="search-{{ $search->id }}">
                    <div class="x-item-row x-admrow">
                        <div class="x-item-main">
                            <span class="x-item-meta">Search in the database</span>
                            <span class="x-item-title">{{ $label }}</span>
                            <span class="x-item-by">{{ $search->emailsOn() ? 'You get an e-mail when new entries match.' : 'No e-mail for new matches.' }}</span>
                        </div>
                        <div class="x-row">
                            @php $bag = 'emails-'.$search->id; @endphp
                            <form method="POST" action="{{ route('saved.searches.emails', $search->id) }}" class="x-inline" data-live-filter>
                                @csrf
                                @method('PUT')
                                <label class="x-vh" for="emails-{{ $search->id }}">How often</label>
                                <select id="emails-{{ $search->id }}" name="emails" class="x-miniselect" @if ($errors->getBag($bag)->has('emails')) aria-describedby="emails-{{ $search->id }}-err" aria-invalid="true" @endif>
                                    @foreach (\App\Models\SavedSearch::FREQUENCIES as $value => $text)
                                        <option value="{{ $value }}" @selected($search->email_frequency === $value)>{{ $text }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-outline x-btn-sm" data-live-filter-hide>Save</button>
                                <x-field-error name="emails" :id="'emails-'.$search->id" :bag="$bag" />
                            </form>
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
