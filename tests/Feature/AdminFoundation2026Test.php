<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminFoundation2026Test extends TestCase
{
    use RefreshDatabase;

    public function test_daily_navigation_is_permanently_visible_and_routes_are_preserved(): void
    {
        $admin=User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->get(route('admin.login'))->assertOk()->assertSee('name="theme-color" content="#092037"',false);
        $html=$this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-newtic-admin-shell="2026"',false)
            ->assertSee('name="theme-color" content="#f3f5f1"',false)
            ->assertSee('Ana içeriğe geç')->assertSee('Günlük Operasyon')
            ->assertSee('data-admin-primary-nav',false)->getContent();
        $this->assertSame(1,preg_match('~<div class="admin-nav-section newtic-nav-primary" data-admin-primary-nav>.*?</div>\s*</div>~s',$html,$match));
        foreach(['admin.orders.index','admin.shipping-operations.index','admin.invoices.index','admin.products.index'] as $route)
            $this->assertStringContainsString(route($route),$match[0]);
        foreach(['admin.returns.index','admin.categories.index','admin.analytics','admin.index','admin.edm.edit','admin.shipping-integrations.index','admin.software-updates.index','admin.legal.index'] as $route)
            $this->assertStringContainsString(route($route),$html);
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('newtic-desktop-context',false);
        $this->get(route('admin.orders.index'))->assertOk()->assertSee('newtic-desktop-context',false);
        $this->get(route('admin.products.index'))->assertOk();
        $this->get(route('admin.shipping-operations.index'))->assertOk();
        if (getenv('NEWTIC_ADMIN_RENDER_FIXTURES')==='1') {
            // The common TestCase stubs Vite; restore real compiled assets for browser fixtures.
            $this->withVite();
            $directory=storage_path('app/admin-foundation-fixtures');
            if (!is_dir($directory)) mkdir($directory,0700,true);
            foreach (['dashboard'=>'admin.dashboard','orders'=>'admin.orders.index','invoices'=>'admin.invoices.index','products'=>'admin.products.index'] as $name=>$route) {
                file_put_contents($directory.'/'.$name.'.html',$this->get(route($route))->assertOk()->getContent());
            }
        }
        $this->get(route('home'))->assertOk()->assertDontSee('data-newtic-admin-shell',false);
    }
}
