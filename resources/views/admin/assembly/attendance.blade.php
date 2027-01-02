@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Attendance | Admin area'])

@section('panel')
    @php
        $open = $assembly->isOpen();
        $noun = $counts['present'] === 1 ? 'member' : 'members';
        $line = $counts['present'].' '.$noun.' present: '.$counts['ordinary'].' ordinary, '.$counts['extraordinary'].' extraordinary'.($counts['unset'] > 0 ? ', '.$counts['unset'].' kind not set' : '');
        $kindText = fn (?string $kind) => $kind === 'ordinary' ? 'Ordinary' : ($kind === 'extraordinary' ? 'Extraordinary' : 'Not set');
    @endphp
    <div class="x-stack" style="gap:1rem;max-width:48rem">
        <div class="x-row x-between">
            <div>
                <span class="x-item-meta">{{ $assembly->title }}, {{ $assembly->statusLabel() }}</span>
                <h2 class="x-card-h" style="margin:.125rem 0 0">Attendance</h2>
            </div>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        </div>

        @if ($errors->has('attendance'))
            <div class="x-card" role="alert"><p class="x-small" style="margin:0">{{ $errors->first('attendance') }}</p></div>
        @endif

        <p style="margin:0" role="status"><strong>{{ $line }}</strong></p>
        @if ($madeOrdinary !== null)
            <p class="x-small" style="margin:0">{{ $madeOrdinary }}</p>
        @endif
        @if (! $open)
            <p class="x-small x-muted" style="margin:0">Changes are possible only while the assembly is in session.</p>
        @endif

        @if ($rows->isEmpty())
            <div class="x-empty">Nobody is on the list yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable">
                    <thead><tr><th>Name</th><th>Kind</th>@if ($open)<th><span class="x-vh">Action</span></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                @php
                                    $notes = array_filter([$row->added_by !== null ? 'added by an admin' : null, $row->removed_by !== null ? 'removed by an admin' : ($row->left_at !== null ? 'left' : null)]);
                                @endphp
                                <td>{{ $row->name }}@if ($notes !== [])<span class="x-small x-muted" style="display:block">{{ implode(', ', $notes) }}</span>@endif</td>
                                <td>{{ $kindText($row->kind) }}</td>
                                @if ($open)
                                    <td>
                                        @if ($row->left_at === null)
                                            <form method="POST" action="{{ route('admin.assembly.attendance.remove', [$assembly, $row->id]) }}">
                                                @csrf
                                                <button class="btn btn-outline x-btn-sm" type="submit">Remove</button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($open)
            <section class="x-card x-stack" style="gap:1rem" aria-labelledby="add-h">
                <h3 class="x-card-h" id="add-h" style="margin:0">Add a member</h3>
                <form class="x-row" method="GET" action="{{ route('admin.assembly.attendance', $assembly) }}">
                    <label class="x-field" for="f-q" style="flex:1"><span>Name</span><input class="x-input" id="f-q" name="q" type="text" maxlength="100" value="{{ $q }}" autocomplete="off"></label>
                    <button class="btn btn-outline" type="submit">Search</button>
                </form>
                @if ($q !== '')
                    @if ($hits->isEmpty())
                        <p class="x-small" style="margin:0">No member found who is not on the list already.</p>
                    @else
                        <div class="x-table">
                            <table class="x-plaintable">
                                <thead><tr><th>Name</th><th>Kind</th><th><span class="x-vh">Action</span></th></tr></thead>
                                <tbody>
                                    @foreach ($hits as $hit)
                                        <tr>
                                            <td>{{ $hit->full_name }}</td>
                                            <td>{{ \App\Members\MembershipKind::labelOf($hit->membership_kind) }}</td>
                                            <td>
                                                <form method="POST" action="{{ route('admin.assembly.attendance.add', $assembly) }}">
                                                    @csrf
                                                    <input type="hidden" name="member" value="{{ $hit->id }}">
                                                    <button class="btn btn-outline x-btn-sm" type="submit">Add</button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </section>
        @endif
    </div>
@endsection
