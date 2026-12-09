{{-- A name search on the vote page (GET, works without scripts) and the hits, each with one button. $box, $label, $button, $route, $method. --}}
@php($searched = $for === $box)
<form class="x-row" method="GET" action="{{ route('admin.assembly.votes.edit', [$assembly, $vote]) }}">
    <input type="hidden" name="for" value="{{ $box }}">
    <label class="x-field" for="f-q-{{ $box }}" style="flex:1"><span>{{ $label }}</span><input class="x-input" id="f-q-{{ $box }}" name="q" type="text" maxlength="100" value="{{ $searched ? $q : '' }}" autocomplete="off"></label>
    <button class="btn btn-outline" type="submit">Search</button>
</form>
@if ($searched && $q !== '')
    @if ($hits->isEmpty())
        <p class="x-small" style="margin:0">No member found.</p>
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
                                <form method="POST" action="{{ $route }}">
                                    @csrf
                                    @if ($method === 'PUT')
                                        @method('PUT')
                                    @endif
                                    <input type="hidden" name="member" value="{{ $hit->id }}">
                                    <button class="btn btn-outline x-btn-sm" type="submit">{{ $button }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif
