<?php

use App\Services\RefundCreditReconciliation;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(RefundCreditReconciliation::class)->backfill();
    }

    public function down(): void
    {
        // Evidence is derived from the existing ledger and can be rebuilt.
    }
};
