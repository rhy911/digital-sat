@props([
    'user',
    'title' => 'DFET SAT',
    'bodyClass' => 'antialiased',
    'cancelRoute' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }}</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <x-head.favicons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    @stack('styles')
    {{ $head ?? '' }}
</head>

<body class="{{ $bodyClass }} product-ui">
    <x-ui.loading-screen :cancel-route="$cancelRoute" />

    {{ $slot }}

    @livewireScripts
    @stack('scripts')
    {{ $scripts ?? '' }}
    <script>
        function initStudentHeader() {
            const logoutForm = document.getElementById('header-logout-form');
            if (typeof window.initAjaxLogout === 'function') {
                window.initAjaxLogout({
                    formEl: logoutForm,
                    redirectTo: '/signin',
                    tokenStorageKey: 'api_token'
                });
            }
        }

        document.addEventListener('DOMContentLoaded', initStudentHeader);
        document.addEventListener('livewire:navigated', initStudentHeader);
    </script>
</body>

</html>
