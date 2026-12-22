{{-- The fields of an entry, for editing (R2-08) and adding (R2-19). When adding, $entry is a new, unsaved Publication. --}}
@php use App\Models\Publication; @endphp
    <x-select name="type" label="Type" :options="Publication::TYPES" :value="old('type', $entry?->type)" mark="required" />
    <x-textarea name="title" label="Title" :value="old('title', $entry?->title)" rows="2" mark="required" />
    <x-textarea name="authors" label="Authors" :value="old('authors', $entry?->authors)" rows="2" help="As in the citation: Surname, A., & Surname, B." mark="required" />
    <div class="x-two">
        <x-field name="year" label="Year" type="number" :value="old('year', $entry?->year)" mark="required" />
        <x-select name="language" label="Language" :options="Publication::LANGUAGES" :value="old('language', $entry?->language)" mark="required" />
    </div>
    <x-field name="venue" label="Journal, publisher or book" :value="old('venue', $entry?->venue)" help="With volume and issue, as in the citation: Journal Name, 12(1)" mark="required" />
    <x-field name="doi" label="DOI" :value="old('doi', $entry?->doi)" help="For example 10.1186/s40798-026-01134-6" />
    <x-field name="url" label="Address" :value="old('url', $entry?->url)" help="Only when there is no DOI. https:// only." />
    <x-select name="topic" label="Topic" :options="Publication::TOPICS" :value="old('topic', $entry?->topic)" :placeholder="($noSummary ?? false) ? 'Choose a topic' : 'Not sorted yet'" :mark="($noSummary ?? false) ? 'required' : null" />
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
