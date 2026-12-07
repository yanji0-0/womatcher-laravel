@extends('admin.layout')

@php
    $editing = isset($user);
@endphp

@section('title', $editing ? 'Edit account' : 'Create account')

@section('content')
    <div class="admin-heading">
        <div>
            <p class="eyebrow">Administration · User accounts</p>
            <h1>{{ $editing ? 'Edit account' : 'Create account' }}</h1>
            <p>{{ $editing ? 'Update account details, role, or access status.' : 'Create an account for a Work Order Matcher user.' }}</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('admin.users.index') }}">Back to accounts</a>
    </div>
    <form
        class="admin-form"
        method="POST"
        action="{{ $editing ? route('admin.users.update', $user) : route('admin.users.store') }}"
    >
        @csrf
        @if ($editing)
            @method('PUT')
        @endif
        @if ($errors->any())
            <div class="admin-validation" role="alert">
                <p>Please correct the following:</p>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <div class="admin-form-grid">
            <div class="auth-field">
                <label for="name">Name</label>
                <input id="name" name="name" type="text" value="{{ old('name', $user->name ?? '') }}" maxlength="255" required>
                @error('name')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
            <div class="auth-field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" value="{{ old('email', $user->email ?? '') }}" maxlength="255" autocomplete="email" required>
                <small class="admin-hint">Must end with @womatcher.tpj.</small>
                @error('email')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
            <div class="auth-field">
                <label for="role">Role</label>
                <select id="role" name="role" required>
                    <option value="user" @selected(old('role', $user->role ?? 'user') === 'user')>User</option>
                    <option value="admin" @selected(old('role', $user->role ?? 'user') === 'admin')>Admin</option>
                </select>
                @error('role')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
            <div class="auth-field">
                <label for="is_active">Account status</label>
                <select id="is_active" name="is_active" required>
                    <option value="1" @selected((string) old('is_active', isset($user) ? (int) $user->is_active : 1) === '1')>Active</option>
                    <option value="0" @selected((string) old('is_active', isset($user) ? (int) $user->is_active : 1) === '0')>Inactive</option>
                </select>
                @error('is_active')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
            <div class="auth-field">
                <label for="password">{{ $editing ? 'New password (optional)' : 'Password' }}</label>
                <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" @required(! $editing)>
                <small class="admin-hint">{{ $editing ? 'Leave blank to keep the current password.' : 'Use at least 12 characters with uppercase, lowercase, a number, and a symbol.' }}</small>
                @error('password')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
            <div class="auth-field">
                <label for="password_confirmation">Confirm {{ $editing ? 'new ' : '' }}password</label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" @required(! $editing)>
                @error('password_confirmation')<p class="auth-error">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="admin-form-actions">
            <button class="btn btn-primary" type="submit">{{ $editing ? 'Save changes' : 'Create account' }}</button>
            <a class="btn btn-secondary" href="{{ route('admin.users.index') }}">Cancel</a>
        </div>
    </form>
@endsection
