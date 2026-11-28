<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_archive_final_observations',function(Blueprint $table){
            $table->id();
            $table->uuid('uuid');
            $table->uuid('account_revision');
            $table->string('invoice_id',16);
            $table->char('pair_sha256',64);
            $table->char('xml_sha256',64);
            $table->char('pdf_sha256',64);
            $table->longText('xml_ciphertext');
            $table->longText('pdf_ciphertext');
            $table->boolean('signature_present');
            $table->timestamp('observed_at');
            $table->unique(['uuid','account_revision','pair_sha256'],'edm_archive_observation_pair_unique');
        });
    }
    public function down(): void
    {
        if (DB::table('edm_archive_final_observations')->exists()) throw new \RuntimeException('Final observation evidence is not empty.');
        Schema::dropIfExists('edm_archive_final_observations');
    }
};
