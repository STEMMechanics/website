<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('minecraft_archive_downloads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('filename', 184)->unique();
            $table->string('title', 120);
            $table->string('edition', 20);
            $table->string('version', 40);
            $table->unsignedBigInteger('bytes');
            $table->unsignedBigInteger('modified');
            $table->unsignedBigInteger('inode');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('minecraft_archive_downloads');
    }
};
