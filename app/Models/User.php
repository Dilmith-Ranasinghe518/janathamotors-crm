<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'username', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /** Usernames: 3–50 lowercase letters, numbers, dots, dashes or underscores (no @, so never mistaken for an email). */
    public const USERNAME_PATTERN = '/^[a-z0-9._-]{3,50}$/';

    /** Find the account for what was typed in the sign-in box: a username or an email address. */
    public static function findForLogin(string $login): ?self
    {
        $login = trim($login);
        if ($login === '') {
            return null;
        }

        return str_contains($login, '@')
            ? static::where('email', $login)->first()
            : static::where('username', strtolower($login))->first();
    }
}
