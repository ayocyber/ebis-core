<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How sure Claude was of a result it judged (docs/ai-plan.md, job 4). Null for rules and people. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->unsignedTinyInteger('confidence')->nullable()->after('method');
        });

        Schema::table('eligibility_runs', function (Blueprint $table) {
            $table->decimal('ai_cost_usd', 8, 4)->nullable()->after('score');
        });
    }

    public function down(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->dropColumn('confidence');
        });

        Schema::table('eligibility_runs', function (Blueprint $table) {
            $table->dropColumn('ai_cost_usd');
        });
    }
};
