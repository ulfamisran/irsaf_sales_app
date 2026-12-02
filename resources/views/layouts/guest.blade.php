<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Irsaf Komputer') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        @php($wide = $attributes->has('wide'))
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-gray-100">
            <div class="w-full {{ $wide ? 'sm:max-w-xl' : 'sm:max-w-md' }} px-6">
                <a href="/">
                    <x-application-logo class="w-full h-auto mx-auto fill-current text-indigo-600" />
                </a>
            </div>

            <div class="w-full {{ $wide ? 'sm:max-w-3xl mt-4 px-8 py-8 sm:px-12 sm:py-10' : 'sm:max-w-md mt-1 px-6 py-4' }} bg-white shadow-md overflow-hidden sm:rounded-lg">
                {{ $slot }}
            </div>
        </div>
    </body>
</html>
