<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_health_buckets', function (Blueprint $table): void {
            $table->unsignedBigInteger('bucket')->primary();
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('duration_ms')->default(0);
            $table->unsignedBigInteger('server_errors')->default(0);
            $table->unsignedBigInteger('exceptions')->default(0);
            $table->unsignedBigInteger('failed_jobs')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_health_buckets');
    }
};
