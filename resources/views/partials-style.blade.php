@once
<style>{!! \AmirGaberDev\BugHub\Support\Assets::css() !!}</style>
<script>
(function(){
  function dark(){
    var h=document.documentElement,c=h.className||'',a=function(n){return (h.getAttribute(n)||'').toLowerCase()};
    var v=[a('data-bh-theme'),a('data-bs-theme'),a('data-theme'),a('data-style')];
    if(/dark-style|layout-dark|(^|\s)dark(\s|$)/.test(c)||v.indexOf('dark')>-1)return true;
    if(/light-style|(^|\s)light(\s|$)/.test(c)||v.indexOf('light')>-1)return false;
    return window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches;
  }
  function apply(){var t=dark()?'dark':'light';document.querySelectorAll('.bh').forEach(function(e){if(e.getAttribute('data-bh-theme')!==t)e.setAttribute('data-bh-theme',t)})}
  apply();document.addEventListener('DOMContentLoaded',apply);
  new MutationObserver(apply).observe(document.documentElement,{attributes:true,attributeFilter:['class','data-theme','data-bs-theme','data-bh-theme','data-style']});
  if(window.matchMedia)matchMedia('(prefers-color-scheme: dark)').addEventListener&&matchMedia('(prefers-color-scheme: dark)').addEventListener('change',apply);
})();
</script>
@endonce
