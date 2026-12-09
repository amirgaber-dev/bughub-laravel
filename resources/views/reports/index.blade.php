@extends($layout)
@section($section)
@include('bughub::partials-style')
@php($L = \AmirGaberDev\BugHub\Support\Labels::class)
<div class="bh" dir="{{ $L::dir() }}">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h4 class="mb-1"><i class="ti ti-bug me-1"></i>{{ __('bughub::messages.page_title') }}</h4>
            <small class="text-muted">{{ __('bughub::messages.page_subtitle') }}</small>
        </div>
    </div>
    @if($error)<div class="alert alert-danger">{{ __('bughub::messages.hub_error', ['message' => $error]) }}</div>@endif
    <div class="card"><div class="card-body">
        <form method="get" class="bh-filters">
            <div class="c4"><select name="status" class="form-select" aria-label="{{ __('bughub::messages.status') }}">
                <option value="">{{ __('bughub::messages.status') }}: {{ __('bughub::messages.all') }}</option>
                @foreach(['open','awaiting','fixed','closed'] as $s)
                    <option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ $L::of('statuses', $s) }}</option>
                @endforeach
            </select></div>
            <div class="c4"><select name="part" class="form-select" aria-label="{{ __('bughub::messages.part') }}">
                <option value="">{{ __('bughub::messages.part') }}: {{ __('bughub::messages.all') }}</option>
                @foreach($parts as $p)
                    <option value="{{ $p }}" @selected(($filters['part'] ?? '') === $p)>{{ $L::of('part_names', $p) }}</option>
                @endforeach
            </select></div>
            <div class="c2"><button type="submit" class="btn btn-primary w-100"><i class="ti ti-filter"></i>{{ __('bughub::messages.filter') }}</button></div>
        </form>
    </div></div>
    <div class="card">
        <div class="table-responsive"><table class="table table-hover">
            <thead><tr><th>{{ __('bughub::messages.id') }}</th><th>{{ __('bughub::messages.title') }}</th><th>{{ __('bughub::messages.status') }}</th><th>{{ __('bughub::messages.part') }}</th><th>{{ __('bughub::messages.app') }}</th><th>{{ __('bughub::messages.created_at') }}</th></tr></thead>
            <tbody>
            @forelse($reports as $r)
                @php($st = $r['status'] ?? 'open')
                <tr>
                    <td dir="ltr" class="text-end">#{{ $r['id'] }}</td>
                    <td><a class="fw-semibold" href="{{ route(\AmirGaberDev\BugHub\BugHub::pageRoute('show'), $r['id']) }}">{{ $r['title'] }}</a></td>
                    <td><span class="badge bg-label-{{ ['open'=>'danger','awaiting'=>'primary','fixed'=>'info','closed'=>'success'][$st] ?? 'secondary' }}">{{ $L::of('statuses', $st) }}</span></td>
                    <td>{{ $r['part_label'] ?? $L::of('part_names', $r['part'] ?? null) }}</td>
                    <td>{{ $L::app($r['app'] ?? null, $r['platform'] ?? null) }}</td>
                    <td class="text-nowrap" dir="ltr">{{ !empty($r['created_at']) ? \Carbon\Carbon::parse($r['created_at'])->format('Y-m-d H:i') : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="table-empty"><i class="ti ti-bug d-block mb-2" style="font-size:2rem"></i><h6 class="mb-1">{{ __('bughub::messages.empty') }}</h6></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
</div>
@endsection
