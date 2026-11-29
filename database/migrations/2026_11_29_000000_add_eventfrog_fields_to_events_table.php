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
        Schema::table('events', function (Blueprint $table) {
            if (!Schema::hasColumn('events', 'external_source')) {
                $table->string('external_source')->nullable()->after('source_attribution');
            }
            if (!Schema::hasColumn('events', 'external_id')) {
                $table->string('external_id')->nullable()->after('external_source');
            }
            if (!Schema::hasColumn('events', 'external_modified_at')) {
                $table->timestamp('external_modified_at')->nullable()->after('external_id');
            }
            if (!Schema::hasColumn('events', 'external_url')) {
                $table->string('external_url', 500)->nullable()->after('official_ticket_url');
            }
            if (!Schema::hasColumn('events', 'external_image_url')) {
                $table->string('external_image_url', 500)->nullable()->after('image');
            }
            if (!Schema::hasColumn('events', 'is_cancelled')) {
                $table->boolean('is_cancelled')->default(false)->after('is_active');
            }
            if (!Schema::hasColumn('events', 'is_sold_out')) {
                $table->boolean('is_sold_out')->default(false)->after('is_cancelled');
            }
            if (!Schema::hasColumn('events', 'lowest_ticket_price')) {
                $table->decimal('lowest_ticket_price', 10, 2)->nullable()->after('is_sold_out');
            }

            $table->unique(['external_source', 'external_id'], 'events_external_source_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique('events_external_source_id_unique');

            $columns = [
                'external_source',
                'external_id',
                'external_modified_at',
                'external_url',
                'external_image_url',
                'is_cancelled',
                'is_sold_out',
                'lowest_ticket_price',
            ];

            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('events', $col));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
