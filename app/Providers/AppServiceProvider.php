<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::define('learn-milanese', fn (User $user) => $user->is_active && $user->can_learn_milanese
            && mb_strtolower(trim($user->name)) === mb_strtolower(config('milanese.owner_name')));
    }
}
