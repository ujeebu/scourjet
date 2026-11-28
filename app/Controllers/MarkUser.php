<?php

namespace App\Controllers;

/** Who acts on a search's rows (a mark, an Undo, a start over): the signed-in user the server names, else the local operator. */
trait MarkUser
{
    private function markUser(): string
    {
        foreach (['PHP_AUTH_USER', 'REMOTE_USER', 'HTTP_X_USER_ID'] as $k) {
            $u = is_string($_SERVER[$k] ?? null) ? trim((string) $_SERVER[$k]) : '';
            if ($u !== '') { return mb_substr($u, 0, 100); }
        }
        return 'local';
    }
}
