<?php

namespace App\Http\Responses;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;

/**
 * Where people land after signing in with a password, a two-factor code or a passkey:
 * admins go straight to the admin panel and everyone else to their dashboard, unless
 * they were on their way to another page.
 */
class SignedInResponse implements LoginResponse, PasskeyLoginResponse, TwoFactorLoginResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $home = $user instanceof User && $user->is_admin
            ? route('filament.admin.pages.dashboard')
            : Fortify::redirects('login');

        $redirect = redirect()->intended($home);

        // The passkey script reads "redirect"; Fortify's JSON login clients read "two_factor".
        return $request->wantsJson()
            ? new JsonResponse(['two_factor' => false, 'redirect' => $redirect->getTargetUrl()])
            : $redirect;
    }
}
