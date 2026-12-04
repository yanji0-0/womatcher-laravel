<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(): View
    {
        return view('admin.users.index', [
            'users' => User::query()->orderBy('name')->paginate(20),
        ]);
    }

    public function create(): View
    {
        return view('admin.users.form');
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        unset($attributes['password_confirmation']);

        User::query()->create($attributes);

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'User account created.');
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', ['user' => $user]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $attributes = $request->validated();
        unset($attributes['password_confirmation']);

        DB::transaction(function () use ($attributes, $user): void {
            $activeAdmins = User::query()
                ->where('role', User::ROLE_ADMIN)
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            $targetUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $removingActiveAdmin = $targetUser->role === User::ROLE_ADMIN
                && $targetUser->is_active
                && ($attributes['role'] !== User::ROLE_ADMIN || ! $attributes['is_active']);

            if ($removingActiveAdmin && $activeAdmins->count() === 1) {
                throw ValidationException::withMessages([
                    'role' => 'At least one active administrator must remain.',
                ]);
            }

            if (blank($attributes['password'] ?? null)) {
                unset($attributes['password']);
            }

            $targetUser->update($attributes);
        });

        if ($user->is(auth()->user()) && ! (bool) $attributes['is_active']) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->with('status', 'Your account has been deactivated.');
        }

        if ($user->is(auth()->user()) && $attributes['role'] !== User::ROLE_ADMIN) {
            return redirect()
                ->route('work-order-matcher')
                ->with('status', 'Your administrator access has been removed.');
        }

        return redirect()
            ->route('admin.users.edit', $user)
            ->with('status', 'User account updated.');
    }
}
