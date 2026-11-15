<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $this->ensureAdmin($request);

        $users = User::query()
            ->with('client:id,company_name')
            ->latest('id')
            ->paginate(15)
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'client' => $user->client ? [
                    'id' => $user->client->id,
                    'company_name' => $user->client->company_name,
                ] : null,
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,
        ]);
    }

    public function create(Request $request): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Users/Form', [
            'mode' => 'create',
            'user' => null,
            'clients' => Client::query()->orderBy('company_name')->get(['id', 'company_name']),
        ]);
    }

    public function store(Request $request)
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'in:admin,collaborator,client'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
        ]);

        if ($validated['role'] !== 'client') {
            $validated['client_id'] = null;
        }

        User::create([
            ...$validated,
            'password' => Hash::make($validated['password']),
        ]);

        return redirect()->route('users.index')->with('success', 'Utente creato con successo.');
    }

    public function show(string $id)
    {
        abort(404);
    }

    public function edit(Request $request, User $user): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Users/Form', [
            'mode' => 'edit',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'client_id' => $user->client_id,
            ],
            'clients' => Client::query()->orderBy('company_name')->get(['id', 'company_name']),
        ]);
    }

    public function update(Request $request, User $user)
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['required', 'in:admin,collaborator,client'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
        ]);

        if ($validated['role'] !== 'client') {
            $validated['client_id'] = null;
        }

        if (empty($validated['password'])) {
            unset($validated['password']);
        } else {
            $validated['password'] = Hash::make($validated['password']);
        }

        $user->update($validated);

        return redirect()->route('users.index')->with('success', 'Utente aggiornato con successo.');
    }

    public function destroy(Request $request, User $user)
    {
        $this->ensureAdmin($request);

        if ((int) $request->user()->id === (int) $user->id) {
            return back()->with('error', 'Non puoi eliminare il tuo utente.');
        }

        $user->delete();

        return redirect()->route('users.index')->with('success', 'Utente eliminato con successo.');
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
    }
}
