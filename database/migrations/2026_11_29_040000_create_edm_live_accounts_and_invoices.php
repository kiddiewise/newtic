<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        Schema::create('edm_live_accounts',function(Blueprint $t){
            $t->unsignedTinyInteger('id')->primary();
            $t->uuid('revision')->unique();
            $t->string('endpoint',512);
            $t->string('website',253);
            $t->longText('username');
            $t->longText('password');
            $t->longText('profile');
            $t->longText('template')->nullable();
            $t->boolean('active')->default(false);
            $t->timestamp('verified_at');
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('edm_live_invoices',function(Blueprint $t){
            $t->id();
            $t->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('invoice_preparation_id')->unique()->constrained()->restrictOnDelete();
            $t->uuid('uuid')->unique();
            $t->uuid('account_revision');
            $t->string('website',253);
            $t->string('profile',20);
            $t->string('series',3);
            $t->date('issue_date');
            $t->string('invoice_number',16)->nullable();
            $t->string('load_state',32);
            $t->string('send_state',32)->nullable();
            $t->string('portal_state',40)->nullable();
            $t->string('diagnostic',96)->nullable();
            $t->char('payload_digest',64);
            $t->longText('payload');
            $t->char('order_digest',64);
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('sent_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->char('final_xml_sha256',64)->nullable();
            $t->char('final_pdf_sha256',64)->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('edm_live_invoice_documents',function(Blueprint $t){
            $t->id();
            $t->foreignId('invoice_id')->constrained('edm_live_invoices')->restrictOnDelete();
            $t->string('format',3);
            $t->char('sha256',64);
            $t->unsignedInteger('byte_count');
            $t->longText('ciphertext');
            $t->boolean('signature_present')->default(false);
            $t->timestamp('created_at');
            $t->unique(['invoice_id','format','sha256']);
        });
    }
    public function down(): void {
        if (DB::table('edm_live_invoices')->exists()||DB::table('edm_live_accounts')->exists()) throw new \RuntimeException('Live EDM data exists.');
        Schema::dropIfExists('edm_live_invoice_documents');
        Schema::dropIfExists('edm_live_invoices');
        Schema::dropIfExists('edm_live_accounts');
    }
};
