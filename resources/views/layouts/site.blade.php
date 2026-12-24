@php
    // The navigation of the site: [key, label, address]. The key marks the current item.
    $navigation = [
        ['news', 'News', '/news'],
        ['conferences', 'Conferences', '/conferences'],
        ['database', 'Database', '/database'],
        ['atlas', 'Atlas', '/atlas'],
        ['live', 'Live', '/live'],
        ['teaching', 'Teaching', '/teaching'],
        ['podcast', 'Podcast', '/podcast'],
        ['about', 'About Us', '/about'],
        ['involved', 'Get Involved', '/get-involved'],
    ];
    $current = trim($nav ?? '');
    // Visitors without an account: the script fills the saved count from their browser (R2-11).
    $guest = ! auth()->check();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ isset($title) && $title !== '' ? $title.' | ' : '' }}{{ config('app.name') }}</title>
    @if (! empty($description))
        <meta name="description" content="{{ $description }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/ern.css') }}?v={{ @filemtime(public_path('css/ern.css')) ?: 0 }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <script src="{{ asset('js/ern.js') }}?v={{ @filemtime(public_path('js/ern.js')) ?: 0 }}" defer></script>
    @stack('head')
</head>
<body>
<a class="x-skip" href="#main">Skip to content</a>

<header class="site-header" id="site-header">
    <div class="container-ern">
        <nav class="site-navigation" aria-label="Main">
            <a href="{{ url('/') }}" class="site-logo focus-ring"><img src="{{ asset('img/logo.png') }}" alt="Esports Research Network, home" width="104" height="48"></a>
            <div class="main-navigation">
                <ul>
                    @foreach ($navigation as [$key, $label, $href])
                        <li{!! $current === $key ? ' class="current-menu-item"' : '' !!}><a href="{{ url($href) }}"{!! $current === $key ? ' aria-current="page"' : '' !!}>{{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>
            <div class="x-nav-right">
                <a href="{{ url('/saved') }}" class="x-savedlink"{!! $current === 'saved' ? ' aria-current="page"' : '' !!}>
                    <svg class="x-ic" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 5a2 2 0 012-2h10a2 2 0 012 2v16l-7-3.5L5 21V5z"></path></svg>
                    @if ($savedCount)<span class="x-count">{{ $savedCount }}</span>@endif
                    @if ($guest)<span class="x-count" data-browser-count="badge" hidden></span>@endif
                    <span class="x-vh"{!! $guest ? ' data-browser-count="label"' : '' !!}>{{ $savedCount ? 'Saved library, '.$savedCount.' '.($savedCount === 1 ? 'item' : 'items') : 'Saved library' }}</span>
                </a>
                <a href="{{ url('/members') }}" class="btn btn-primary x-btn-sm"{!! $current === 'members' ? ' aria-current="page"' : '' !!}>Member area</a>
            </div>
            <a href="#mobile-menu" class="mobile-menu-toggle" id="mobile-menu-toggle" aria-label="Menu" aria-controls="mobile-menu">
                <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
            </a>
        </nav>
        <nav class="mobile-menu" id="mobile-menu" aria-label="Main">
            <ul>
                @foreach ($navigation as [$key, $label, $href])
                    <li{!! $current === $key ? ' class="current-menu-item"' : '' !!}><a href="{{ url($href) }}"{!! $current === $key ? ' aria-current="page"' : '' !!}>{{ $key === 'teaching' ? 'Teaching library' : $label }}</a></li>
                @endforeach
                <li{!! $current === 'saved' ? ' class="current-menu-item"' : '' !!}><a href="{{ url('/saved') }}"{!! $current === 'saved' ? ' aria-current="page"' : '' !!}{!! $guest ? ' data-browser-count="menu"' : '' !!}>{{ $savedCount ? 'Saved library ('.$savedCount.')' : 'Saved library' }}</a></li>
                <li{!! $current === 'members' ? ' class="current-menu-item"' : '' !!}><a href="{{ url('/members') }}"{!! $current === 'members' ? ' aria-current="page"' : '' !!}>Member area</a></li>
            </ul>
        </nav>
    </div>
</header>

<main class="site-main" id="main" tabindex="-1">
    <x-form-errors :kind="$formerr ?? 'saved'" />
    @yield('content')
</main>
{{-- Messages of the copy buttons. The answer to "Save" or "Remove" stands next to its button. --}}
<div class="x-toast x-toast-off" id="toast" role="status"></div>
@if ($guest)
    {{-- The messages of the browser list (R2-11): the wording lives here, the script only shows it. --}}
    <div hidden id="browser-list-text" data-saved="Saved to your library. It is kept in this browser. Sign in to keep it in your account." data-removed="Removed from your library." data-full="Your browser keeps at most {{ \App\Database\SavedLibrary::BROWSER_LIMIT }} publications. Sign in to keep more in your account." data-blocked="This browser does not let the site keep your list. Sign in to save." data-search-saved="Search saved in your library. It is kept in this browser. Sign in to keep it in your account." data-search-already="This search is already in your library." data-search-full="This browser keeps at most {{ \App\Database\SavedSearches::BROWSER_LIMIT }} saved searches. Remove one to save another." data-search-removed="Search removed from your library."></div>
@endif

@include('partials.footer')
</body>
</html>
