<nav class="platform-nav" aria-label="Matching tools">
    <a class="platform-nav-link {{ request()->routeIs('dashboard') ? 'is-active' : '' }}" href="{{ route('dashboard') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif>Overview</a>
    <a class="platform-nav-link {{ request()->routeIs('work-order-matcher*') ? 'is-active' : '' }}" href="{{ route('work-order-matcher.index') }}" @if (request()->routeIs('work-order-matcher*')) aria-current="page" @endif>Work Order Matcher</a>
    <a class="platform-nav-link {{ request()->routeIs('acceptance-matcher') ? 'is-active' : '' }}" href="{{ route('acceptance-matcher') }}" @if (request()->routeIs('acceptance-matcher')) aria-current="page" @endif>Acceptance Matcher</a>
</nav>
