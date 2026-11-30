<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('merchant_footer_settings',function(Blueprint $table){
            $table->unsignedTinyInteger('id')->primary();
            $table->json('configuration');
            $table->timestamps();
        });
        Schema::create('merchant_content_pages',function(Blueprint $table){
            $table->id();$table->string('slug',80)->unique();$table->string('title',180);
            $table->longText('body');$table->boolean('is_published')->default(false);$table->timestamps();
        });
        foreach(['Visa'=>'visa.svg','Mastercard'=>'mastercard.webp','TROY'=>'troy.webp'] as $title=>$file){
            if(!DB::table('merchant_footer_marks')->where('type','payment')->whereRaw('LOWER(title) = ?', [strtolower($title)])->exists())
                DB::table('merchant_footer_marks')->insert(['type'=>'payment','title'=>$title,'image_path'=>'assets/footer/'.$file,'is_active'=>false,'use_authorized'=>false,'sort_order'=>10,'created_at'=>now(),'updated_at'=>now()]);
        }
    }
    public function down(): void {
        DB::table('merchant_footer_marks')->whereIn('image_path',['assets/footer/visa.svg','assets/footer/mastercard.webp','assets/footer/troy.webp'])->where('is_active',false)->where('use_authorized',false)->delete();
        Schema::dropIfExists('merchant_content_pages');Schema::dropIfExists('merchant_footer_settings');
    }
};
