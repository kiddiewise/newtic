<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminSupportWorkspace2026Test extends TestCase
{
    use RefreshDatabase;

    public function test_support_workspaces_keep_catalog_fields_and_render(): void
    {
        $admin=User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $cat=Category::create(['name'=>'Örnek Kategori','slug'=>'ornek-kategori','is_active'=>true]);
        Category::create(['name'=>'İkinci Kategori','slug'=>'ikinci-kategori','is_active'=>true]);
        $product=Product::create(['name'=>'Örnek ürün 125 gr','slug'=>'ornek-urun-125','sku'=>'DEMO-125','primary_category_id'=>$cat->id,'price'=>'159.90','stock_quantity'=>250,'is_active'=>true]);
        $this->actingAs($admin);
        $this->get(route('admin.products.edit',$product))->assertOk()
            ->assertSee('data-editor-workspace',false)->assertSee('form="admin-product-editor"',false)
            ->assertSeeInOrder(['Genel bilgiler','Fiyat ve stok','Ürün görselleri','Ek ürün ayarları']);
        $response=$this->get(route('admin.products.create'))->assertOk();
        foreach (['name','sku','primary_category_id','description','short_description','regular_price','sale_price','vat_rate','stock_quantity','tracks_stock','option_label','options_text','requires_customer_photos','badge_ids[]','seo_title','seo_description','seo_focus_keyword','seo_noindex','weight_kg','google_brand','gtin','mpn','images[]','is_active'] as $field)
            $response->assertSee('name="'.$field.'"',false);
        $this->get(route('admin.categories.index'))->assertOk()->assertSee('data-category-search',false)->assertSee('Örnek Kategori')->assertSee('İkinci Kategori');
        $this->get(route('admin.analytics'))->assertOk()->assertSeeInOrder(['Doğrulanmış ciro','Gerçek satış adedi','Ortalama sipariş','Ziyaretçi oturumu','Sayfa görüntüleme']);
        $this->get(route('admin.blog.posts.create'))->assertOk()->assertSee('id="blog-settings"',false)->assertSee('SEO ayarları');
        $this->get(route('admin.announcements.index'))->assertOk()->assertSee('Yeni duyurular ekle');
        $this->get(route('admin.appearance.edit'))->assertOk()->assertSee('newtic-brand-editor',false);
        $this->get(route('admin.store-settings.edit'))->assertOk()->assertSee('newtic-setting-summary',false);
        if (getenv('NEWTIC_ADMIN_RENDER_FIXTURES')==='1') {
            $this->withVite();
            $directory=storage_path('app/admin-foundation-fixtures');
            if(!is_dir($directory)) mkdir($directory,0700,true);
            $fixtures=[
                'product-editor'=>route('admin.products.edit',$product),
                'category-tree'=>route('admin.categories.index'),
                'analytics'=>route('admin.analytics'),
                'blog-editor'=>route('admin.blog.posts.create'),
                'brand-settings'=>route('admin.appearance.edit'),
                'shipping-settings'=>route('admin.store-settings.edit'),
                'announcements'=>route('admin.announcements.index'),
            ];
            foreach($fixtures as $name=>$url) file_put_contents($directory.'/'.$name.'.html',$this->get($url)->assertOk()->getContent());
        }
    }
}
