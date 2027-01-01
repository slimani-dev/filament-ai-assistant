<?php

namespace Slimani\AiAssistant\Support;

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** A queue worker knows nobody: signs a user in for one piece of work only, and checks again that they may be there. */
class ActingUser
{
    public static function run(string $panelId, Model&Authenticatable $user, ?Model $tenant, string $locale, callable $work): void
    {
        $panel = Filament::getPanel($panelId);
        $guard = $panel->auth();
        $before = [
            'panel' => Filament::getCurrentPanel(), 'tenant' => Filament::getTenant(), 'locale' => app()->getLocale(),
            'guard' => Auth::getDefaultDriver(), 'user' => $guard->hasUser() ? $guard->user() : null,
        ];

        try {
            Filament::setCurrentPanel($panel);
            Auth::shouldUse($panel->getAuthGuard());
            $guard->setUser($user);
            app()->setLocale($locale);
            abort_if($user instanceof FilamentUser && ! $user->canAccessPanel($panel), 403);

            if ($panel->hasTenancy()) {
                abort_unless($tenant !== null && $user instanceof HasTenants && $user->canAccessTenant($tenant), 403);
                Filament::setTenant($tenant);
                // Filament limits the queries to the tenant when a panel boots, which only a web request does.
                $panel->bootTenancy();
            }

            $work();
        } finally {
            $before['user'] === null ? $guard->forgetUser() : $guard->setUser($before['user']);
            Auth::shouldUse($before['guard']);
            Filament::setTenant($before['tenant'], isQuiet: true);
            Filament::setCurrentPanel($before['panel']);
            app()->setLocale($before['locale']);
        }
    }
}
