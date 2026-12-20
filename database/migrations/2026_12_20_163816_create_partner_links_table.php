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
        Schema::create('partner_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('partner_id')->constrained('users')->onDelete('cascade');
            $table->tinyInteger('relationship_status')->nullable();
            $table->enum('status', ['pending', 'accepted', 'declined', 'unlinked'])->default('pending');
            $table->boolean('show_requester_on_profile')->default(true);
            $table->boolean('show_partner_on_profile')->default(true);
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['requester_id', 'status']);
            $table->index(['partner_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('partner_links');
    }
};
