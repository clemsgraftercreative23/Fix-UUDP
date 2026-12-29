<?php

namespace App\Http\Middleware;

use App\Support\JabatanClassifier;
use Closure;

/** Menu "Setting" (master data & konfigurasi) hanya untuk superadmin/admin. */
class EnsureAdmin
{
    public function handle($request, Closure $next)
    {
        abort_unless(JabatanClassifier::isAdmin(auth()->user()->jabatan ?? null), 403);

        return $next($request);
    }
}
