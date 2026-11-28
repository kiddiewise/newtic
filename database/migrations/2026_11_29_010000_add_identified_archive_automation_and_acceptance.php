<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('edm_archive_automation_settings',fn(Blueprint $t)=>$t->boolean('identified_enabled')->default(false));
        Schema::create('edm_order_acceptance_trials',function(Blueprint $t){
            $t->string('trial_key',64)->primary();
            $t->uuid('account_revision');
            $t->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('series',3);
            $t->string('state',40);
            $t->string('diagnostic',96)->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        if (DB::table('edm_order_acceptance_trials')->exists()) throw new \RuntimeException('Order acceptance evidence is not empty.');
        Schema::dropIfExists('edm_order_acceptance_trials');
        Schema::table('edm_archive_automation_settings',fn(Blueprint $t)=>$t->dropColumn('identified_enabled'));
    }
};
