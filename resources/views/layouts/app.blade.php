<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Irsaf Komputer') }} - {{ $title ?? 'Dashboard' }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased bg-slate-50">
        <div class="min-h-screen flex items-stretch" x-data="{ sidebarOpen: false }">
            @include('layouts.navigation')

            <!-- Main content area -->
            <div class="flex-1 flex flex-col min-w-0 bg-gradient-to-br from-slate-50 via-white to-indigo-50/30">
                <!-- Top bar / Header -->
                <header class="sticky top-0 z-40 flex items-center gap-4 sm:gap-6 h-16 px-4 sm:px-6 lg:px-8 bg-white/80 backdrop-blur-xl border-b border-slate-200/60 shadow-sm" style="overflow: visible;">
                    <!-- Mobile menu button -->
                    <button @click="sidebarOpen = !sidebarOpen" type="button" class="inline-flex items-center justify-center p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 lg:hidden focus:outline-none focus:ring-2 focus:ring-indigo-500/20 transition-all duration-200 shrink-0">
                        <span class="sr-only">Buka menu</span>
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                    </button>

                    <!-- Page heading -->
                    <div class="flex-1 flex items-center min-w-0">
                        @isset($header)
                            <div class="w-full min-w-0 pr-2">
                                {{ $header }}
                            </div>
                        @endisset
                    </div>

                    <!-- Notifications + user -->
                    <div class="flex items-center gap-3 sm:gap-4 shrink-0 pl-1" style="overflow: visible;">
                        @php
                            $deviceRequestPending = (Auth::user()?->isStrictSuperAdmin() && \Illuminate\Support\Facades\Route::has('device-requests.index'))
                                ? \App\Models\DeviceRegistrationRequest::pendingCount()
                                : 0;
                        @endphp
                        @if ($deviceRequestPending > 0)
                            <a href="{{ route('device-requests.index') }}" class="relative inline-flex items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-100">
                                {{ __('Perangkat') }}
                                <span style="min-width:18px; height:18px; padding:0 5px; border-radius:999px; background:#ef4444; color:#fff; font-size:10px; font-weight:700; line-height:18px; text-align:center;">{{ $deviceRequestPending > 99 ? '99+' : $deviceRequestPending }}</span>
                            </a>
                        @endif
                        <x-authorization-bell />
                        <x-dropdown align="right" width="48">
                            <x-slot name="trigger">
                                <button class="inline-flex items-center gap-2 px-3 py-2 rounded-xl text-sm font-medium text-slate-700 bg-slate-50 hover:bg-slate-100 border border-slate-200/60 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 transition-all duration-200">
                                    <span class="flex items-center justify-center w-8 h-8 rounded-lg bg-gradient-to-br from-indigo-500 to-indigo-600 text-white text-xs font-bold">
                                        {{ strtoupper(substr(Auth::user()->name, 0, 2)) }}
                                    </span>
                                    <span class="hidden sm:inline">{{ Auth::user()->name }}</span>
                                    <svg class="h-4 w-4 text-slate-400" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                    </svg>
                                </button>
                            </x-slot>

                            <x-slot name="content">
                                <x-dropdown-link :href="route('profile.edit')">
                                    {{ __('Profile') }}
                                </x-dropdown-link>

                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <x-dropdown-link :href="route('logout')"
                                            onclick="event.preventDefault();
                                                        this.closest('form').submit();">
                                        {{ __('Log Out') }}
                                    </x-dropdown-link>
                                </form>
                            </x-slot>
                        </x-dropdown>
                    </div>
                </header>

                <!-- Page Content -->
                <main class="flex-1">
                    <div class="py-6 px-4 sm:px-6 lg:px-8">
                        {{ $slot }}
                    </div>
                </main>
            </div>

            <!-- Mobile sidebar overlay -->
            <div x-show="sidebarOpen"
             x-transition:enter="transition-opacity ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition-opacity ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             @click="sidebarOpen = false"
             class="fixed inset-0 z-40 bg-slate-900/60 backdrop-blur-sm lg:hidden"
             style="display: none;">
            </div>
        </div>

        {{-- Modal halaman: di luar wrapper sidebar agar tidak tertutup z-index sidebar --}}
        @stack('modals')

        @php
            $authNotifyUser = auth()->user();
            $authNotifyCan = $authNotifyUser
                && \Illuminate\Support\Facades\Route::has('authorizations.index')
                && \Illuminate\Support\Facades\Schema::hasTable('authorization_requests')
                && app(\App\Services\AuthorizationService::class)->canOpenQueue($authNotifyUser);
            $webPush = app(\App\Services\WebPushService::class);
        @endphp
        @if ($authNotifyCan)
            <script id="authorization-notify-config" type="application/json">
                {!! json_encode([
                    'canNotify' => true,
                    'enabled' => $webPush->enabled(),
                    'vapidPublicKey' => $webPush->publicKey(),
                    'feedUrl' => route('authorizations.pending-feed'),
                    'storeUrl' => route('push.subscriptions.store'),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}
            </script>
        @endif

        <!-- SweetAlert2 for beautiful alerts -->
        <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
        @php
            $appFlashErrors = $errors->any() ? $errors->all() : [];
            $appFlashError = session('error');
            $appFlashSuccess = session('success');
            $appFlashWarning = session('warning');
        @endphp
        @if ($appFlashError || $appFlashSuccess || $appFlashWarning || count($appFlashErrors) > 0)
            <script id="app-flash-messages" type="application/json">
                {!! json_encode([
                    'error' => $appFlashError ? (string) $appFlashError : null,
                    'success' => $appFlashSuccess ? (string) $appFlashSuccess : null,
                    'warning' => $appFlashWarning ? (string) $appFlashWarning : null,
                    'validation' => array_values(array_unique(array_map('strval', $appFlashErrors))),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
            </script>
        @endif
        <script src="{{ asset('js/app-swal.js') }}?v=2"></script>
        @if ($authNotifyCan)
            <script src="{{ asset('js/authorization-notify.js') }}?v=1" defer></script>
        @endif
        @stack('scripts')
    </body>
</html>
