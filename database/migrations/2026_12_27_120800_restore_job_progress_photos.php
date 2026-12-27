<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_progress_photos')) {
            return;
        }

        Schema::create('job_progress_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->string('step_key', 32);
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedInteger('size_bytes')->default(0);
            $table->timestamps();
            $table->index(['bill_id', 'step_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_progress_photos');
    }
};
