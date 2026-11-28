<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('edm_einvoice_order_routes',function(Blueprint $t){
            $t->foreignId('order_id')->primary()->constrained()->restrictOnDelete();
            $t->uuid('account_revision');
            $t->char('source_hash',64);
            $t->longText('route_ciphertext');
            $t->char('route_digest',64);
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at');
        });
        Schema::create('edm_einvoice_attempt_routes',function(Blueprint $t){
            $t->foreignId('attempt_id')->primary()->constrained('edm_submission_attempts')->restrictOnDelete();
            $t->uuid('account_revision');
            $t->char('route_digest',64);
            $t->longText('route_ciphertext');
        });
    }
    public function down(): void {
        if (DB::table('edm_einvoice_attempt_routes')->exists()) throw new \RuntimeException('EDM routing evidence is not empty.');
        Schema::dropIfExists('edm_einvoice_attempt_routes');Schema::dropIfExists('edm_einvoice_order_routes');
    }
};
