<?php

declare(strict_types=1);

namespace App\Http\Controllers;

/**
 * A page that does not exist. A link of a shared review that does not work
 * answers the same, so that nobody can tell that it is, or was, such a link.
 */
class NotFoundController extends Controller
{
    public function __invoke(): never
    {
        self::answer();
    }

    /**
     * To the login, as every page does for who is not signed in. The address
     * is not remembered: signing in would only lead to a page that is not there.
     */
    public static function answer(): never
    {
        abort_if(auth()->check() || request()->expectsJson(), 404);

        abort(redirect()->route('login'));
    }
}
