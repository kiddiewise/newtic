<?php
namespace Tests\Feature;
use App\Models\{MerchantContentPage,MerchantFooterSetting,MerchantFooterMark,MerchantLegalPage,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class FooterManagementTest extends TestCase {
    use RefreshDatabase;
    private function payload(): array {
        return array_diff_key(MerchantFooterSetting::defaults(),['logo_path'=>true]);
    }
    private function admin(): User {
        $user=User::factory()->create();$user->forceFill(['is_admin'=>true])->save();return $user;
    }
    public function test_footer_is_configurable_and_preserves_legal_controls(): void {
        Storage::fake('public');
        $data=$this->payload();
        $this->get(route('admin.footer.index'))->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create())->patch(route('admin.footer.save'),$data)->assertForbidden();
        $this->actingAs($this->admin());
        $this->get(route('admin.footer.index'))->assertOk()->assertSee('Footer Yönetimi')->assertSee('Visa')->assertSee('Mastercard')->assertSee('TROY');
        $this->assertSame(3,MerchantFooterMark::query()->where('type','payment')->count());
        $this->assertCount(0,MerchantFooterMark::visible('payment'));
        foreach(MerchantFooterMark::all() as $mark)$this->assertFileExists(public_path($mark->image_path));
        $this->post(route('admin.footer.pages.store'),['title'=>'Özel sayfam','slug'=>'ornek','body'=>'<script>alert(1)</script>','is_published'=>0])->assertSessionHasNoErrors();
        $page=MerchantContentPage::firstOrFail();
        $this->get(route('content.show','ornek'))->assertNotFound();
        $this->patch(route('admin.footer.pages.update',$page),['title'=>'Özel sayfam','slug'=>'ornek','body'=>'<script>alert(1)</script>','is_published'=>1])->assertSessionHasNoErrors();
        $this->get(route('content.show','ornek'))->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;',false)->assertDontSee('<script>alert(1)</script>',false);
        MerchantLegalPage::create(['slug'=>'gizlilik-politikasi','title'=>'Özel gizlilik metni','body'=>str_repeat('Gizlilik bilgisi. ',20),'is_published'=>true,'published_at'=>now()]);
        $data['groups']=[['title'=>'Özel bağlantılar','position'=>3,'links'=>[['target'=>'page:'.$page->id,'label'=>'Özel sayfam','url'=>''],['target'=>'url','label'=>'Geçersiz','url'=>'javascript:alert(1)']]]];
        $this->patch(route('admin.footer.save'),$data)->assertSessionHasErrors('groups.0.links.1.target');
        $data['groups'][0]['links'][1]['url']='//bad.example';
        $this->patch(route('admin.footer.save'),$data)->assertSessionHasErrors('groups.0.links.1.target');
        $data['groups'][0]['links'][1]=['target'=>'url','label'=>'Güvenli bağlantı','url'=>'https://example.test/yardim'];
        $data['logo']=UploadedFile::fake()->image('logo.png',300,100);
        $data['brand_description']='Özel marka metni';$data['copyright']='Özel telif';
        $data['service_title']='Destek hattı';$data['social']=['instagram_url'=>'https://instagram.com/example'];
        $this->patch(route('admin.footer.save'),$data)->assertRedirect(route('admin.footer.index'))->assertSessionHasNoErrors();
        $path=MerchantFooterSetting::current()['logo_path'];Storage::disk('public')->assertExists(substr($path,8));
        $this->get(route('home'))->assertOk()->assertSee('Özel bağlantılar')->assertSee('Özel sayfam')->assertSee('Özel gizlilik metni')->assertSee('Özel marka metni')->assertSee('Özel telif')->assertSee('Destek hattı')->assertSee('Çerez tercihleri')->assertSee('https://instagram.com/example')->assertDontSee('alt="Visa"',false);
        $this->delete(route('admin.footer.pages.destroy',$page))->assertSessionHasErrors('page');
        $mark=MerchantFooterMark::where('title','Visa')->firstOrFail();
        $this->patch(route('admin.footer.marks.update',$mark),['title'=>'Visa','sort_order'=>1,'is_active'=>1])->assertSessionHasErrors('authorization_confirmed');
        $this->patch(route('admin.footer.marks.update',$mark),['title'=>'Visa','sort_order'=>1,'is_active'=>1,'authorization_confirmed'=>1,'return_view'=>'footer'])->assertSessionHasNoErrors();
        $this->assertCount(1,MerchantFooterMark::visible('payment'));
        $this->get(route('home'))->assertOk()->assertSee('alt="Visa"',false)
            ->assertDontSee('Bu internet sitesindeki ödeme hizmetleri PAYTR')
            ->assertDontSee('alt="Mastercard"',false)->assertDontSee('alt="TROY"',false);
        $this->delete(route('admin.legal.marks.destroy',$mark),['return_view'=>'footer'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('merchant_footer_marks',['id'=>$mark->id]);
        unset($data['logo']);$data['remove_logo']=1;$data['groups']=[];
        $this->patch(route('admin.footer.save'),$data)->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing(substr($path,8));
        $this->delete(route('admin.footer.pages.destroy',$page))->assertSessionHasNoErrors();
        $this->get(route('content.show','ornek'))->assertNotFound();
    }
    public function test_payment_logo_visibility_is_independent_of_paytr_live_configuration(): void {
        config(['newtic.checkout_test_mode'=>true,'newtic.paytr_card_payments_enabled'=>false]);
        $this->actingAs($this->admin());
        foreach(['Visa','Mastercard','TROY'] as $i=>$title){
            $mark=MerchantFooterMark::where('title',$title)->firstOrFail();
            $this->patch(route('admin.footer.marks.update',$mark),['title'=>$title,'sort_order'=>$i,'is_active'=>1,'authorization_confirmed'=>1])->assertSessionHasNoErrors();
        }
        $this->get(route('home'))->assertOk()->assertSeeInOrder(['alt="Visa"','alt="Mastercard"','alt="TROY"'],false)
            ->assertDontSee('Bu internet sitesindeki ödeme hizmetleri PAYTR');
        $mark=MerchantFooterMark::where('title','Visa')->firstOrFail();
        $this->patch(route('admin.footer.marks.update',$mark),['title'=>'Visa','sort_order'=>0,'is_active'=>0,'authorization_confirmed'=>1])->assertSessionHasNoErrors();
        $this->get(route('home'))->assertOk()->assertDontSee('alt="Visa"',false)->assertSee('alt="Mastercard"',false);
        MerchantFooterMark::where('title','Mastercard')->update(['use_authorized'=>false]);
        $this->get(route('home'))->assertOk()->assertDontSee('alt="Mastercard"',false)->assertSee('alt="TROY"',false);
    }
    public function test_render_footer_browser_fixtures(): void {
        if(getenv('NEWTIC_ADMIN_RENDER_FIXTURES')!=='1'){$this->assertTrue(true);return;}
        $this->actingAs($this->admin())->withVite();
        $page=MerchantContentPage::create(['title'=>'Özel sayfa','slug'=>'ornek','body'=>'Örnek içerik','is_published'=>true]);
        $directory=storage_path('app/admin-foundation-fixtures');if(!is_dir($directory))mkdir($directory,0700,true);
        file_put_contents($directory.'/footer-editor.html',$this->get(route('admin.footer.index'))->assertOk()->getContent());
        $data=MerchantFooterSetting::defaults();
        $data['groups'][]=['title'=>'Özel bağlantılar','position'=>60,'links'=>[['target'=>'page:'.$page->id,'label'=>'Özel sayfa','url'=>'']]];
        MerchantFooterSetting::create(['id'=>1,'configuration'=>$data]);
        MerchantFooterMark::where('type','payment')->update(['is_active'=>true,'use_authorized'=>true]);
        file_put_contents($directory.'/footer-store.html',$this->get(route('home'))->assertOk()->getContent());
    }
}
