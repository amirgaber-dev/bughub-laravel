<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('bughub::messages.page_title') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Readex+Pro:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/dist/tabler-icons.min.css">
    <style>
        html{color-scheme:light dark}body{margin:0;padding:1.5rem;background:#f3f7fb;font-family:'IBM Plex Sans Arabic','Tajawal',system-ui,sans-serif}
        @media(prefers-color-scheme:dark){html:not(.light-style):not([data-theme=light]) body{background:#07131f}}
        html.dark-style body,html[data-theme=dark] body{background:#07131f}
        .bh-standalone{max-width:1320px;margin:0 auto}
    </style>
</head>
<body>
    <div class="bh-standalone">@yield('content')</div>
</body>
</html>
