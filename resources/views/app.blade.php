{{-- SPDX-FileCopyrightText: 2026 The DocUp contributors --}}
{{-- SPDX-License-Identifier: Apache-2.0 --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title inertia>{{ config('app.name', 'DocUp') }}</title>
    {{-- RM-313: DocUp's mark as the dashboard's tab icon, as a data: URI so it
         is a file nowhere (DocUpMark says why that matters). A credential page
         adds the installation's own favicon after it, which the browser
         prefers. --}}
    <link rel="icon" type="image/svg+xml" href="{{ \App\Branding\DocUpMark::favicon() }}">
    {{--
        🛑 §8.14.16 (D1-02): the response's CSP nonce, for the styles
        Inertia injects at runtime (its progress bar and error dialog). In the
        `nonce` attribute rather than `content`, so the browser hides its value
        from anything that reads attributes; script reads the `.nonce` property.
    --}}
    <meta property="csp-nonce" nonce="{{ Vite::cspNonce() }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @inertiaHead
</head>
<body class="h-full antialiased">
    @inertia
</body>
</html>
