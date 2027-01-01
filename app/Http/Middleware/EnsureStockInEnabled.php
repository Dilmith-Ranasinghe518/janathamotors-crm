<?php

namespace App\Http\Middleware;

use App\Models\StockInItem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** When an Admin turns Stock In off, only Admins can still open it (to prepare items and labels). */
class EnsureStockInEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! StockInItem::enabled() && ! $request->user()?->hasRole('Admin')) {
            return response()->json(['message' => 'Stock In has been turned off by an administrator.', 'disabled' => true], 403);
        }

        return $next($request);
    }
}
