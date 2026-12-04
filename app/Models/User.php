<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

/**
 * @property UserRole $role
 */
#[Fillable(['name', 'email', 'role'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    /** @var array<int|string, bool> */
    private array $tenantAccessCache = [];

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($this->role, [UserRole::Admin, UserRole::Staff], true);
    }

    public function canAccessTenant(Model $tenant): bool
    {
        // Policies call this on every ability check and Filament authorizes
        // table actions per row: memoize per instance so the membership
        // query runs once per user+tenant pair per request however many
        // checks hit it (#92). The memo deliberately freezes the answer for
        // this instance's lifetime — a membership added or revoked
        // mid-request takes effect on the next request, not mid-flight;
        // code that changes memberships for this instance within the same
        // request must not rely on a check made before the change.
        return $this->tenantAccessCache[$tenant->getKey()]
            ??= $this->tenants()->whereKey($tenant)->exists();
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->tenants()->get();
    }

    public function hasTenantsOtherThan(Tenant $tenant): bool
    {
        return $this->tenants()
            ->whereKeyNot($tenant)
            ->exists();
    }

    /**
     * Gli Admin di un salone tranne uno (#160): l'insieme destinatario delle
     * notifiche di concessione e revoca del ruolo (l'attore escluso; chi
     * viene demosso non è più Admin e la stessa query lo esclude).
     */
    public function scopeAdminsExcluding($query, self $actor): void
    {
        $query->where('role', UserRole::Admin)->whereKeyNot($actor);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)->withTimestamps();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'role' => UserRole::class,
        ];
    }
}
