<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claude reads each vault document once (docs/ai-plan.md, job 3) and the reading is kept:
 * its kind, details, problems and a short summary of the facts it proves, which the
 * eligibility check reads later instead of the whole file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vault_documents', function (Blueprint $table) {
            $table->json('ai_reading')->nullable()->after('check_notes');
        });
    }

    public function down(): void
    {
        Schema::table('vault_documents', function (Blueprint $table) {
            $table->dropColumn('ai_reading');
        });
    }
};
