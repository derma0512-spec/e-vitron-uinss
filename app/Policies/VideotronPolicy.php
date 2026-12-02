<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Videotron;

class VideotronPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveAdmin();
    }

    public function view(User $user, Videotron $videotron): bool
    {
        return $user->isActiveAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isActiveAdmin();
    }

    public function update(User $user, Videotron $videotron): bool
    {
        return $user->isActiveAdmin();
    }

    public function delete(User $user, Videotron $videotron): bool
    {
        return $user->isActiveAdmin();
    }
}
