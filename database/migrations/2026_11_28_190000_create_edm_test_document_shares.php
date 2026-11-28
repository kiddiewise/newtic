<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_test_document_shares',function(Blueprint $table){
            $table->id();
            $table->foreignId('attempt_id')->unique()->constrained('edm_submission_attempts')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('account_revision');
            $table->string('invoice_id',16);
            $table->char('xml_sha256',64);
            $table->char('pdf_sha256',64);
            $table->timestamp('shared_at');
            $table->timestamp('revoked_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('edm_test_document_shares');
    }
};
