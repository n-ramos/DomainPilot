<!DOCTYPE html>
<html lang="fr" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="robots" content="noindex, nofollow">
        <meta name="color-scheme" content="light dark">

        <script nonce="{{ Vite::cspNonce() }}">
            if ('{{ $appearance ?? 'system' }}' === 'system' && matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark');
        </script>
        <style nonce="{{ Vite::cspNonce() }}">html{background:#fbfcfc}html.dark{background:#141719}</style>

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icones/apple-touch-icon.png">
        <link rel="manifest" href="/manifest.json">
        <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
        <meta name="theme-color" content="#fbfcfc" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#141719" media="(prefers-color-scheme: dark)">

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ config('app.name') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
