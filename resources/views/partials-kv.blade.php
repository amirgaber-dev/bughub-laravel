<dl class="kv {{ !empty($nested) ? 'kv--nested' : '' }}">
@foreach($data as $k => $v)
    @php($complex = is_array($v) && $v !== [] && (! array_is_list($v) || collect($v)->contains(fn ($i) => is_array($i))))
    <dt class="{{ $complex ? 'kv-complex' : '' }}">{{ $k }}</dt>
    <dd class="{{ $complex ? 'kv-complex' : '' }}">
    @if(is_array($v) && $v !== [])
        @if(array_is_list($v) && collect($v)->contains(fn ($i) => is_array($i)))
            <div class="kv-items">
            @foreach($v as $i => $item)
                <div class="kv-item"><span class="kv-idx">#{{ $i + 1 }}</span>
                @if(is_array($item) && $item !== [])
                    @include('bughub::partials-kv', ['data' => $item, 'nested' => true])
                @else
                    {{ is_array($item) ? '—' : ($item === null || $item === '' ? '—' : $item) }}
                @endif
                </div>
            @endforeach
            </div>
        @elseif(array_is_list($v))
            {{ collect($v)->map(fn ($i) => is_bool($i) ? ($i ? 'true' : 'false') : ($i === null || $i === '' ? '—' : $i))->implode(', ') }}
        @else
            @include('bughub::partials-kv', ['data' => $v, 'nested' => true])
        @endif
    @elseif(is_array($v))
        —
    @elseif(is_bool($v))
        {{ $v ? 'true' : 'false' }}
    @else
        {{ $v === null || $v === '' ? '—' : $v }}
    @endif
    </dd>
@endforeach
</dl>
