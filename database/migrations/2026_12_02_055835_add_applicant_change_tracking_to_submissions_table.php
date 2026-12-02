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
        Schema::table('submissions', function (Blueprint $table) {
            $table->timestamp('last_applicant_change_at')->nullable()->after('material_downloaded_by');
            $table->text('last_applicant_change_summary')->nullable()->after('last_applicant_change_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn([
                'last_applicant_change_at',
                'last_applicant_change_summary',
            ]);
        });
    }
};
