<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_archive_order_loads',function(Blueprint $table){
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('attempt_id')->unique()->constrained('edm_submission_attempts')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('account_revision');
            $table->string('series',3);
            $table->date('issue_date');
            $table->char('metadata_digest',64);
            $table->longText('payload_ciphertext');
            $table->string('state',32);
            $table->string('diagnostic',96)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('edm_archive_order_loads')->exists()) throw new \RuntimeException('Archive order load evidence is not empty.');
        Schema::dropIfExists('edm_archive_order_loads');
    }
};
