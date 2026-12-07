{{-- The parts of the System tab (R1-39): the facts, and the four logs. --}}
<nav class="x-chips" aria-label="System tab">
    <a class="x-chip" href="{{ route('admin.tab', 'system') }}"{!! ($part ?? '') === 'system' ? ' aria-current="page"' : '' !!}>System</a>
    <a class="x-chip" href="{{ route('admin.system.logs.index') }}"{!! ($part ?? '') === 'logs' ? ' aria-current="page"' : '' !!}>Logs</a>
</nav>
