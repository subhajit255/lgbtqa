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
        Schema::table('friend_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('friend_requests', 'icebreaker_type')) {
                $table->string('icebreaker_type', 50)->nullable()->after('status');
            }
            if (!Schema::hasColumn('friend_requests', 'icebreaker_message')) {
                $table->text('icebreaker_message')->nullable()->after('icebreaker_type');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('friend_requests', function (Blueprint $table) {
            $columns = array_filter(
                ['icebreaker_type', 'icebreaker_message'],
                fn ($col) => Schema::hasColumn('friend_requests', $col)
            );
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
