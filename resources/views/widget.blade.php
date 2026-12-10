@if($show)
{{-- the report button, this one or the layout's own, is only for the browsers a tester activated from their invite: the SDK says so --}}
<style @if($nonce) nonce="{{ $nonce }}" @endif>[data-bughub-open]:not([data-bughub-enabled=true]){display:none!important}</style>
@if($button)
<button type="button" class="bughub-widget-button" data-bughub-open title="{{ $label }}">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2l1.9 1.9M16 2l-1.9 1.9M9 7.1V6a3 3 0 0 1 6 0v1.1"/><rect x="6" y="7" width="12" height="14" rx="6"/><path d="M12 11v6M3 13h3M18 13h3M4 7l2.5 2M20 7l-2.5 2M4 20l2.6-2M20 20l-2.6-2"/></svg>
    <span>{{ $label }}</span>
</button>
{{-- no style attribute: a strict CSP (style-src with a nonce) refuses those, the nonce'd <style> is allowed --}}
<style @if($nonce) nonce="{{ $nonce }}" @endif>.bughub-widget-button{position:relative;display:inline-flex;align-items:center;gap:6px;border:var(--bughub-widget-border,1px solid rgba(128,128,128,.4));background:transparent;color:var(--bughub-widget-color,inherit);border-radius:8px;padding:6px 12px;font:inherit;font-weight:var(--bughub-widget-weight,inherit);opacity:1;cursor:pointer}.bughub-widget-button[data-bughub-count]::after{content:attr(data-bughub-count);position:absolute;top:-6px;inset-inline-end:-6px;min-width:18px;height:18px;padding:0 5px;border-radius:9px;background:#e53935;color:#fff;font-size:11px;font-weight:700;line-height:18px;text-align:center}</style>
@endif
<script @if($nonce) nonce="{{ $nonce }}" @endif>window.BugHubConfig = {!! json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!};</script>
<script src="{{ $script }}" defer @if($nonce) nonce="{{ $nonce }}" @endif></script>
@endif
