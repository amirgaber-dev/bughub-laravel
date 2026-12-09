<div class="table-responsive"><table class="table pushes">
    <thead><tr>@foreach(['time','type','platform','result','error','http_code'] as $c)<th>{{ __('bughub::messages.push_cols.'.$c) }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($rows as $p)
        @php($failed = ($p['result'] ?? '') === 'failed')
        <tr class="{{ $failed ? 'failed' : '' }}">
            <td>{{ !empty($p['at']) ? \Carbon\Carbon::parse($p['at'])->format('Y-m-d H:i:s') : '—' }}</td>
            <td>{{ $p['type'] ?? '—' }}</td>
            <td>{{ \AmirGaberDev\BugHub\Support\Labels::of('platform_names', $p['platform'] ?? null) }}</td>
            <td><span class="res {{ $failed ? 'bad' : 'good' }}">{{ $failed ? __('bughub::messages.push_cols.failed') : __('bughub::messages.push_cols.sent') }}</span></td>
            <td>{{ $p['error'] ?? '—' }}</td>
            <td>{{ $p['http_code'] ?? '—' }}</td>
        </tr>
    @endforeach
    </tbody>
</table></div>
