<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('edm_order_type_decisions',function(Blueprint $t){
            $t->foreignId('order_id')->primary()->constrained()->cascadeOnDelete();
            $t->uuid('account_revision');
            $t->char('source_hash',64);
            $t->string('document_type',32);
            $t->string('route_state',40);
            $t->timestamp('checked_at');
        });
    }
    public function down(): void {Schema::dropIfExists('edm_order_type_decisions');}
};
