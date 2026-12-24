{{-- The fields of an entry, for editing (R2-08) and adding (R2-19). When adding, $entry is a new, unsaved Publication. --}}
@php
    use App\Atlas\Countries;
    use App\Atlas\Methods;
    use App\Atlas\Topics;
    use App\Models\Publication;
    // On the check page of the queue an entry needs a topic; elsewhere it may stay unsorted.
    $needsTopic = $noSummary ?? false;
    // The topics of the entry come first; the suggestion of the article check (R9-06) only fills an empty field.
    // Old input is what the browser sent, so it can hold anything.
    $chosenTopics = array_filter((array) old('topics', $entry->topicKeys() ?: ($suggestedTopics ?? [])), 'is_string');
    $chosenThemes = array_filter((array) old('themes', $entry->themeKeys()), 'is_string');
    $themeGroups = array_map(fn (string $key) => [Topics::label($key), Topics::themesOf($key)], Topics::keys());
    $themeGroups[] = ['Games and genres', array_filter(Topics::themeKeys(), fn (string $key) => Topics::topicOfTheme($key) === null)];
    $savedCountries = implode(', ', array_map(Countries::label(...), $entry->countryCodes()));
@endphp
    <x-select name="type" label="Type" :options="Publication::TYPES" :value="old('type', $entry?->type)" mark="required" />
    <x-textarea name="title" label="Title" :value="old('title', $entry?->title)" rows="2" mark="required" />
    <x-textarea name="authors" label="Authors" :value="old('authors', $entry?->authors)" rows="2" help="As in the citation: Surname, A., & Surname, B." mark="required" />
    <div class="x-two">
        <x-field name="year" label="Year" type="number" :value="old('year', $entry?->year)" mark="required" />
        <x-select name="language" label="Language" :options="Publication::LANGUAGES" :value="old('language', $entry?->language)" mark="required" />
    </div>
    <x-field name="venue" label="Journal, publisher or book" :value="old('venue', $entry?->venue)" help="With volume and issue, as in the citation: Journal Name, 12(1)" :mark="$entry->exists && $entry->venue === '' ? null : 'required'" />
    <x-field name="doi" label="DOI" :value="old('doi', $entry?->doi)" help="For example 10.1186/s40798-026-01134-6" />
    <x-field name="url" label="Address" :value="old('url', $entry?->url)" help="Only when there is no DOI. https:// only." />
    {{-- The empty value lets "nothing ticked" arrive; without it the old topics would stay (R9-05). --}}
    <fieldset class="x-fieldset" id="f-topics" @error('topics') aria-describedby="f-topics-err" @enderror>
        <legend>Topics (up to three)@if ($needsTopic) <span class="x-req" aria-hidden="true">*</span>@else <small>No topic means: Not sorted yet.</small>@endif</legend>
        <x-field-error name="topics" id="f-topics" />
        <input type="hidden" name="topics[]" value="">
        <div class="x-two x-ticks">
            @foreach (Topics::keys() as $key)
                <label class="x-check" for="f-topic-{{ $key }}"><input type="checkbox" id="f-topic-{{ $key }}" name="topics[]" value="{{ $key }}" @checked(in_array($key, $chosenTopics, true))><span>{{ Topics::label($key) }}</span></label>
            @endforeach
        </div>
    </fieldset>
    <fieldset class="x-fieldset" id="f-themes" @error('themes') aria-describedby="f-themes-err" @enderror>
        <legend>Themes (up to twelve) <small>Open a topic to see its themes.</small></legend>
        <x-field-error name="themes" id="f-themes" />
        <input type="hidden" name="themes[]" value="">
        @foreach ($themeGroups as [$group, $keys])
            @php $chosen = count(array_intersect($keys, $chosenThemes)); @endphp
            <details class="x-details" @if ($chosen > 0 || $errors->has('themes')) open @endif>
                <summary>{{ $group }}{{ $chosen > 0 ? ' ('.$chosen.' chosen)' : '' }}</summary>
                <div class="x-two x-ticks" style="margin:.5rem 0">
                    @foreach ($keys as $key)
                        <label class="x-check" for="f-theme-{{ $key }}"><input type="checkbox" id="f-theme-{{ $key }}" name="themes[]" value="{{ $key }}" @checked(in_array($key, $chosenThemes, true))><span>{{ Topics::themeLabel($key) }}</span></label>
                    @endforeach
                </div>
            </details>
        @endforeach
    </fieldset>
    <x-select name="method" label="Method" :options="collect(Methods::keys())->mapWithKeys(fn ($key) => [$key => Methods::label($key)])->all()" :value="old('method', $entry->method)" placeholder="Not known" />
    <x-field name="countries" label="Countries of the authors" :value="old('countries', implode(', ', $entry->countryCodes()))" :help="'Two-letter codes separated by commas, for example DE, KR, US. The United Kingdom is GB.'.($savedCountries !== '' ? ' Saved: '.$savedCountries.'.' : '')" />
    {{-- An unticked box sends nothing: the 0 keeps it unticked after a refused save (R2-30). --}}
    <input type="hidden" name="open_access" value="0">
    <label class="x-check" for="f-open_access"><input type="checkbox" id="f-open_access" name="open_access" value="1" @checked(old('open_access', $entry?->open_access))><span>Open access</span></label>
    @unless ($noSummary ?? false)
    <x-textarea name="summary" label="Summary" :value="old('summary', $entry?->summary)" rows="4" help="Written by the ERN database team, at most 1,500 characters. Plain text." />
    @php
        $abstractVia = ['crossref' => 'Crossref', 'openalex' => 'OpenAlex'][$entry?->abstract_source ?? ''] ?? null;
    @endphp
    <x-textarea name="abstract" label="Abstract from the publication" :value="old('abstract', $entry?->abstract)" rows="6" :help="'From the publication. Shown to signed-in members only. Plain text, at most 10,000 characters.'.($abstractVia && filled($entry?->abstract) ? ' Loaded from '.$abstractVia.'. If you change it, it counts as written by the team.' : '')" />
    <x-field name="keywords" label="Keywords" :value="old('keywords', $entry?->keywords)" help="Separated by semicolons: esports; motivation; team play. At most 12, each at most 60 characters. Shown to everyone." />
    @endunless
