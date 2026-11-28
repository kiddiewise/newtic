<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_archive_order_metadata_history',function(Blueprint $table){
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->longText('previous_ciphertext');
            $table->foreignId('replaced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replaced_at');
            $table->index(['order_id','replaced_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('edm_archive_order_metadata_history')->exists()) {
            throw new \RuntimeException('Archive preparation history is not empty.');
        }
        Schema::dropIfExists('edm_archive_order_metadata_history');
    }
};
