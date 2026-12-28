<?php

namespace Checkpoint;

use Core\Auth;
use Core\Checkpoint;
use Core\Response;

/**
 * ============================================================================
 * AuthCheckpoint ('auth')
 * ============================================================================
 * Requires incoming visitor to be signed in with an active account.
 * Returns HTTP 401 JSON for API/AJAX requests, or redirects browser guests to login.
 */
class AuthCheckpoint extends Checkpoint
{
    public function enter(): mixed
    {
        $user = Auth::user();

        if (!$user || !Auth::isActive($user)) {
            if ($user) {
                Auth::logout();
            }

            if (Response::expectsJson()) {
                Response::renderError(401, 'Authentication required.');
                return false;
            }

            if (function_exists('flash')) {
                flash('error', 'Please sign in to access this page.');
            }

            $loginRoute = function_exists('config') ? (string) config('auth.login_route', 'auth.login') : 'auth.login';
            $loginUrl = function_exists('config') ? (string) config('auth.login_url', '/login') : '/login';

            if (function_exists('route')) {
                try {
                    redirect(route($loginRoute));
                    return false;
                } catch (\Throwable) {
                    // Fallback to URL if route name not registered
                }
            }

            if (function_exists('redirect')) {
                redirect($loginUrl);
            }
            return false;
        }

        return true;
    }
}

