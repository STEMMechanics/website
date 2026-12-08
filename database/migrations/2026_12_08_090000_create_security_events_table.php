<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 80)->index();
            $table->string('severity', 12)->index();
            $table->string('outcome', 20);
            $table->uuid('actor_id')->nullable()->index();
            $table->uuid('subject_id')->nullable();
            $table->string('route', 150)->nullable();
            $table->unsignedInteger('record_count')->nullable();
            $table->string('block_key', 64)->nullable()->index();
            $table->timestamp('blocked_until')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->uuid('released_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('reviewed_by')->nullable();
            // Eloquent supplies this value; DATETIME avoids implicit TIMESTAMP defaults on MariaDB 10.6.
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
