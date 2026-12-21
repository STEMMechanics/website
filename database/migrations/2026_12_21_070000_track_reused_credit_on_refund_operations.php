<?php

use App\Services\RefundCreditReconciliation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Guard the schema step so an interrupted backfill can safely be rerun on MySQL.
        if (! Schema::hasColumn('square_refund_operations', 'credit_reused_cents')) {
            Schema::table('square_refund_operations', function (Blueprint $table): void {
                $table->unsignedInteger('credit_reused_cents')->default(0);
                $table->json('credit_reuse_invoice_ids')->nullable();
            });
        }

        app(RefundCreditReconciliation::class)->backfill();
    }

    public function down(): void
    {
        Schema::table('square_refund_operations', function (Blueprint $table): void {
            $table->dropColumn(['credit_reused_cents', 'credit_reuse_invoice_ids']);
        });
    }
};
