<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claude reads tender documents (docs/ai-plan.md, jobs 1 and 2).
 * Requirements read by AI keep how sure it was and why; each document keeps what
 * else the AI found (scoring, submission rules, whether it belongs to this tender).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requirements', function (Blueprint $table) {
            $table->unsignedTinyInteger('ai_confidence')->nullable()->after('origin');
            $table->string('ai_reason', 500)->nullable()->after('ai_confidence');
        });

        Schema::table('tender_documents', function (Blueprint $table) {
            $table->json('ai_reading')->nullable()->after('extraction_error');
        });
    }

    public function down(): void
    {
        Schema::table('requirements', function (Blueprint $table) {
            $table->dropColumn(['ai_confidence', 'ai_reason']);
        });

        Schema::table('tender_documents', function (Blueprint $table) {
            $table->dropColumn('ai_reading');
        });
    }
};
