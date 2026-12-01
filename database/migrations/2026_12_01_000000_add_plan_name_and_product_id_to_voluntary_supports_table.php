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
        Schema::table('voluntary_supports', function (Blueprint $table) {
            if (!Schema::hasColumn('voluntary_supports', 'plan_name')) {
                $table->string('plan_name')->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('voluntary_supports', 'product_id')) {
                $table->string('product_id')->nullable()->after('plan_name');
            }
            if (!Schema::hasColumn('voluntary_supports', 'auto_renew')) {
                $table->boolean('auto_renew')->default(false)->after('is_acknowledged');
            }
            if (!Schema::hasColumn('voluntary_supports', 'starts_at')) {
                $table->timestamp('starts_at')->nullable()->after('status');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('voluntary_supports', function (Blueprint $table) {
            $columns = ['plan_name', 'product_id', 'auto_renew', 'starts_at'];
            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('voluntary_supports', $col));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
