@extends('admin.layout')

@section('title', 'Admin dashboard')

@section('content')
    <div class="admin-heading">
        <div>
            <p class="eyebrow">Administration</p>
            <h1>Admin dashboard</h1>
            <p>Manage account access for the Work Order Matcher.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('admin.users.index') }}">Manage user accounts</a>
    </div>
    <section class="admin-metrics" aria-label="Account overview">
        <article class="admin-metric">
            <span>Total accounts</span>
            <strong>{{ $totalUsers }}</strong>
        </article>
        <article class="admin-metric">
            <span>Active accounts</span>
            <strong>{{ $activeUsers }}</strong>
        </article>
        <article class="admin-metric">
            <span>Active administrators</span>
            <strong>{{ $activeAdmins }}</strong>
        </article>
    </section>
@endsection
