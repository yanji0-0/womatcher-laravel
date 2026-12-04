<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Administration') · Work Order Matcher</title>
    <link rel="icon" type="image/png" href="{{ asset('images/aviation-maintenance-logo.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css'])
</head>
<body class="admin-page">
    <header class="admin-topbar">
        <a class="brand" href="{{ route('admin.dashboard') }}">
            <img class="brand-logo" src="{{ asset('images/aviation-maintenance-logo.png') }}" alt="">
            <span>Work Order Matcher</span>
        </a>
        <nav class="admin-nav" aria-label="Administration">
            <a href="{{ route('admin.dashboard') }}">Admin dashboard</a>
            <a href="{{ route('admin.users.index') }}">User accounts</a>
            <a href="{{ route('work-order-matcher') }}">Matcher</a>
        </nav>
        <div class="admin-account">
            <span>{{ auth()->user()->name }} · Admin</span>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn btn-secondary btn-compact" type="submit">Log out</button>
            </form>
        </div>
    </header>
    <main class="admin-shell">
        @if (session('status'))
            <p class="admin-notice" role="status">{{ session('status') }}</p>
        @endif
        @yield('content')
    </main>
</body>
</html>
