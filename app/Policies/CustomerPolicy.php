<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use App\Policies\Concerns\InteractsWithRoles;

class CustomerPolicy
{
    use InteractsWithRoles;

    public function create(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $customer);
    }

    /**
     * La #299: senza questo metodo il helper Filament v5 consenti il bulk
     * delete per fallback quando la policy esiste ma manca la ability
     * ("allow by accident"). Esplicita come ServicePolicy::deleteAny (#247):
     * role + membership, il per-record delete resta il controllo sul singolo.
     */
    public function deleteAny(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }

    public function forceDelete(User $user, Customer $customer): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $customer);
    }

    public function restore(User $user, Customer $customer): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $customer);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $customer);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->isStaffOrAdmin($user) && $this->belongsToCurrentTenant($user, $customer);
    }

    public function viewAny(User $user): bool
    {
        return $this->isStaffOrAdmin($user) && $this->isMemberOfCurrentTenant($user);
    }
}
