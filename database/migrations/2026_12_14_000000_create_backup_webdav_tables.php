<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_webdav_runs', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 20);
            $table->string('triggered_by')->nullable();
            $table->string('type', 20);
            $table->string('status', 20)->index();
            $table->string('failed_phase', 20)->nullable();
            $table->text('error')->nullable();
            $table->json('phases')->nullable();
            $table->string('filename')->nullable();
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('remote_name')->nullable();
            $table->unsignedBigInteger('chunk_bytes')->nullable();
            $table->unsignedInteger('parts_total')->nullable();
            $table->unsignedInteger('parts_done')->default(0);
            $table->unsignedInteger('upload_attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('local_deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_webdav_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_webdav_settings');
        Schema::dropIfExists('backup_webdav_runs');
    }
};
