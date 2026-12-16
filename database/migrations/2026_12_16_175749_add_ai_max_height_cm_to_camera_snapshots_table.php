<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('camera_snapshots', function (Blueprint $table) {
            $table->decimal('ai_max_height_cm', 5, 1)->nullable()->after('ai_avg_height_cm');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('camera_snapshots', function (Blueprint $table) {
            $table->dropColumn('ai_max_height_cm');
        });
    }
};
