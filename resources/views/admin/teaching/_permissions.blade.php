{{-- The permissions of the speaker (R3-05): their own form, outside the draft. A change takes effect at once and is not versioned. --}}
@php
    use App\Teaching\PermissionTexts;
    use App\Teaching\UnitDraft;
    use App\Teaching\UnitPermissions;

    $zone = UnitDraft::TIMEZONE;
    $givenAt = $unit->permissions_at?->copy()->setTimezone($zone);
    // The lecture team cannot give back what the speaker withdrew online: the boxes that are off stay off.
    $locked = $unit->permission_withdrawn_at !== null && ! $isAdmin;
    $failed = old('permissions_stamp') !== null;
    $oldStamp = old('permissions_stamp', $permissionStamp);
    $oldStamp = is_string($oldStamp) ? $oldStamp : $permissionStamp;
@endphp
<form class="x-card x-stack" id="permissions" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.units.permissions', $unit) }}">
    @csrf
    @method('PUT')
    <input type="hidden" name="permissions_stamp" value="{{ $oldStamp }}">
    <fieldset class="x-fieldset">
        <legend>Permissions of the speaker</legend>
        <p class="x-small x-muted" style="margin:0">The speaker is told:</p>
        <ul class="x-small x-muted" style="margin:0 0 .5rem">
            <li>{{ PermissionTexts::NOT_CALLED_BACK }}</li>
            @foreach (PermissionTexts::EFFECTS as $sentence)<li>{{ $sentence }}</li>@endforeach
        </ul>
        @foreach (PermissionTexts::LABELS as $name => $label)
            @php
                $on = $failed ? old($name) === '1' : (bool) $unit->{$name};
                $error = $errors->first($name);
            @endphp
            <label class="x-check" for="f-{{ $name }}"><input type="checkbox" id="f-{{ $name }}" name="{{ $name }}" value="1" @checked($on) @disabled($locked && ! $unit->{$name}) @if ($error) aria-invalid="true" aria-describedby="f-{{ $name }}-err" @endif><span>{{ $label }}</span></label>
            <x-field-error :name="$name" :id="'f-'.$name" />
        @endforeach

        <p class="x-small x-muted" style="margin:0">
            @if ($unit->permissions_source === 'online' && $givenAt)
                Given by the speaker in My lectures on {{ $givenAt->format('j F Y') }}.
            @elseif ($unit->permissions_source === 'paper' && $givenAt)
                Given on paper, dated {{ $givenAt->format('j F Y') }}.
            @else
                No permission recorded yet.
            @endif
        </p>
        @if ($unit->permission_withdrawn_at !== null)
            <p class="x-small" style="margin:0">{{ UnitPermissions::WITHDRAWN }}</p>
        @endif
    </fieldset>

    @unless ($locked)
        <x-field name="permissions_paper_date" label="Given on paper: date on the paper" type="date" style="max-width:12rem" :value="old('permissions_paper_date')" help="Needed when you give a permission. Keep the paper outside the platform." />
    @endunless

    <x-field-error name="permissions" id="permissions-general" target="permissions" />
    <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Save the permissions</button></div>
    <p class="x-small x-muted" style="margin:0">A change takes effect at once. It is not part of the draft. Without the permission for the recording, the unit is offline.</p>
</form>
