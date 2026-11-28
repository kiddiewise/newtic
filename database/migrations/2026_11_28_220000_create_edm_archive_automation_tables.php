<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('edm_archive_order_loads',function(Blueprint $table){
            $table->uuid('automation_revision')->nullable();
        });
        Schema::create('edm_archive_automation_settings',function(Blueprint $table){
            $table->unsignedTinyInteger('id')->primary();
            $table->uuid('account_revision');
            $table->uuid('configuration_revision');
            $table->boolean('enabled')->default(false);
            $table->timestamp('enabled_at')->nullable();
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->longText('seller_ciphertext');
            $table->timestamps();
        });
        Schema::create('edm_archive_automation_requests',function(Blueprint $table){
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->uuid('account_revision');
            $table->uuid('configuration_revision');
            $table->char('metadata_digest',64);
            $table->string('state',32);
            $table->string('diagnostic',96)->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        if (DB::table('edm_archive_automation_requests')->exists()) throw new \RuntimeException('Archive automation evidence is not empty.');
        Schema::dropIfExists('edm_archive_automation_requests');
        Schema::dropIfExists('edm_archive_automation_settings');
        Schema::table('edm_archive_order_loads',fn(Blueprint $table)=>$table->dropColumn('automation_revision'));
    }
};
