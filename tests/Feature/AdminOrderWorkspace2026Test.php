<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Models\PaymentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminOrderWorkspace2026Test extends TestCase
{
    use RefreshDatabase;

    private function order(string $number,bool $test=true): Order
    {
        $order=Order::create([
            'order_number'=>$number,'checkout_token'=>(string)Str::uuid(),
            'customer_name'=>'Örnek Müşteri','customer_email'=>'example@example.test','phone'=>'05321234567',
            'address_label'=>'Ev','city'=>'İzmir','district'=>'Konak','street_address'=>'Örnek Mahallesi Örnek Sokak No 123 Daire 12',
            'invoice_type'=>'individual','payment_method'=>'bank_transfer','status'=>'preparing',
            'subtotal_cents'=>100000,'shipping_cents'=>7900,'total_cents'=>107900,'currency'=>'TRY',
            'is_test'=>$test,'placed_at'=>now(),
        ]);
        $order->items()->create(['sku'=>'EXAMPLE-125','product_name'=>'Uzun isimli örnek ürün 125 gram özel paketleme seçeneği','quantity'=>2,'unit_price_cents'=>50000,'line_total_cents'=>100000,'vat_rate'=>20]);
        PaymentNotification::create(['order_id'=>$order->id,'bank_name_snapshot'=>'Örnek Banka','iban_snapshot'=>'TR330006100519786457841326','status'=>'verified']);
        return $order;
    }

    public function test_order_workspace_scopes_invoice_data_and_keeps_safe_return(): void
    {
        $admin=User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $order=$this->order('PK-WORKSPACE-001');
        $other=$this->order('PK-UNRELATED-002');
        $live=$this->order('PK-LIVE-WORKSPACE-003',false);
        $this->get(route('admin.orders.show',$order))->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create())->get(route('admin.orders.show',$order))->assertForbidden();
        $this->actingAs($admin);
        $response=$this->get(route('admin.orders.show',$order).'?'.http_build_query(['order'=>$other->id,'q'=>'PK-UNRELATED','state'=>'uncertain','waiting_page'=>99]))
            ->assertOk()->assertSee('data-order-workspace',false)->assertSee('data-inline-invoice',false)
            ->assertSee('Kargo işlemleri')->assertSee('Fatura işlemleri')->assertSee('PK-WORKSPACE-001')
            ->assertDontSee('PK-UNRELATED-002')->assertSee('name="return_view" value="order"',false);
        $data=$response->viewData('invoiceWorkspace');
        $this->assertSame([$order->id],$data['pending']->pluck('id')->all());
        $this->assertSame('all',$data['filter']);
        $this->post(route('admin.invoices.create'),['orders'=>[$order->id],'return_view'=>'order','return_order'=>$other->id])
            ->assertRedirect(route('admin.orders.show',$order).'#order-invoice')->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->post(route('admin.edm.live.load',['order'=>$live->id]),['return_view'=>'order','return_order'=>$other->id])
            ->assertRedirect(route('admin.orders.show',$live).'#order-invoice')->assertSessionHasErrors('edm');
        $this->assertDatabaseCount('edm_live_invoices',0);
        $this->assertDatabaseCount('invoice_preparations',0);
        $revision=(string)Str::uuid();
        DB::table('invoice_dispatch_requests')->insert(['order_id'=>$other->id,'requested_by'=>$admin->id,'account_revision'=>$revision,'source'=>'manual','state'=>'uncertain','diagnostic'=>'UNRELATED-SECRET-DIAGNOSTIC','created_at'=>now(),'updated_at'=>now()]);
        $this->get(route('admin.orders.show',$order))->assertOk()->assertDontSee('UNRELATED-SECRET-DIAGNOSTIC');
        DB::table('invoice_dispatch_requests')->insert(['order_id'=>$order->id,'requested_by'=>$admin->id,'account_revision'=>$revision,'source'=>'manual','state'=>'uncertain','diagnostic'=>'CURRENT-ORDER-DIAGNOSTIC','created_at'=>now(),'updated_at'=>now()]);
        $this->get(route('admin.orders.show',$order))->assertOk()->assertSee('CURRENT-ORDER-DIAGNOSTIC')->assertSee('Sonuç doğrulanamadı')->assertDontSee('UNRELATED-SECRET-DIAGNOSTIC');
        $this->get(route('admin.orders.show',$live))->assertOk()->assertSee('Canlı gönderim kapalı')->assertSee('name="confirm_load"',false)->assertDontSee('CURRENT-ORDER-DIAGNOSTIC');
    }

    public function test_render_order_workspace_browser_fixtures(): void
    {
        if (getenv('NEWTIC_ADMIN_RENDER_FIXTURES')!=='1') {
            $this->assertTrue(true);
            return;
        }
        $admin=User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->withVite();
        $directory=storage_path('app/admin-foundation-fixtures');
        if (!is_dir($directory)) mkdir($directory,0700,true);
        foreach (['order-detail'=>true,'live-order-detail'=>false] as $name=>$test) {
            $order=$this->order($test?'PK-DEMO-ORDER-001':'PK-DEMO-LIVE-002',$test);
            file_put_contents($directory.'/'.$name.'.html',$this->get(route('admin.orders.show',$order))->assertOk()->getContent());
        }
    }
}
