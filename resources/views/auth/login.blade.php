<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Sign in to Work Order Matcher">
    <title>Sign in · Work Order Matcher</title>
    <link rel="icon" type="image/png" href="{{ asset('images/project-logo-tpj.png') }}">
    @vite(['resources/css/app.css', 'resources/js/auth.js'])
</head>
<body class="auth-page" style="--auth-background-image: url('{{ asset('images/womatcher-bg.png') }}')">
    <main class="auth-card">
        <a class="auth-brand" href="{{ route('login') }}">
            <img class="brand-logo" src="{{ asset('images/project-logo-tpj.png') }}" alt="">
            <span>Work Order Matcher</span>
        </a>
        <div class="auth-heading">
            <p class="eyebrow">Secure workspace</p>
            <h1>Sign in</h1>
            <p>Use your Work Order Matcher account to continue.</p>
        </div>
        <form class="auth-form" method="POST" action="{{ route('login.store') }}">
            @csrf
            <div class="auth-field">
                <label for="email">Email address</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    value="{{ old('email') }}"
                    autocomplete="username"
                    inputmode="email"
                    maxlength="255"
                    required
                    autofocus
                    @if ($errors->has('email')) aria-invalid="true" aria-describedby="email-error" @endif
                >
                @error('email')
                    <p class="auth-error" id="email-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="auth-field">
                <label for="password">Password</label>
                <div class="auth-password-field">
                    <input
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="current-password"
                        required
                    >
                    <button
                        class="auth-password-toggle"
                        type="button"
                        data-password-toggle
                        aria-controls="password"
                        aria-pressed="false"
                    >Show</button>
                </div>
            </div>
            <button class="btn btn-primary auth-submit" type="submit">Sign in</button>
        </form>
        <p class="auth-footnote">Account access is managed by your administrator.</p>
    </main>
</body>
</html>
