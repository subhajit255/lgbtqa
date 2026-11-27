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
        Schema::table('transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('transactions', 'purchase_response')) {
                $table->longText('purchase_response')->nullable()->after('payment_details');
            }
            if (!Schema::hasColumn('transactions', 'payment_response')) {
                $table->longText('payment_response')->nullable()->after('purchase_response');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'payment_response')) {
                $table->dropColumn('payment_response');
            }
            if (Schema::hasColumn('transactions', 'purchase_response')) {
                $table->dropColumn('purchase_response');
            }
        });
    }
};
