<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the account forms Fortify leaves without a limit: sign-up, « mot de passe oublié », the new password
 * form, and the password asked again before the security settings (a stolen session could otherwise try
 * passwords there without end). The login form, the two-factor code and the passkeys already have their own limiter.
 *
 * Written as a middleware of every Fortify route (config/fortify.php) rather than added to the routes when the
 * application starts: in production the routes are cached (php artisan optimize), and Fortify declares them itself.
 */
class ThrottleAccountForms
{
    /** Names of the routes that receive the forms (POST). Their GET pages are not limited. */
    public const ROUTES = ['register.store', 'password.email', 'password.update', 'password.confirm.store'];

    public function __construct(private ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(...self::ROUTES)) {
            return $next($request);
        }

        // the « account-forms » limiter is declared in FortifyServiceProvider, next to the login one
        return $this->throttle->handle($request, $next, 'account-forms');
    }
}
