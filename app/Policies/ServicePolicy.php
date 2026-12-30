<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Service;
use App\Models\User;
use App\Policies\Concerns\InteractsWithRoles;

class ServicePolicy
{
    use InteractsWithRoles;

    public function create(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }

    public function delete(User $user, Service $service): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $service);
    }

    /**
     * La #247: senza questo metodo il helper Filament v5 consenti il bulk
     * delete per fallback quando la policy esiste ma manca la ability
     * ("allow by accident"). Esplicito come UserPolicy::deleteAny: role +
     * membership, il per-record delete resta il controllo sul singolo.
     */
    public function deleteAny(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }

    public function forceDelete(User $user, Service $service): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $service);
    }

    public function restore(User $user, Service $service): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $service);
    }

    public function update(User $user, Service $service): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $service);
    }

    public function view(User $user, Service $service): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $service);
    }

    public function viewAny(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }
}
