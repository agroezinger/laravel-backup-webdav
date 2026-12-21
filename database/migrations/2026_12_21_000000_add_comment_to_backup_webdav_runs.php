<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->string('comment', 255)->nullable()->after('triggered_by');
        });
    }

    public function down(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->dropColumn('comment');
        });
    }
};
