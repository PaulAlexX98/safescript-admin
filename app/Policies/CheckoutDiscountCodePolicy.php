<?php

namespace App\Policies;

use App\Models\CheckoutDiscountCode;
use App\Models\User;

class CheckoutDiscountCodePolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_staff;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, CheckoutDiscountCode $code): bool
    {
        return $this->viewAny($user);
    }
}
