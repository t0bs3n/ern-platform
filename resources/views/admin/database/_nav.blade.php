{{-- The parts of the Database tab (R2-08). Queue (R2-17), Review (R9-12), Entries, People (R9-13), Reading lists (R2-09) Reports (R2-14) and Duplicates (R2-20). --}}
<nav class="x-chips" aria-label="Database tab">
    <a class="x-chip" href="{{ route('admin.database.queue') }}"{!! $part === 'queue' ? ' aria-current="page"' : '' !!}>Queue</a>
    <a class="x-chip" href="{{ route('admin.database.review') }}"{!! $part === 'review' ? ' aria-current="page"' : '' !!}>Review</a>
    <a class="x-chip" href="{{ route('admin.database.entries') }}"{!! $part === 'entries' ? ' aria-current="page"' : '' !!}>Entries</a>
    <a class="x-chip" href="{{ route('admin.database.people') }}"{!! $part === 'people' ? ' aria-current="page"' : '' !!}>People</a>
    <a class="x-chip" href="{{ route('admin.database.lists') }}"{!! $part === 'lists' ? ' aria-current="page"' : '' !!}>Reading lists</a>
    <a class="x-chip" href="{{ route('admin.database.reports') }}"{!! $part === 'reports' ? ' aria-current="page"' : '' !!}>Reports</a>
    <a class="x-chip" href="{{ route('admin.database.duplicates') }}"{!! $part === 'duplicates' ? ' aria-current="page"' : '' !!}>Duplicates</a>
</nav>
