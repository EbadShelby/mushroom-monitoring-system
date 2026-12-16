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
            $table->string('ai_status', 20)->nullable()->index()->after('uploaded_by');
            $table->string('ai_model', 64)->nullable()->after('ai_status');
            $table->string('ai_growth_stage', 32)->nullable()->after('ai_model');
            $table->text('ai_summary')->nullable()->after('ai_growth_stage');
            $table->unsignedSmallInteger('ai_pin_count')->nullable()->after('ai_summary');
            $table->decimal('ai_avg_height_cm', 5, 1)->nullable()->after('ai_pin_count');
            $table->decimal('ai_avg_cap_diameter_cm', 5, 1)->nullable()->after('ai_avg_height_cm');
            $table->decimal('ai_max_cap_diameter_cm', 5, 1)->nullable()->after('ai_avg_cap_diameter_cm');
            $table->json('ai_detections')->nullable()->after('ai_max_cap_diameter_cm');
            $table->string('ai_annotated_path')->nullable()->after('ai_detections');
            $table->string('ai_error', 500)->nullable()->after('ai_annotated_path');
            $table->timestamp('ai_analyzed_at')->nullable()->after('ai_error');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('camera_snapshots', function (Blueprint $table) {
            $table->dropIndex(['ai_status']);
            $table->dropColumn([
                'ai_status',
                'ai_model',
                'ai_growth_stage',
                'ai_summary',
                'ai_pin_count',
                'ai_avg_height_cm',
                'ai_avg_cap_diameter_cm',
                'ai_max_cap_diameter_cm',
                'ai_detections',
                'ai_annotated_path',
                'ai_error',
                'ai_analyzed_at',
            ]);
        });
    }
};
