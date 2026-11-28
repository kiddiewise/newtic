<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('edm_archive_automation_settings',function(Blueprint $t){
            $t->boolean('final_enabled')->default(false);
        });
        Schema::table('edm_archive_automation_requests',function(Blueprint $t){
            $t->string('final_state',32)->nullable();
            $t->string('final_diagnostic',96)->nullable();
        });
        Schema::table('edm_order_send_requests',function(Blueprint $t){
            $t->uuid('automation_revision')->nullable();
        });
    }
    public function down(): void
    {
        if (DB::table('edm_order_send_requests')->whereNotNull('automation_revision')->exists()
            ||DB::table('edm_archive_automation_requests')->whereNotNull('final_state')->exists())
            throw new \RuntimeException('Automatic final send evidence is not empty.');
        Schema::table('edm_order_send_requests',fn(Blueprint $t)=>$t->dropColumn('automation_revision'));
        Schema::table('edm_archive_automation_requests',fn(Blueprint $t)=>$t->dropColumn(['final_state','final_diagnostic']));
        Schema::table('edm_archive_automation_settings',fn(Blueprint $t)=>$t->dropColumn('final_enabled'));
    }
};
