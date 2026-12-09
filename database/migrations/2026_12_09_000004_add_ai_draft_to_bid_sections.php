<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What "Draft with AI" found when it last wrote the section (docs/ai-plan.md, job 6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bid_sections', function (Blueprint $table) {
            $table->json('ai_draft')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('bid_sections', function (Blueprint $table) {
            $table->dropColumn('ai_draft');
        });
    }
};
