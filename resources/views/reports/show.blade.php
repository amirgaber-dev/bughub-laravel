@extends($layout)
@section($section)
@include('bughub::partials-style')
@php($m = fn ($k) => __('bughub::messages.'.$k))
@php($L = \AmirGaberDev\BugHub\Support\Labels::class)
@php($report = $report ? array_merge(['title'=>'','priority'=>null,'part'=>null,'app'=>null,'platform'=>null,'app_build'=>null,'files'=>[],'messages'=>[],'status'=>'open','reporter'=>[]], $report) : null)
<div class="bh" dir="{{ $L::dir() }}">
    @if(session('bughub_ok'))<div class="alert alert-success">{{ session('bughub_ok') }}</div>@endif
    @if(session('bughub_error') || $error)<div class="alert alert-danger">{{ session('bughub_error') ?: __('bughub::messages.hub_error', ['message' => $error]) }}</div>@endif
    @if(!$report)
        <a href="{{ route(\AmirGaberDev\BugHub\BugHub::pageRoute('index')) }}" class="cp-btn cp-btn--ghost"><i class="ti ti-arrow-back-up"></i>{{ $m('back') }}</a>
    @else
    @php($tone = ['open'=>'danger','awaiting'=>'brand','fixed'=>'warning','closed'=>'success'][$report['status']] ?? 'muted')
    @php($ptone = ['urgent'=>'danger','normal'=>'muted','improvement'=>'brand'][$report['priority'] ?? ''] ?? 'muted')
    @php($pfIcon = ['android'=>'ti-brand-android','ios'=>'ti-brand-apple','web'=>'ti-world'][$report['platform'] ?? ''] ?? 'ti-device-mobile')
    <div class="cp-card cp-profile mb-3 br-head">
        <div class="cp-profile__cover br-head__cover"></div>
        <div class="cp-profile__body">
            <div class="cp-profile__avatar br-head__icon"><i class="ti ti-bug"></i></div>
            <div class="cp-profile__info">
                <h4 class="cp-profile__name"><span class="cp-mono text-muted">#{{ $report['id'] }}</span> {{ $report['title'] }}</h4>
                <div class="cp-profile__meta">
                    @if($report['app'])<span><i class="ti ti-apps"></i>{{ $L::of('app_names', $report['app']) }}</span>@endif
                    @if($report['platform'])<span><i class="ti {{ $pfIcon }}"></i><span dir="ltr">{{ $L::of('platform_names', $report['platform']) }}</span></span>@endif
                    @if($report['app_build'])<span><i class="ti ti-versions"></i><span class="cp-mono">{{ $report['app_build'] }}</span></span>@endif
                    @if(!empty($report['created_at']))<span><i class="ti ti-clock"></i><span class="cp-mono">{{ \Carbon\Carbon::parse($report['created_at'])->format('Y-m-d H:i') }}</span></span>@endif
                    <span><i class="ti ti-user"></i>{{ trim(($report['reporter']['name'] ?? '—').' '.($report['reporter']['phone'] ?? '')) }}</span>
                </div>
                <div class="cp-profile__chips">
                    <span class="cp-badge cp-badge--{{ $tone }}"><i class="ti ti-flag"></i>{{ $L::of('statuses', $report['status']) }}</span>
                    @if($report['priority'])<span class="cp-badge cp-badge--{{ $ptone }}"><i class="ti ti-alert-triangle"></i>{{ $L::of('priority_names', $report['priority']) }}</span>@endif
                    @if($report['part'])<span class="cp-badge cp-badge--brand"><i class="ti ti-folder"></i>{{ $report['part_label'] ?? $L::of('part_names', $report['part']) }}</span>@endif
                </div>
            </div>
            <div class="cp-profile__actions">
                <a href="{{ route(\AmirGaberDev\BugHub\BugHub::pageRoute('index')) }}" class="cp-btn cp-btn--ghost br-head__back"><i class="ti ti-arrow-back-up"></i>{{ $m('back') }}</a>
            </div>
        </div>
    </div>

    <div class="bh-cols">
      <div>
        <div class="cp-card">
            <div class="cp-card__head"><h6 class="cp-card__title"><span class="cp-card__title-icon"><i class="ti ti-bug"></i></span>{{ $m('problem') }}</h6></div>
            <div class="cp-card__body"><div class="br-texts">
            @foreach(['steps','expected','actual'] as $f)
                @if(!empty($report[$f]))<div class="br-text br-text--{{ $f }}"><div class="br-text__label">{{ $m($f) }}</div><div class="br-text__body">{{ $report[$f] }}</div></div>@endif
            @endforeach
            </div></div>
        </div>

        @if(!empty($report['files']))
        <div class="cp-card">
            <div class="cp-card__head"><h6 class="cp-card__title"><span class="cp-card__title-icon"><i class="ti ti-photo"></i></span>{{ $m('evidence') }}</h6></div>
            <div class="cp-card__body"><div class="br-gallery">
            @foreach($report['files'] as $f)
                @php($u = $hub->absolute($f['url'] ?? null))
                @if(str_starts_with($f['mime'] ?? '', 'image/'))<figure class="br-tile"><a href="{{ $u }}" target="_blank"><img class="br-tile__media" src="{{ $u }}" alt="{{ $f['name'] ?? '' }}"></a></figure>
                @elseif(str_starts_with($f['mime'] ?? '', 'video/'))<figure class="br-tile br-tile--video"><video class="br-tile__media" src="{{ $u }}" controls></video></figure>
                @else<figure class="br-tile"><figcaption class="br-tile__cap"><a href="{{ $u }}" target="_blank">{{ $f['name'] ?? 'file' }}</a></figcaption></figure>@endif
            @endforeach
            </div></div>
        </div>
        @endif

        @php($e = $report['enrichment'] ?? null)
        <div class="cp-card">
            <div class="cp-card__head"><h6 class="cp-card__title"><span class="cp-card__title-icon"><i class="ti ti-terminal-2"></i></span>{{ $m('server_logs') }}</h6></div>
            <div class="cp-card__body">
            @if($e)
                @if(!empty($e['server_logs']))<pre>{{ is_string($e['server_logs']) ? $e['server_logs'] : json_encode($e['server_logs'], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</pre>@endif
                @if(!empty($e['pushes']))<h6 class="bh-section-gap mb-2">{{ $m('pushes') }}</h6>@include('bughub::partials-pushes', ['rows' => $e['pushes']])@endif
                @if(!empty($e['snapshots']))<h6 class="bh-section-gap mb-2">{{ $m('snapshots') }}</h6>@include('bughub::partials-kv', ['data' => $e['snapshots']])@endif
                @if(!empty($e['other_party']))
                    @php($op = $e['other_party'])
                    <h6 class="bh-section-gap mb-2">{{ $m('other_party') }}</h6>@include('bughub::partials-kv', ['data' => collect($op)->except('pushes')->all()])
                    @if(!empty($op['pushes']))<h6 class="bh-section-gap mb-2">{{ $m('other_pushes') }}</h6>@include('bughub::partials-pushes', ['rows' => $op['pushes']])@endif
                @endif
                <details class="rawjson"><summary>{{ $m('show_json') }}</summary><pre>{{ json_encode($e, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</pre></details>
            @else
                <span class="text-muted">{{ $m('no_enrichment') }}</span>
            @endif
            </div>
        </div>
      </div>

      <div>
        <div class="cp-card">
            <div class="cp-card__head"><h6 class="cp-card__title"><span class="cp-card__title-icon"><i class="ti ti-messages"></i></span>{{ $m('conversation') }}</h6></div>
            <div class="cp-card__body">
            @foreach($report['messages'] as $msg)
                <div class="msg"><small>{{ ($msg['admin'] ?? null) ?: ($msg['author'] ?? '') }} · {{ !empty($msg['created_at']) ? \Carbon\Carbon::parse($msg['created_at'])->format('Y-m-d H:i') : '' }}</small><div>{!! nl2br(e($msg['body'] ?? '')) !!}</div></div>
            @endforeach
            <form method="post" class="bh-stack" action="{{ route(\AmirGaberDev\BugHub\BugHub::pageRoute('reply'), $report['id']) }}">@csrf
                <textarea name="body" class="form-control" placeholder="{{ $m('reply_placeholder') }}" required></textarea>
                <div><button type="submit" class="btn btn-primary"><i class="ti ti-send"></i>{{ $m('send') }}</button></div>
            </form>
            </div>
        </div>
        <div class="cp-card" id="brStatusForm">
            <div class="cp-card__head"><h6 class="cp-card__title"><span class="cp-card__title-icon"><i class="ti ti-flag"></i></span>{{ $m('change_status') }}</h6></div>
            <div class="cp-card__body">
            <form method="post" class="bh-stack" action="{{ route(\AmirGaberDev\BugHub\BugHub::pageRoute('status'), $report['id']) }}">@csrf
                <select name="status" class="form-select">@foreach(['open','awaiting','fixed','closed'] as $s)<option value="{{ $s }}" @selected($report['status']===$s)>{{ $L::of('statuses', $s) }}</option>@endforeach</select>
                <input name="reason" class="form-control" placeholder="{{ $m('reason') }}">
                <div><button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy"></i>{{ $m('save') }}</button></div>
            </form>
            </div>
        </div>
      </div>
    </div>
    @endif
</div>
@endsection
