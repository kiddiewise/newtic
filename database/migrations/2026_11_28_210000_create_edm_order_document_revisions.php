<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_order_document_revisions',function(Blueprint $table){
            $table->id();
            $table->foreignId('attempt_id')->constrained('edm_submission_attempts')->restrictOnDelete();
            $table->uuid('account_revision');
            $table->string('invoice_id',16);
            $table->string('format',3);
            $table->char('sha256',64);
            $table->unsignedInteger('byte_count');
            $table->boolean('signature_present');
            $table->longText('ciphertext');
            $table->timestamp('archived_at');
            $table->unique(['attempt_id','format','sha256']);
        });
    }
    public function down(): void
    {
        if (DB::table('edm_order_document_revisions')->exists()) throw new \RuntimeException('Order document revision evidence is not empty.');
        Schema::dropIfExists('edm_order_document_revisions');
    }
};
