<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People can correct how a requirement was read, but every correction is marked and
 * explained, and a change that weakens it waits for an owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requirements', function (Blueprint $table) {
            // How it read before anyone changed it: title, category, check rule.
            $table->json('as_read')->nullable()->after('check_rule');
            $table->text('edit_reason')->nullable()->after('as_read');
            $table->foreignId('edited_by')->nullable()->after('edit_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable()->after('edited_by');
            // A weakening change waiting for an owner: {data|remove, reason, by, by_id, at}.
            $table->json('pending_change')->nullable()->after('edited_at');
        });
    }

    public function down(): void
    {
        Schema::table('requirements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['as_read', 'edit_reason', 'edited_at', 'pending_change']);
        });
    }
};
