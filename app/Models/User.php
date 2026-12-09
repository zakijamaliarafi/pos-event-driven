<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, TwoFactorAuthenticatable;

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
        ];
    }

    /**
     * Get user IDs assigned to a role without hydrating models or running EXISTS subqueries.
     *
     * @return list<int>
     */
    public static function idsWithRole(string $role, string $guard = 'web'): array
    {
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $modelHasRoles = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolesTable = $tableNames['roles'] ?? 'roles';
        $modelKey = $columnNames['model_morph_key'] ?? 'model_id';
        $rolePivotKey = $columnNames['role_pivot_key'] ?? 'role_id';

        return DB::table($modelHasRoles)
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$modelHasRoles}.{$rolePivotKey}")
            ->join('users', 'users.id', '=', "{$modelHasRoles}.{$modelKey}")
            ->where("{$modelHasRoles}.model_type", (new self)->getMorphClass())
            ->where("{$rolesTable}.name", $role)
            ->where("{$rolesTable}.guard_name", $guard)
            ->pluck('users.id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }
}
