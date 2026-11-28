<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_archive_final_trials',function(Blueprint $table){
            $table->uuid('uuid')->primary();
            $table->uuid('account_revision');
            $table->string('invoice_id',16);
            $table->char('draft_xml_sha256',64);
            $table->string('send_state',32);
            $table->string('diagnostic',96)->nullable();
            $table->string('portal_state',32)->nullable();
            $table->boolean('archive_flag_conflict')->default(false);
            $table->string('status_diagnostic',96)->nullable();
            $table->string('xml_diagnostic',96)->nullable();
            $table->string('pdf_diagnostic',96)->nullable();
            $table->char('final_xml_sha256',64)->nullable();
            $table->char('final_pdf_sha256',64)->nullable();
            $table->boolean('signature_present')->default(false);
            $table->longText('final_xml_ciphertext')->nullable();
            $table->longText('final_pdf_ciphertext')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        if (DB::table('edm_archive_final_trials')->exists()) throw new \RuntimeException('Final test evidence is not empty.');
        Schema::dropIfExists('edm_archive_final_trials');
    }
};
