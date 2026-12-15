<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="@yield('meta-description', 'Matching tools workspace')">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') · Matching Tools</title>
    <link rel="icon" type="image/png" href="{{ asset('images/project-logo-tpj.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/project-logo-tpj.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>document.documentElement.dataset.theme=localStorage.getItem('wom-theme')||((window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light')</script>
    @vite(['resources/css/app.css', 'resources/js/platform.js'])
</head>
<body class="platform-body">
    <header class="topbar platform-topbar">
        <a class="brand" href="{{ route('dashboard') }}" aria-label="Matching tools overview">
            <img class="brand-logo" src="{{ asset('images/project-logo-tpj.png') }}" alt="" aria-hidden="true">
            <span>Matching Tools</span>
        </a>
        <x-platform-nav />
        <div class="topbar-actions">
            <details class="account-menu">
                <summary class="account-identity" aria-label="Account options for {{ auth()->user()->name }}" title="{{ auth()->user()->name }}">
                    <span class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="account-copy">
                        <span class="account-name">{{ auth()->user()->name }}</span>
                        <span class="account-role">{{ ucfirst(auth()->user()->role) }}</span>
                    </span>
                    <svg class="account-caret" viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5"/></svg>
                </summary>
                <div class="account-dropdown">
                    <div class="account-dropdown-info">
                        <strong>{{ auth()->user()->name }}</strong>
                        <span>{{ auth()->user()->email }}</span>
                        <span class="account-role">{{ ucfirst(auth()->user()->role) }}</span>
                    </div>
                    @if (auth()->user()->role === \App\Models\User::ROLE_ADMIN)
                        <a class="account-dropdown-link" href="{{ route('admin.dashboard') }}">Admin dashboard</a>
                    @endif
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button class="account-logout" type="submit">Log out</button>
                    </form>
                </div>
            </details>
            <button class="theme-toggle" id="themeToggle" type="button" aria-label="Switch to dark mode" aria-pressed="false" title="Switch appearance">
                <svg class="theme-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3.5"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42"/></svg>
                <svg class="theme-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 15.2A8.5 8.5 0 0 1 8.8 4 8.5 8.5 0 1 0 20 15.2Z"/></svg>
                <span id="themeLabel">Dark</span>
            </button>
        </div>
    </header>

    <main class="platform-shell">
        @yield('content')
    </main>

    <footer class="site-footer platform-footer">
        <div class="site-footer-inner">
            <div class="footer-brand">
                <img class="brand-logo footer-logo" src="{{ asset('images/project-logo-tpj.png') }}" alt="" aria-hidden="true">
                <div><strong>Matching Tools</strong><span>Operational record comparison workspaces</span></div>
            </div>
            <div class="footer-details"><span class="footer-status"><i></i>Secure workspace</span></div>
        </div>
    </footer>
</body>
</html>
