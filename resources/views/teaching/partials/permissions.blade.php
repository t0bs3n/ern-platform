{{-- The speaker's permissions on "My lectures" (R3-22). The wording of the three boxes and the line above them waits for
     the board's approval in R3-27. On the private link the form has no address of its own: it posts to the page's own
     address, so the token appears in no link and no form. --}}
@php
    use App\Teaching\PermissionTexts;
    use App\Teaching\SpeakerPermissions;

    $bag = 'permissions'.$proposal->id;
    $given = $proposal->permissions_at?->copy()->setTimezone($zone);
    $holds = SpeakerPermissions::holdsPermission($proposal);
    // After a validation error the ticks of this card come back; after a refusal or a stale form the page shows what is stored.
    $retry = (int) session('permissions_card') === (int) $proposal->id;
    $fields = ['permission_recording' => 'perm_recording', 'permission_slides_share' => 'perm_slides_share', 'permission_slides_adapt' => 'perm_slides_adapt'];
    $ids = ['perm_recording' => 'recording', 'perm_slides_share' => 'share', 'perm_slides_adapt' => 'adapt'];
@endphp
<form method="POST" id="permissions-{{ $proposal->id }}" @unless ($own) action="{{ route('teaching.my-lectures.permissions', $proposal->id) }}" @endunless class="x-form" style="margin-top:1.25rem" novalidate>
    @csrf
    @if ($own)<input type="hidden" name="do" value="permissions">@endif
    <input type="hidden" name="perm_stamp" value="{{ SpeakerPermissions::fingerprint($proposal) }}">
    <fieldset class="x-fieldset">
        <legend>Permissions</legend>
        <p class="x-small x-muted" style="margin:0 0 .5rem">{{ PermissionTexts::NOT_CALLED_BACK }}</p>
        <ul class="x-small x-muted" style="margin:0 0 .5rem">
            @foreach (PermissionTexts::EFFECTS as $sentence)<li>{{ $sentence }}</li>@endforeach
        </ul>
        @foreach (PermissionTexts::LABELS as $column => $label)
            @php
                $name = $fields[$column];
                $on = $retry ? old($name) === '1' : (bool) $proposal->{$name};
                $error = $errors->getBag($bag)->first($name);
                $box = 'perm-'.$proposal->id.'-'.$ids[$name];
            @endphp
            <label class="x-check" for="{{ $box }}"><input type="checkbox" id="{{ $box }}" name="{{ $name }}" value="1" @checked($on) @if ($error) aria-invalid="true" aria-describedby="{{ $box }}-err" @endif><span>{{ $label }}</span></label>
            <x-field-error :name="$name" :id="$box" :bag="$bag" />
        @endforeach
        <x-field-error name="permissions" :id="'perm-'.$proposal->id.'-note'" :target="'perm-'.$proposal->id.'-recording'" :bag="$bag" />
        <x-field-error name="perm_stamp" :id="'perm-'.$proposal->id.'-stamp'" :target="'perm-'.$proposal->id.'-recording'" :bag="$bag" />
    </fieldset>
    @if ($holds && $given)
        <p class="x-small" style="margin:0">You gave these permissions on {{ $given->format('j F Y') }}.</p>
    @endif
    <div><button class="btn btn-primary x-btn-sm" type="submit">{{ $proposal->permissions_at === null ? 'Give these permissions' : 'Save my permissions' }}</button></div>
</form>
