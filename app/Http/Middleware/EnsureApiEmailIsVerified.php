<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "verified" rule of the web pages, for the API. Laravel's "verified" middleware redirects to the
 * verification page (302) unless the request asks for JSON: a script without "Accept: application/json" would
 * follow a redirection to an HTML page. The API always answers HTTP 403, in JSON (bootstrap/app.php).
 */
class EnsureApiEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail())) {
            abort(403, 'Your email address is not verified.');
        }

        return $next($request);
    }
}
