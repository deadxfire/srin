<?php

namespace Checkpoint;

use Core\Auth;
use Core\Checkpoint;
use Core\Response;

/**
 * ============================================================================
 * AdminCheckpoint ('admin')
 * ============================================================================
 * Requires visitor to be signed in with an active account AND possess
 * administrator privileges.
 * Returns HTTP 401 for unauthenticated requests (JSON on API/AJAX, redirect for browsers)
 * and HTTP 403 Forbidden for authenticated non-administrators.
 */
class AdminCheckpoint extends Checkpoint
{
    public function enter(): mixed
    {
        $user = Auth::user();

        if (!$user || !Auth::isActive($user)) {
            if ($user) {
                Auth::logout();
            }

            if (Response::expectsJson()) {
                Response::renderError(401, 'Administrator authentication required.');
                return false;
            }

            if (function_exists('flash')) {
                flash('error', 'Administrator login required.');
            }

            $loginRoute = function_exists('config') ? (string) config('auth.login_route', 'auth.login') : 'auth.login';
            $loginUrl = function_exists('config') ? (string) config('auth.login_url', '/login') : '/login';

            if (function_exists('route')) {
                try {
                    redirect(route($loginRoute));
                    return false;
                } catch (\Throwable) {
                    // Fallback to URL
                }
            }

            if (function_exists('redirect')) {
                redirect($loginUrl);
            }
            return false;
        }

        if (!Auth::hasRole('admin', $user)) {
            if (function_exists('log_warning')) {
                log_warning('Unauthorized admin access attempt', [
                    'user_id' => $user->id ?? null,
                    'path'    => \Core\Request::uri(),
                    'ip'      => \Core\Request::ip(),
                ]);
            }
            Response::renderError(403, 'Forbidden: Administrator privileges required.');
            return false;
        }

        return true;
    }
}

