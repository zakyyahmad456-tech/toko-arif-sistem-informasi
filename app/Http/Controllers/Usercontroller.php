<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        $users = User::orderBy('role')->orderBy('name')->get();
        return view('users.index', compact('users'));
    }

    public function create()
    {
        return view('users.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:100',
            'email'    => 'required|email|unique:users,email',
            'role'     => 'required|in:admin,kasir',
            'password' => 'required|string|min:6|confirmed',
        ]);

        User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'role'     => $request->role,
            'password' => Hash::make($request->password),
        ]);

        return redirect()->route('users.index')
            ->with('success', 'User berhasil ditambahkan.');
    }

    public function edit(User $user)
    {
        return view('users.edit', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', Rule::unique('users')->ignore($user->id)],
            'role' => 'required|in:admin,kasir',
            'password' => 'nullable|string|min:6|confirmed',
        ]);

        $data = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
        ];

        if (! empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
        }

        $lastAdminPrevented = DB::transaction(function () use ($data, $user) {
            $admins = User::where('role', 'admin')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            $target = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($target->isAdmin() && $data['role'] !== 'admin' && $admins->count() <= 1) {
                return true;
            }

            $target->update($data);

            return false;
        });

        if ($lastAdminPrevented) {
            return back()->withErrors([
                'role' => 'Role admin terakhir tidak dapat diturunkan.',
            ]);
        }

        return redirect()->route('users.index')
            ->with('success', 'User berhasil diperbarui.');
    }

    public function destroy(User $user)
    {
        $result = DB::transaction(function () use ($user) {
            $admins = User::where('role', 'admin')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            $target = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $target->id === (int) auth()->id()) {
                return 'self';
            }

            if ($target->isAdmin() && $admins->count() <= 1) {
                return 'last-admin';
            }

            $target->delete();

            return null;
        });

        if ($result === 'self') {
            return back()->with('error', 'Tidak bisa menghapus akun sendiri.');
        }

        if ($result === 'last-admin') {
            return back()->with('error', 'Admin terakhir tidak dapat dihapus.');
        }

        return redirect()->route('users.index')
            ->with('success', 'User berhasil dihapus.');
    }
}
