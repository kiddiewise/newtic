<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('edm_merchant_profiles',function(Blueprint $t){
            $t->uuid('account_revision')->primary();
            $t->string('website',253);
            $t->unsignedSmallInteger('series_year');
            $t->char('profile_digest',64);
            $t->longText('profile_ciphertext');
            $t->longText('template_ciphertext')->nullable();
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
    }
    public function down(): void {
        if (\Illuminate\Support\Facades\DB::table('edm_merchant_profiles')->exists()) throw new \RuntimeException('EDM merchant profile evidence exists.');
        Schema::dropIfExists('edm_merchant_profiles');
    }
};
