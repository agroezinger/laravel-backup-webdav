<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->string('protection', 20)->nullable()->after('comment');
            $table->string('remote_folder', 60)->nullable()->change(); // protected/2026-12-31_until-2027-01-30
        });
    }

    public function down(): void
    {
        Schema::table('backup_webdav_runs', function (Blueprint $table) {
            $table->dropColumn('protection'); // remote_folder stays wide, it may hold longer names by now
        });
    }
};
