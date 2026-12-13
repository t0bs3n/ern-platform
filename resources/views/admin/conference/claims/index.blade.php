@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Author claims | '.$conference->name.' | Admin area'])

@php
    $labels = ['open' => 'Open', 'confirmed' => 'Confirmed', 'refused' => 'Refused'];
@endphp

@section('panel')
    @include('admin.conference._nav', ['part' => 'claims'])
    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Author claims of {{ $conference->name }}</h2>
        <p style="margin:0">Members say they are an author of an abstract. Check it before you confirm: the author's name on the abstract page then links to the member's researcher page. Never confirm because a name looks the same.</p>

        <nav class="x-chips" aria-label="Status of the claims">
            @foreach ($labels as $value => $label)
                <a class="x-chip" href="{{ route('admin.conference.claims.index', ['conference' => $conference, 'status' => $value]) }}"@if ($status === $value) aria-current="page"@endif>{{ $label }} ({{ $counts[$value] }})</a>
            @endforeach
        </nav>

        @if ($claims->isEmpty())
            <div class="x-empty">{{ $status === 'open' ? 'No claims waiting.' : 'No claims here.' }}</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:64rem">
                    <thead><tr><th>Member</th><th>Abstract</th><th>Claimed as</th><th>Note</th><th>Claimed on</th><th>Decision</th></tr></thead>
                    <tbody>
                        @foreach ($claims as $claim)
                            @php
                                $abstract = $claim->conferenceAbstract;
                                $member = $claim->member;
                                $listed = $member !== null && $member->approved_at !== null && $member->listed_in_directory;
                                $changed = ! \App\Conference\AuthorClaims::unchanged($claim, $abstract);
                                $mine = $claim->user_id === auth()->id();
                                $field = 'reason-'.$claim->id;
                                $mark = (string) old('claim') === (string) $claim->id;
                            @endphp
                            <tr>
                                <td><strong>{{ $member?->full_name }}</strong>@if (filled($member?->institution))<br><span class="x-small x-muted">{{ $member->institution }}</span>@endif</td>
                                <td><a class="x-link" href="{{ route('admin.conference.abstracts.edit', [$conference, $abstract]) }}">{{ $abstract->title }}</a></td>
                                <td>Author {{ $claim->author_position + 1 }}: {{ $claim->author_name }}
                                    @if (! $listed)<br><span class="x-tag x-grey">Not listed in the directory: no link shows</span>@endif
                                    @if ($changed)<br><span class="x-tag x-grey">The author list changed since this claim</span>@endif
                                </td>
                                <td>{{ $claim->note }}</td>
                                <td>{{ $claim->created_at?->format('j F Y') }}</td>
                                <td>
                                    @if ($claim->isRefused())
                                        <span class="x-small">Refused: {{ $claim->refusal_reason }}</span>
                                    @elseif ($mine)
                                        <span class="x-small x-muted">This is your own claim. Another member of the conference team decides on it.</span>
                                    @else
                                        @if ($claim->isOpen())
                                            <form method="POST" action="{{ route('admin.conference.claims.confirm', [$conference, $claim->id]) }}" style="margin-bottom:.75rem">
                                                @csrf
                                                <input type="hidden" name="status" value="{{ $status }}">
                                                <button class="btn btn-primary x-btn-sm" type="submit">Confirm<span class="x-vh"> the claim of {{ $member?->full_name }}</span></button>
                                            </form>
                                        @endif
                                        <form method="POST" action="{{ route('admin.conference.claims.refuse', [$conference, $claim->id]) }}" class="x-stack" style="gap:.5rem">
                                            @csrf
                                            <input type="hidden" name="status" value="{{ $status }}">
                                            <label class="x-field" for="{{ $field }}">
                                                <span>Reason, shown to the member</span>
                                                <textarea class="x-input" id="{{ $field }}" name="reason" rows="2" maxlength="500" @if ($mark && $errors->has('reason')) aria-invalid="true" aria-describedby="{{ $field }}-err" @endif>{{ $mark ? old('reason') : '' }}</textarea>
                                                @if ($mark)<x-field-error name="reason" :id="$field" />@endif
                                            </label>
                                            <div><button class="btn btn-outline x-btn-sm" type="submit">Refuse<span class="x-vh"> the claim of {{ $member?->full_name }}</span></button></div>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
