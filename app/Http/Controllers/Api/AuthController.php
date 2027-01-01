<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const WEAK_PASSWORDS = ['password', 'password1', '12345678', '123456789', 'admin123', 'admin@123', 'qwerty123'];

    public function login(Request $request)
    {
        // "login" is a username or an email; older app versions still send "email".
        $request->merge(['login' => $request->input('login', $request->input('email'))]);
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'login.required' => 'Enter your username or email.',
        ]);

        $user = User::findForLogin($credentials['login']);

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The username/email or password is incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'login' => ['This account has been deactivated.'],
            ]);
        }

        $isMaintenance = Setting::get('maintenance_mode') === 'true' || Setting::get('maintenance_mode') === '1';
        if ($isMaintenance && ! $user->hasRole('Admin')) {
            $msg = Setting::get('maintenance_message')
                ?: 'The system is currently in maintenance mode. Only administrators can sign in at this time.';
            throw ValidationException::withMessages([
                'login' => [$msg],
            ]);
        }

        $token = $user->createToken('jms-app')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->formatUser($user),
            // The app shows a "change your password" warning for well-known default passwords.
            'weak_password' => in_array(strtolower($credentials['password']), self::WEAK_PASSWORDS, true),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request)
    {
        return response()->json($this->formatUser($request->user()));
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided current password does not match your account password.'],
            ]);
        }

        $user->password = $request->password;
        $user->save();

        // Sign out every other device; this one stays signed in.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();

        return response()->json(['message' => 'Password updated successfully. Other devices have been signed out.']);
    }

    protected function formatUser(User $user): array
    {
        $permissions = $user->hasRole('Admin')
            ? \Spatie\Permission\Models\Permission::pluck('name')
            : $user->getAllPermissions()->pluck('name');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'is_active' => $user->is_active,
            'roles' => $user->getRoleNames(),
            'permissions' => $permissions,
            'features' => ['stock_in' => \App\Models\StockInItem::enabled()],
        ];
    }
}
