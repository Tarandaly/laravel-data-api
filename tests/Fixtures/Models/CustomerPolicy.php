<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Models;

class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Customer $customer): bool
    {
        return $user->is_admin || $customer->team_id === $user->team_id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Customer $customer): bool
    {
        return $user->is_admin || $customer->team_id === $user->team_id;
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $user->is_admin;
    }
}
