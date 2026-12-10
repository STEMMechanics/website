<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_event_views', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('security_event_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'security_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_event_views');
    }
};
