@extends('admin.layout')

@section('title', 'User accounts')

@section('content')
    <div class="admin-heading">
        <div>
            <p class="eyebrow">Administration</p>
            <h1>User accounts</h1>
            <p>Only active accounts can use the matcher.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('admin.users.create') }}">Create account</a>
    </div>
    <div class="admin-table-wrap">
        <table class="admin-table">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Role</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($users as $user)
                    <tr>
                        <td>{{ $user->name }}</td>
                        <td>{{ $user->email }}</td>
                        <td><span class="admin-badge">{{ ucfirst($user->role) }}</span></td>
                        <td>
                            <span class="status-pill {{ $user->is_active ? 'confirmed' : 'unmatched' }}">
                                {{ $user->is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </td>
                        <td>
                            <a class="action-link" href="{{ route('admin.users.edit', $user) }}">Edit</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">No user accounts found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="admin-pagination">{{ $users->links() }}</div>
@endsection
