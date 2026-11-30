<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminInvoiceWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_workspace_navigation_is_server_rendered_and_safe(): void
    {
        $admin=User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin);
        foreach (['waiting','queue','records','settings'] as $view) {
            $this->get(route('admin.invoices.index',['view'=>$view,'q'=>'PK-TEST']))->assertOk()
                ->assertViewHas('activeView',$view)->assertViewHas('search','PK-TEST')
                ->assertSee('Fatura Yönetimi')->assertSee('EDM kayıtları')->assertSee('Fatura işlem kuyruğu')
                ->assertSee('id="invoice-'.$view.'"',false);
        }
        $this->get(route('admin.invoices.index',['view'=>'invalid','q'=>'%']))->assertOk()->assertViewHas('activeView','waiting')->assertViewHas('search','');
        $this->get(route('admin.invoices.index',['state'=>'uncertain']))->assertOk()->assertViewHas('activeView','records')->assertViewHas('filter','uncertain');
        $this->get(route('admin.edm.live',['view'=>'settings']))->assertOk()->assertViewHas('activeView','settings')->assertSee('Canlı Fatura Yönetimi');
        $this->get(route('admin.edm.live',['view'=>'records']))->assertOk()->assertViewHas('activeView','records');
        $this->post(route('admin.invoices.settings'),['auto_invoice'=>0,'return_view'=>'settings'])->assertRedirect(route('admin.invoices.index',['view'=>'settings']));
        $this->post(route('admin.invoices.settings'),['auto_invoice'=>0,'return_view'=>'https://invalid.example'])->assertRedirect(route('admin.invoices.index'));
    }
}
