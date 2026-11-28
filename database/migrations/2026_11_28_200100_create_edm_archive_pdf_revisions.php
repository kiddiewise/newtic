<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_archive_pdf_revisions',function(Blueprint $table){
            $table->id();
            $table->uuid('uuid');
            $table->uuid('account_revision');
            $table->string('invoice_id',16);
            $table->char('sha256',64);
            $table->unsignedInteger('byte_count');
            $table->longText('ciphertext');
            $table->timestamp('archived_at');
            $table->unique(['uuid','sha256']);
        });
    }
    public function down(): void
    {
        if (DB::table('edm_archive_pdf_revisions')->exists()) throw new \RuntimeException('Archive PDF revision evidence is not empty.');
        Schema::dropIfExists('edm_archive_pdf_revisions');
    }
};
