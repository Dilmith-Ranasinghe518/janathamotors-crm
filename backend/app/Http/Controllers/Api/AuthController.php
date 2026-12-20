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
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account has been deactivated.'],
            ]);
        }

        $isMaintenance = Setting::get('maintenance_mode') === 'true' || Setting::get('maintenance_mode') === '1';
        if ($isMaintenance && ! $user->hasRole('Admin')) {
            $msg = Setting::get('maintenance_message')
                ?: 'The system is currently in maintenance mode. Only administrators can sign in at this time.';
            throw ValidationException::withMessages([
                'email' => [$msg],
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
            'email' => $user->email,
            'is_active' => $user->is_active,
            'roles' => $user->getRoleNames(),
            'permissions' => $permissions,
            'features' => ['stock_in' => \App\Models\StockInItem::enabled()],
        ];
    }
}
