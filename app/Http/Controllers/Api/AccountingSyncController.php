<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AccountingSync;

class AccountingSyncController extends Controller
{
    public function status()
    {
        return response()->json(AccountingSync::status());
    }

    /** Queue every existing invoice, then start sending; the scheduler finishes the rest. */
    public function syncAll()
    {
        abort_unless(AccountingSync::enabled(), 422, 'The accounting sync is not set up yet. Add its address and secret to the .env file first.');

        $queued = AccountingSync::queueAll();
        AccountingSync::retryNow();

        return response()->json(['queued' => $queued, 'result' => AccountingSync::send(200, 20)] + AccountingSync::status());
    }

    public function retry()
    {
        AccountingSync::retryNow();

        return response()->json(['result' => AccountingSync::send(200, 20)] + AccountingSync::status());
    }
}
