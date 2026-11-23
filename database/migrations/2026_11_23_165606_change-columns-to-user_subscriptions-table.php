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
        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->string('purchase_token', 750)->nullable()->change();
            $table->unique('purchase_token');
            $table->unique('original_transaction_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->dropUnique(['purchase_token']);
            $table->dropUnique(['original_transaction_id']);
            $table->string('purchase_token')->nullable()->change();
        });
    }
};
