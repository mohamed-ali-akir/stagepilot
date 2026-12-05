<?php

namespace App\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * Account settings components (email, password, two-factor, passkeys, deletion): refused to the shared demo account.
 *
 * The « not-demo » middleware of the routes only runs when the page is opened. The clicks that follow go to
 * /livewire/update, where Livewire only applies its own list of middlewares: a visitor could replay there a
 * component taken from a page of their own account, while logged into the demo, and change its email address
 * (a verification email to any address, and the demo locked for everybody until the nightly reset).
 * Livewire calls this hook on every request of the component, the first one and every click after.
 */
trait BlocksDemoAccount
{
    public function bootBlocksDemoAccount(): void
    {
        abort_if((bool) Auth::user()?->is_demo, 403, 'Cette page est désactivée dans la démo.');
    }
}
