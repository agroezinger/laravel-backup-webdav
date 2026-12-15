<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->string('remote_folder', 20)->nullable()->after('remote_name');
            $table->timestamp('remote_deleted_at')->nullable()->after('local_deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->dropColumn(['remote_folder', 'remote_deleted_at']);
        });
    }
};
