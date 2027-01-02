@props(['pages', 'label'])
{{-- The page navigation under a list: Previous, the current page, Next. Nothing when everything fits on one page. --}}
@if ($pages->hasPages())
    <nav class="news-pagination" aria-label="{{ $label }}">
        @if (! $pages->onFirstPage())<a class="page-numbers" href="{{ $pages->previousPageUrl() }}" rel="prev">Previous</a>@endif
        <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $pages->currentPage() }}</span>
        @if ($pages->hasMorePages())<a class="page-numbers" href="{{ $pages->nextPageUrl() }}" rel="next">Next</a>@endif
    </nav>
@endif
