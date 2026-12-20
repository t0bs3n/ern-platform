{{-- One headline of the editor's check (R6-04). Outside text only through {{ }}; the link only when safeUrl() says it is safe. --}}
@php($link = $item->safeUrl())
<li class="x-item">
    <div class="x-item-row x-admrow">
        <div class="x-item-main">
            <span class="x-item-meta">{{ $item->source?->name }} · {{ $item->published_at?->format('j F Y') }}</span>
            <span class="x-item-title" style="font-size:.9375rem">{{ $item->title }}</span>
            @if ($item->category)
                <span class="x-tag x-grey">{{ $item->category }}</span>
            @endif
            @if ($link)
                <a class="x-link" href="{{ $link }}" target="_blank" rel="noopener noreferrer">Open at the source <x-icon name="ext" /><span class="x-vh"> (opens in a new tab)</span></a>
            @elseif ($mode === 'waiting')
                <small>The link does not lead to this source's website. Leave it out.</small>
            @endif
        </div>
        <div class="x-row">
            @if ($mode === 'shown')
                <form method="POST" action="{{ route('admin.content.press.take-down', $item->id) }}">
                    @csrf
                    <input type="hidden" name="source" value="{{ $sourceId }}">
                    <button class="btn btn-outline x-btn-sm" type="submit">Take down<span class="x-vh">: {{ $item->title }}</span></button>
                </form>
            @else
                @if ($link)
                    <form method="POST" action="{{ route('admin.content.press.show', $item->id) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $sourceId }}">
                        <button class="btn btn-primary x-btn-sm" type="submit">Show to members<span class="x-vh">: {{ $item->title }}</span></button>
                    </form>
                @endif
                @if ($mode === 'waiting')
                    <form method="POST" action="{{ route('admin.content.press.leave-out', $item->id) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $sourceId }}">
                        <button class="btn btn-outline x-btn-sm" type="submit">Leave out<span class="x-vh">: {{ $item->title }}</span></button>
                    </form>
                @endif
            @endif
        </div>
    </div>
</li>
