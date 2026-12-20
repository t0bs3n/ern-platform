{{-- The tab row of the member area, one partial for its pages (R6-01). $active: overview, articles. R6-05 adds "Press". --}}
<nav class="x-tabs x-many" aria-label="Member area">
    <a class="x-tab" href="{{ route('members') }}"@if ($active === 'overview') aria-current="page"@endif>Overview</a>
    <a class="x-tab" href="{{ route('members.articles') }}"@if ($active === 'articles') aria-current="page"@endif>New articles <small>{{ $newArticlesCount }}</small></a>
    <a class="x-tab" href="{{ route('members.directory') }}">Directory</a>
    <a class="x-tab" href="{{ route('members.assemblies') }}">Assemblies</a>
    <a class="x-tab" href="{{ route('members.profile') }}">My profile</a>
</nav>
