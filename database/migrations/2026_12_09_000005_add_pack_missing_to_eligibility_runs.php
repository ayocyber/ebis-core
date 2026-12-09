<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A check run before the tender pack was added (only the public notice read): its score is capped. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eligibility_runs', function (Blueprint $table) {
            $table->boolean('pack_missing')->default(false)->after('score');
        });
    }

    public function down(): void
    {
        Schema::table('eligibility_runs', function (Blueprint $table) {
            $table->dropColumn('pack_missing');
        });
    }
};
