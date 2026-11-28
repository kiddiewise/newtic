<?php

namespace Tests\Feature;

use App\Models\EdmSetting;
use App\Models\InvoicePreparation;
use App\Models\Order;
use App\Services\Invoices\EdmSubmissionJournal;
use App\Services\Invoices\EdmTestClient;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EdmSubmissionJournalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Real commits are necessary; do not wrap tests in RefreshDatabase transactions.
        $this->artisan('migrate:fresh')->assertExitCode(0);
    }

    private function account(): EdmSetting
    {
        $account=EdmSetting::query()->firstOrCreate(['id'=>1]);
        $account->forceFill(['username'=>'fixture','password'=>'secret','revision'=>(string)Str::uuid(),'probe_status'=>'ok'])->save();
        return $account;
    }

    private function draft(bool $test=true): InvoicePreparation
    {
        $order=Order::create([
            'order_number'=>'TEST-'.Str::random(10),'checkout_token'=>(string)Str::uuid(),
            'customer_name'=>'Test Buyer','customer_email'=>'buyer@example.test','phone'=>'05321234567',
            'address_label'=>'Ev','city'=>'İzmir','district'=>'Karşıyaka','street_address'=>'Test adres',
            'payment_method'=>'bank_transfer','status'=>'preparing','subtotal_cents'=>12000,
            'shipping_cents'=>0,'total_cents'=>12000,'currency'=>'TRY','is_test'=>$test,'placed_at'=>now(),
        ]);
        $line=['label'=>'Test ürün','quantity'=>1,'unit_gross_cents'=>12000,'kind'=>'product','gross_cents'=>12000,'net_cents'=>10000,'tax_cents'=>2000,'rate'=>20];
        $snapshot=['complete'=>true,'gross_cents'=>12000,'net_cents'=>10000,'tax_cents'=>2000,'groups'=>[['gross_cents'=>12000,'net_cents'=>10000,'tax_cents'=>2000,'rate'=>20]],'lines'=>[$line]];
        return InvoicePreparation::create(['order_id'=>$order->id,'uuid'=>(string)Str::uuid(),'gross_cents'=>12000,'snapshot_hash'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),'amounts'=>$snapshot]);
    }

    private function claim(InvoicePreparation $draft,EdmSetting $account)
    {
        return (new EdmSubmissionJournal)->claim($draft->id,'TEMELFATURA',hash('sha256','synthetic fixture'),$account->revision);
    }

    private function soap(string $method,string $content): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><edm:'.$method.'Response xmlns:edm="http://tempuri.org/">'.$content.'</edm:'.$method.'Response></s:Body></s:Envelope>';
    }

    private function statusSequence(string $body): void
    {
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>Http::sequence()
            ->push($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'))
            ->push($this->soap('GetInvoiceStatus',$body))
            ->push($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'))]);
    }

    public function test_archive_smoke_load_is_one_shot_and_uses_nested_internet_header(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        $seller=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$seller::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $account=$this->account();
        $c=$f::prepare('2026-11-28','EA1',$seller::STAGING_URL);
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::LEGACY_UUID,'account_revision'=>$account->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>str_repeat('a',64),'request_sha256'=>str_repeat('b',64),'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'unconfirmed','diagnostic'=>'Lookup: EDM_11062','created_at'=>now(),'updated_at'=>now()]);
        $this->assertStringContainsString('EARSIVFATURA',$c['xml']);
        $this->assertStringContainsString($f::EMAIL,$c['xml']);
        $this->assertStringNotContainsString('NOT_FOR_SUBMISSION',$c['xml']);
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$seller){
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoadInvoiceRequest') {
                $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'load_status'=>'reserved_unknown']);
                $this->assertSame(0,DB::transactionLevel());
                foreach (['<INTERNETSALES>true</INTERNETSALES>','<EARCHIVE>true</EARCHIVE>',
                    '<INTERNETSALESDETAILS><edm:webAdresi>'.$seller::STAGING_URL.'</edm:webAdresi>',
                    '<edm:gonderiTasiyan><edm:tuzelKisi><edm:vkn>'.$seller::IDENTIFIER.'</edm:vkn>',
                    '<edm:odemeTarihi>2026-11-28</edm:odemeTarihi>',
                    '<edm:gonderimTarihi>2026-11-28</edm:gonderimTarihi>',
                    '<INVOICESERIAL_REQUESTED>EA1</INVOICESERIAL_REQUESTED>','<GENERATEINVOICEIDONLOAD>true</GENERATEINVOICEIDONLOAD>'] as $fragment)
                    $this->assertStringContainsString($fragment,$request->body());
                $this->assertStringNotContainsString('odemeTarihiSpecified',$request->body());
                $doc=new \DOMDocument();$this->assertTrue($doc->loadXML($request->body(),LIBXML_NONET));
                $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                $path='//edm:LoadInvoiceRequest/INVOICE/HEADER/INTERNETSALESDETAILS';
                $this->assertSame($seller::STAGING_URL,$xp->evaluate('string('.$path.'/edm:webAdresi)'));
                $this->assertSame(0,$xp->query($path.'/webAdresi')->length);
                $this->assertSame($seller::IDENTIFIER,$xp->evaluate('string('.$path.'/edm:gonderiBilgileri/edm:gonderiTasiyan/edm:tuzelKisi/edm:vkn)'));
            }
            if ($method==='GetInvoiceStatusRequest' && str_contains($request->body(),$f::LEGACY_UUID)) {
                return Http::response('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault><faultstring>not found</faultstring><detail><RequestFault><ERROR_CODE>11017</ERROR_CODE></RequestFault></detail></s:Fault></s:Body></s:Envelope>',500);
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$seller::IDENTIFIER.'</VKN><UNVAN>EDM test</UNVAN><GB>'.$seller::GB.'</GB><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$f::UUID.'" ID="EA12026000000001"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$f::UUID.'" ID="EA12026000000001"><HEADER><EARCHIVE>true</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>LOAD - SUCCEED</STATUS><GIB_STATUS_CODE>-1</GIB_STATUS_CODE><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $client=new EdmTestClient;
        $r=$client->runArchiveControlledSmoke('2026-11-28','EA1',$c['xml_sha256'],$f::CONFIRM);
        $this->assertSame('draft_acknowledged',$r['load_status']);
        $this->assertSame('matched',$r['status_query']);
        $this->assertFalse($r['fiscal_success_confirmed']);
        $this->assertTrue($client->runArchiveControlledSmoke('2026-11-28','EA1',$c['xml_sha256'],$f::CONFIRM)['already_reserved']);
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::LEGACY_UUID,'load_status'=>'unconfirmed','diagnostic'=>'Lookup: EDM_11062']);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->assertDatabaseCount('orders',0);
    }

    public function test_archive_fault_code_explanation_is_visible_without_raw_provider_fault(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $account=$this->account();
        $c=$f::prepare('2026-11-28','EA1',\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL);
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::UUID,'account_revision'=>$account->revision,
            'issue_date'=>'2026-11-28','xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],
            'series_warnings'=>0,'recipient_warnings'=>0,'load_status'=>'unconfirmed','diagnostic'=>'Lookup: EDM_11062',
            'created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests(); Http::fake();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.edm.edit'))->assertOk()->assertSee('EDM web adresini almamış.')
            ->assertDontSee('e-Arşiv test PDF / XML ve durumunu sorgula');
        Http::assertNothingSent();
        $this->assertNull(\App\Services\Invoices\EdmFaultHints::archiveExplanation('Lookup: EDM_11047'));
        foreach(range(11060,11074) as $code) $this->assertNotNull(\App\Services\Invoices\EdmFaultHints::archiveExplanation('Lookup: EDM_'.$code));
    }

    public function test_archive_tracking_shows_fixed_ettn_before_load_only_on_sandbox_site(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $this->account();
        Http::preventStrayRequests();
        Http::fake();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.edm.edit'))->assertOk()
            ->assertSee('NEWTIC e-Arşiv test takibi')->assertSee($f::UUID)
            ->assertSee('kayıtlı e-Arşiv denemesi yok')->assertDontSee('e-Arşiv test PDF / XML ve durumunu sorgula');
        $this->assertDatabaseCount('edm_sandbox_trials',0);
        Http::assertNothingSent();
        config(['app.url'=>'https://another-shop.example.test']);
        $this->get(route('admin.edm.edit'))->assertOk()->assertDontSee('NEWTIC e-Arşiv test takibi')->assertDontSee($f::UUID);
    }

    public function test_manual_archive_order_load_is_gated_one_shot_and_reads_exact_documents(): void
    {
        $this->exerciseArchiveOrder('11111111111');
    }

    public function test_manual_identified_corporate_archive_order_keeps_recipient_identity(): void
    {
        $this->exerciseArchiveOrder('1234567890');
    }

    public function test_manual_identified_individual_archive_order_keeps_recipient_identity(): void
    {
        $this->exerciseArchiveOrder('10000000146');
    }

    public function test_new_domain_uses_own_verified_archive_sender_and_series_without_legacy_fixture(): void
    {
        $this->exerciseArchiveOrder('11111111111',true);
    }

    private function exerciseArchiveOrder(string $buyerId,bool $portable=false): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $smoke=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        $site=$portable?'https://new-store.example.invalid':$f::STAGING_URL;
        $sender=$portable?'1234567891':$f::IDENTIFIER;$gb=$portable?'urn:mail:gb@new-store.example.invalid':$f::GB;
        $series=$portable?'EA9':'EA1';
        config(['app.url'=>$site,'newtic.checkout_test_mode'=>true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $a=$this->account();
        $order=$this->dispatchOrder();
        $owner=\App\Models\User::factory()->create();
        $other=\App\Models\User::factory()->create();
        $order->forceFill(['invoice_type'=>strlen($buyerId)===10?'corporate':'individual',
            'billing_tckn'=>strlen($buyerId)===11&&$buyerId!=='11111111111'?$buyerId:null,
            'tax_number'=>strlen($buyerId)===10?$buyerId:null,'company_title'=>strlen($buyerId)===10?'Synthetic Buyer Ltd':null,
            'tax_office'=>strlen($buyerId)===10?'Esenler':null,'user_id'=>$owner->id])->save();
        $order->paytrAttempts()->update(['reconciliation_result'=>'callback_success','processed_at'=>now()]);
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $number=$series.'2026000000002';$xml=null;$uuid=null;$sent=false;
        $pdf="%PDF-1.4\nmock archive only\n%%EOF\n";
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$smoke,$number,$pdf,$buyerId,$site,$sender,$gb,$series,&$xml,&$uuid,&$sent){
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoadInvoiceRequest') {
                $doc=new \DOMDocument();$this->assertTrue($doc->loadXML($request->body(),LIBXML_NONET));
                $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                $path='//edm:LoadInvoiceRequest/INVOICE';
                $uuid=$xp->evaluate('string('.$path.'/@UUID)');
                $attempt=\App\Models\EdmSubmissionAttempt::query()->where('uuid',$uuid)->firstOrFail();
                $this->assertDatabaseHas('edm_archive_order_loads',['attempt_id'=>$attempt->id,'state'=>'transport_started']);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertSame($site,$xp->evaluate('string('.$path.'/HEADER/INTERNETSALESDETAILS/edm:webAdresi)'));
                $this->assertSame('2026-11-28',$xp->evaluate('string('.$path.'/HEADER/INTERNETSALESDETAILS/edm:odemeTarihi)'));
                $this->assertSame('1234567890',$xp->evaluate('string('.$path.'/HEADER/INTERNETSALESDETAILS/edm:gonderiBilgileri/edm:gonderiTasiyan/edm:tuzelKisi/edm:vkn)'));
                $this->assertSame($buyerId,$xp->evaluate('string('.$path.'/HEADER/RECEIVER)'));
                $this->assertSame($sender,$xp->evaluate('string('.$path.'/HEADER/SENDER)'));
                $this->assertSame($gb,$xp->evaluate('string('.$path.'/HEADER/FROM)'));
                $this->assertSame($series,$xp->evaluate('string('.$path.'/HEADER/INVOICESERIAL_REQUESTED)'));
                $xml=base64_decode($xp->evaluate('string('.$path.'/CONTENT)'),true);
                $this->assertStringContainsString($smoke::EMAIL,$xml);
                $this->assertStringNotContainsString('private@example.test',$xml);
                $this->assertStringNotContainsString('NOT_FOR_SUBMISSION',$xml);
                $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$xml);
            }
            if ($method==='SendInvoiceRequest') {
                $this->assertFalse($sent);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertStringContainsString($smoke::EMAIL,$request->body());
                $this->assertStringContainsString($buyerId,$request->body());
                $this->assertStringContainsString($sender,$request->body());
                $this->assertStringContainsString($gb,$request->body());
                $this->assertStringNotContainsString('<CONTENT>',$request->body());
                $this->assertDatabaseHas('edm_order_send_requests',['state'=>'transport_started']);
                $sent=true;
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'CheckUserRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$sender.'</VKN><UNVAN>Fixture Seller</UNVAN><GB>'.$gb.'</GB><SERIALLIST><SERIAL>'.$series.'</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$number.'"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>'.($sent?'SEND - SUCCEED':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$uuid.'" ID="'.$number.'"><HEADER><SENDER>'.$sender.'</SENDER><RECEIVER>'.$buyerId.'</RECEIVER><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?($sent?str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',$xml):$xml):$pdf).'</CONTENT></INVOICE>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$number.'"/>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $load=route('admin.invoices.archive-load',['order'=>$order->id]);
        $seller=['address'=>'Synthetic seller address','district'=>'Esenler','city'=>'İstanbul','tax_office'=>'Esenler','confirm_archive_load'=>1];
        $this->actingAs($admin)->post($load,$seller)->assertSessionHasErrors('invoice');
        Http::assertNothingSent();
        if ($portable) {
            $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderLoad::ready($a));
            $this->post(route('admin.edm.merchant'),$seller+['seller_id'=>$sender,'archive_series'=>$series,'confirm_synthetic'=>1])->assertSessionHasNoErrors();
            $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderLoad::ready($a));
            $this->assertFalse(\App\Services\Invoices\EdmMerchantProfile::proven($a,'EARSIVFATURA'));
            config(['app.url'=>'https://different.example.invalid']);
            $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderLoad::ready($a));
            config(['app.url'=>$site]);
        }
        $this->post(route('admin.invoices.order-preflight',['order'=>$order->id]),[
            'seller_id'=>$sender,'synthetic_confirm'=>1,'anonymous_test'=>$buyerId==='11111111111'?1:0,'save_metadata'=>1,
            'archive_series'=>$series,'confirm_metadata'=>1,'payment_date'=>'2026-11-28','dispatch_date'=>'2026-11-28',
            'carrier_vkn'=>'1234567890','carrier_title'=>'Synthetic Carrier',
        ])->assertOk();
        if (!$portable) {
        $c=$smoke::prepare('2026-11-28','EA1',$f::STAGING_URL);
        $trialNumber='EA12026000000001';
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'draft_acknowledged','allocated_invoice_id'=>$trialNumber,'status_query'=>'matched','xml_query'=>'matched',
            'pdf_query'=>'matched','created_at'=>now(),'updated_at'=>now()]);
        $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderLoad::ready($a));
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$trialNumber,'xml',$c['xml']);
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$trialNumber,'pdf',$pdf);
        }
        $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderLoad::ready($a));
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('EDM e-Arşiv test taslağı oluştur');
        $this->actingAs(\App\Models\User::factory()->create())->post($load,$seller)->assertForbidden();
        $this->actingAs($admin)->post($load,array_diff_key($seller,['confirm_archive_load'=>true]))->assertSessionHasErrors('confirm_archive_load');
        $this->post($load,$seller)->assertSessionHasNoErrors();
        $attempt=\App\Models\EdmSubmissionAttempt::query()->where('uuid',$uuid)->firstOrFail();
        $this->assertSame('EARSIVFATURA',$attempt->profile);
        $this->assertSame('draft_acknowledged',$attempt->last_load_result);
        $this->assertSame($number,$attempt->observed_invoice_number);
        $this->assertSame('unconfirmed',$attempt->last_lookup_state);
        $this->assertSame('outcome_unknown',$attempt->state);
        $this->assertDatabaseHas('edm_archive_order_loads',['attempt_id'=>$attempt->id,'state'=>'draft_acknowledged']);
        $this->post($load,$seller)->assertSessionHasErrors('invoice');
        $this->post(route('admin.invoices.documents.refresh',['attempt'=>$attempt->id]))->assertSessionHasNoErrors();
        $this->assertSame('matched_via_xml',$attempt->fresh()->last_lookup_state);
        $this->assertSame('provider_record_found',$attempt->fresh()->state);
        $this->get(route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'xml']))->assertOk()->assertSee($number);
        $this->assertSame($pdf,$this->get(route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'pdf']))->assertOk()->getContent());
        if (!$portable) $this->post(route('admin.invoices.send',['attempt'=>$attempt->id]),['confirm_send'=>1])->assertSessionHasErrors('invoice');
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->assertDatabaseCount('edm_order_send_requests',0);
        $share=route('admin.invoices.test-documents.share',['attempt'=>$attempt->id]);
        $revoke=route('admin.invoices.test-documents.revoke',['attempt'=>$attempt->id]);
        $download=route('account.orders.test-invoice',['order'=>$order,'format'=>'pdf']);
        $this->actingAs($owner)->get($download)->assertNotFound();
        $this->post($share,['confirm_test_share'=>1])->assertForbidden();
        $this->actingAs($admin)->post($share,[])->assertSessionHasErrors('confirm_test_share');
        $this->post($share,['confirm_test_share'=>1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('edm_test_document_shares',['order_id'=>$order->id,'customer_id'=>$owner->id,'attempt_id'=>$attempt->id,'revoked_at'=>null]);
        $this->actingAs($other)->get($download)->assertNotFound();
        $this->actingAs($owner)->get(route('account.index'))->assertOk()->assertSee('EDM test taslağı belgeleri');
        $response=$this->get($download)->assertOk()->assertHeader('Content-Disposition','attachment; filename="NEWTIC-TEST-TASLAK-'.$number.'.pdf"');
        $this->assertSame($pdf,$response->getContent());
        $this->get(route('account.orders.test-invoice',['order'=>$order,'format'=>'xml']))->assertOk()->assertSee($number);
        $order->forceFill(['user_id'=>$other->id])->save();
        $this->get($download)->assertNotFound();
        $this->actingAs($other)->get($download)->assertNotFound();
        $order->forceFill(['user_id'=>$owner->id])->save();
        $this->actingAs($admin)->post($revoke)->assertSessionHasNoErrors();
        $this->actingAs($owner)->get($download)->assertNotFound();
        $this->actingAs($admin)->post($share,['confirm_test_share'=>1])->assertSessionHasNoErrors();
        if (!$portable) {
        $fixtureSigned=str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$trialNumber,$c['xml']));
        DB::table('edm_archive_final_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,
            'invoice_id'=>$trialNumber,'draft_xml_sha256'=>hash('sha256',$c['xml']),'send_state'=>'accepted_for_processing',
            'portal_state'=>'send_succeeded','signature_present'=>true,
            'final_xml_sha256'=>hash('sha256',$fixtureSigned),'final_pdf_sha256'=>hash('sha256',$pdf),
            'final_xml_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($fixtureSigned)),
            'final_pdf_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($pdf)),
            'created_at'=>now(),'updated_at'=>now()]);
        }
        $this->assertTrue(\App\Services\Invoices\EdmOrderSend::archiveReady($a));
        $this->post(route('admin.invoices.send',['attempt'=>$attempt->id]),['confirm_send'=>1])->assertSessionHasNoErrors();
        $this->assertTrue($sent);
        if ($portable) {
            $this->assertDatabaseCount('edm_sandbox_trials',0);
            $this->assertTrue(\App\Services\Invoices\EdmMerchantProfile::proven($a,'EARSIVFATURA'));
        }
        $this->assertSame('send_succeeded',$attempt->fresh()->last_portal_state);
        $this->assertDatabaseHas('edm_order_document_revisions',['attempt_id'=>$attempt->id,'format'=>'xml','sha256'=>hash('sha256',$xml)]);
        $this->post(route('admin.invoices.send',['attempt'=>$attempt->id]),['confirm_send'=>1])->assertSessionHasErrors('invoice');
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        $this->actingAs($owner)->get($download)->assertNotFound();
        $this->actingAs($admin)->post($share,['confirm_test_share'=>1])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get($download)->assertOk()->assertHeader('Content-Disposition','attachment; filename="NEWTIC-TEST-NIHAI-'.$number.'.pdf"');
        $this->account();
        $this->actingAs($owner)->get($download)->assertNotFound();
        $this->actingAs($admin);
        $this->get(route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'xml']))->assertNotFound();
    }

    public function test_archive_final_smoke_is_single_use_and_preserves_draft_evidence(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        $seller=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$seller::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $a=$this->account();
        $number='EA12026000000001';
        $c=$f::prepare('2026-11-28','EA1',$seller::STAGING_URL);
        $draftXml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$c['xml']);
        $finalXml=str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',$draftXml);
        $this->assertNotSame($draftXml,$finalXml);
        $sent=false;$signedAvailable=false;$pdfVersion='final';
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::UUID,'account_revision'=>$a->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'draft_acknowledged','allocated_invoice_id'=>$number,'created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$seller,$number,$draftXml,$finalXml,&$sent,&$signedAvailable,&$pdfVersion){
            $method=$request->header('SOAPAction')[0];
            if ($method==='SendInvoiceRequest') {
                $this->assertFalse($sent);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertDatabaseHas('edm_archive_final_trials',['uuid'=>$f::UUID,'send_state'=>'transport_started']);
                $this->assertStringContainsString($f::UUID,$request->body());
                $this->assertStringContainsString($f::EMAIL,$request->body());
                $this->assertStringNotContainsString('<CONTENT>',$request->body());
                $sent=true;
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$f::UUID.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>'.($sent?'SEND - SUCCEED':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$f::UUID.'" ID="'.$number.'"><HEADER><SENDER>'.$seller::IDENTIFIER.'</SENDER><RECEIVER>11111111111</RECEIVER><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?($sent&&$signedAvailable&&str_contains($request->body(),'<ISARCHIVED>true</ISARCHIVED>')?$finalXml:$draftXml):"%PDF-1.4\n".($sent?$pdfVersion:'draft')."\n%%EOF\n").'</CONTENT></INVOICE>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$f::UUID.'" ID="'.$number.'"/>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $client=new EdmTestClient;
        $this->artisan('edm:archive-smoke-send',['confirmation'=>'NO'])->assertExitCode(1);
        Http::assertNothingSent();
        $result=$client->runArchiveSmokeFinalSend('SEND-ONE-SYNTHETIC-ARCHIVE-DRAFT');
        $this->assertTrue($sent);
        $this->assertSame('accepted_for_processing',$result['send_state']);
        $this->assertSame('send_succeeded',$result['portal_state']);
        $this->assertTrue($result['archive_flag_conflict']);
        $this->assertFalse($result['signature_present']);
        $this->assertTrue($result['post_send_artifacts_matched']);
        $this->assertFalse($result['final_artifacts_matched']);
        $this->assertTrue(\App\Services\Invoices\EdmOrderSend::archiveReady($a));
        $this->assertDatabaseHas('edm_archive_final_observations',['uuid'=>$f::UUID,'signature_present'=>false]);
        $signedAvailable=true;
        $result=$client->refreshArchiveSmokeFinalStatus();
        $this->assertTrue($result['signature_present']);
        $this->assertTrue($result['final_artifacts_matched']);
        Http::assertSent(fn($r)=>$r->hasHeader('SOAPAction','GetInvoiceRequest')&&str_contains($r->body(),'<DIRECTION>OUT-EARCHIVE</DIRECTION>')&&str_contains($r->body(),'<ISARCHIVED>true</ISARCHIVED>'));
        $this->assertFalse($result['signature_verified']);
        $this->assertFalse($result['fiscal_success_confirmed']);
        $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'status_query'=>'matched_via_xml']);
        $this->assertDatabaseHas('edm_sandbox_documents',['uuid'=>$f::UUID,'format'=>'xml','sha256'=>hash('sha256',$draftXml)]);
        $this->assertDatabaseHas('edm_archive_final_trials',['uuid'=>$f::UUID,'final_xml_sha256'=>hash('sha256',$finalXml)]);
        $pdfVersion='regenerated';
        $result=$client->refreshArchiveSmokeFinalStatus();
        $this->assertTrue($result['final_artifacts_matched']);
        $this->assertDatabaseHas('edm_archive_final_trials',['uuid'=>$f::UUID,'final_pdf_sha256'=>hash('sha256',"%PDF-1.4\nfinal\n%%EOF\n")]);
        $this->assertDatabaseHas('edm_archive_final_observations',['uuid'=>$f::UUID,'pdf_sha256'=>hash('sha256',"%PDF-1.4\nregenerated\n%%EOF\n")]);
        $url=route('admin.edm.archive.final.download',['format'=>'xml']);
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->get($url)->assertForbidden();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.edm.edit'))->assertOk()->assertSee('NEWTIC e-Arşiv nihai test takibi')->assertSee('Nihai test XML indir');
        $this->assertSame($finalXml,$this->get($url)->assertOk()->getContent());
        $this->post(route('admin.edm.archive.final.refresh'))->assertSessionHasNoErrors();

        $client->runArchiveSmokeFinalSend('SEND-ONE-SYNTHETIC-ARCHIVE-DRAFT');
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'));
        $this->assertDatabaseCount('orders',0);
    }

    public function test_status_monitor_is_bounded_read_only_and_skips_other_accounts_and_live_orders(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $old=$this->claim($this->draft(),$this->account());
        $a=$this->account();
        $draft=$this->draft();$attempt=$this->claim($draft,$a);
        $liveDraft=$this->draft();$live=$this->claim($liveDraft,$a);
        Order::findOrFail($liveDraft->order_id)->forceFill(['is_test'=>false])->save();
        $fresh=$this->claim($this->draft(),$a);$fresh->forceFill(['last_lookup_at'=>now()])->save();
        $expired=$this->claim($this->draft(),$a);$expired->forceFill(['created_at'=>now()->subDays(8)])->save();
        $other=$this->claim($this->draft(),$a);
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="A012026000000305"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>SEND - SUCCEED</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>');
        $monitor=new \App\Services\Invoices\EdmStatusMonitor;
        $this->assertSame(['checked'=>1,'failed'=>0,'final_checked'=>false],$monitor->run(new EdmTestClient,1));
        $this->assertSame('send_succeeded',$attempt->fresh()->last_portal_state);
        foreach ([$old,$live,$expired,$other] as $row) $this->assertNull($row->fresh()->last_lookup_at);
        config(['newtic.checkout_test_mode'=>false]);
        $this->assertSame(['checked'=>0,'failed'=>0,'final_checked'=>false],$monitor->run(new EdmTestClient));
        Http::assertSentCount(3);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_archive_automatic_draft_is_opt_in_current_account_and_one_shot(): void
    {
        $this->exerciseAutomaticArchive('11111111111');
    }

    public function test_identified_archive_automation_requires_separate_consent(): void
    {
        $this->exerciseAutomaticArchive('1234567890');
    }

    private function exerciseAutomaticArchive(string $buyerId): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $smoke=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        $automation=new \App\Services\Invoices\EdmArchiveAutomation;
        config(['app.url'=>$f::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $a=$this->account();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $old=$this->dispatchOrder();
        $order=$this->dispatchOrder();
        foreach ([$old,$order] as $o) {
            $o->forceFill(['invoice_type'=>$buyerId==='11111111111'?'individual':'corporate','billing_tckn'=>null,
                'tax_number'=>$buyerId==='11111111111'?null:$buyerId,'company_title'=>$buyerId==='11111111111'?null:'Synthetic Buyer Ltd',
                'tax_office'=>$buyerId==='11111111111'?null:'Esenler'])->save();
            $o->paytrAttempts()->update(['reconciliation_result'=>'callback_success','processed_at'=>now()]);
        }
        $c=$smoke::prepare('2026-11-28','EA1',$f::STAGING_URL);
        $number='EA12026000000001';
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'draft_acknowledged','allocated_invoice_id'=>$number,'status_query'=>'matched','xml_query'=>'matched',
            'pdf_query'=>'matched','created_at'=>now(),'updated_at'=>now()]);
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$number,'xml',$c['xml']);
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$number,'pdf',"%PDF-1.4\nfixture\n%%EOF\n");
        $uuid=null;$loaded='EA12026000000002';$xml=null;$sent=false;
        $pdf="%PDF-1.4\nfixture\n%%EOF\n";
        $finalAutomation=new \App\Services\Invoices\EdmArchiveFinalAutomation;
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$smoke,$loaded,$order,$pdf,$buyerId,&$uuid,&$xml,&$sent){
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoadInvoiceRequest') {
                $doc=new \DOMDocument();$this->assertTrue($doc->loadXML($request->body(),LIBXML_NONET));
                $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                $uuid=$xp->evaluate('string(//edm:LoadInvoiceRequest/INVOICE/@UUID)');
                $this->assertDatabaseHas('edm_archive_automation_requests',['order_id'=>$order->id,'state'=>'processing']);
                $this->assertDatabaseHas('edm_archive_order_loads',['order_id'=>$order->id,'state'=>'transport_started']);
                $this->assertSame(0,DB::transactionLevel());
                $xml=base64_decode($xp->evaluate('string(//edm:LoadInvoiceRequest/INVOICE/CONTENT)'),true);
                $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$loaded,$xml);
            }
            if ($method==='SendInvoiceRequest') {
                $this->assertFalse($sent);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertStringContainsString($smoke::EMAIL,$request->body());
                $this->assertDatabaseHas('edm_archive_automation_requests',['order_id'=>$order->id,'final_state'=>'processing']);
                $this->assertDatabaseHas('edm_order_send_requests',['state'=>'transport_started']);
                $sent=true;
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'CheckUserRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$f::IDENTIFIER.'</VKN><UNVAN>Fixture Seller</UNVAN><GB>'.$f::GB.'</GB><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$uuid.'" ID="'.$loaded.'"><HEADER><EARCHIVE>true</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>'.($sent?'SEND - SUCCEED':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"><HEADER><SENDER>'.$f::IDENTIFIER.'</SENDER><RECEIVER>'.$buyerId.'</RECEIVER><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?($sent?str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',$xml):$xml):$pdf).'</CONTENT></INVOICE>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"/>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $this->assertSame(['processed'=>0,'acknowledged'=>0,'blocked'=>0],$automation->process(new EdmTestClient));
        Http::assertNothingSent();
        $settings=route('admin.invoices.archive-automation');
        $seller=['enabled'=>1,'address'=>'Test seller address','district'=>'Esenler','city'=>'İstanbul','tax_office'=>'Esenler','confirm_test'=>1];
        $this->actingAs(\App\Models\User::factory()->create())->post($settings,$seller)->assertForbidden();
        DB::table('order_status_changes')->insert(['order_id'=>$old->id,'from_status'=>'shipped','to_status'=>'completed','source'=>'admin','created_at'=>now()->subMinute()]);
        $this->actingAs($admin)->post($settings,$seller)->assertSessionHasNoErrors();
        $this->assertSame(['processed'=>0,'accepted'=>0,'blocked'=>0],$finalAutomation->process(new EdmTestClient));
        $this->post($settings,$seller+['final_enabled'=>1])->assertSessionHasErrors('confirm_final');
        $fixtureSigned=str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$c['xml']));
        DB::table('edm_archive_final_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,'invoice_id'=>$number,
            'draft_xml_sha256'=>hash('sha256',$c['xml']),'send_state'=>'accepted_for_processing','portal_state'=>'send_succeeded','signature_present'=>true,
            'final_xml_sha256'=>hash('sha256',$fixtureSigned),'final_pdf_sha256'=>hash('sha256',$pdf),
            'final_xml_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($fixtureSigned)),
            'final_pdf_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($pdf)),
            'created_at'=>now(),'updated_at'=>now()]);
        $this->post($settings,$seller+['identified_enabled'=>1])->assertSessionHasErrors('confirm_identified');
        $this->assertFalse(\App\Services\Invoices\EdmArchiveAutomation::allows((object)['identified_enabled'=>false],'archive_candidate'));
        $this->post($settings,$seller+['final_enabled'=>1,'confirm_final'=>1,'identified_enabled'=>$buyerId==='11111111111'?0:1,'confirm_identified'=>1])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        DB::table('order_status_changes')->insert(['order_id'=>$order->id,'from_status'=>'shipped','to_status'=>'completed','source'=>'admin','created_at'=>now()]);
        foreach ([$old,$order] as $o) {
            $this->post(route('admin.invoices.order-preflight',['order'=>$o->id]),[
                'seller_id'=>$f::IDENTIFIER,'synthetic_confirm'=>1,'anonymous_test'=>$buyerId==='11111111111'?1:0,'save_metadata'=>1,
                'archive_series'=>'EA1','confirm_metadata'=>1,'payment_date'=>'2026-11-28','dispatch_date'=>'2026-11-28',
                'carrier_vkn'=>'1234567890','carrier_title'=>'Synthetic Carrier',
            ])->assertOk();
        }
        $this->assertSame(['processed'=>1,'acknowledged'=>1,'blocked'=>0],$automation->process(new EdmTestClient));
        $this->assertDatabaseHas('edm_archive_automation_requests',['order_id'=>$order->id,'state'=>'acknowledged']);
        $this->assertDatabaseMissing('edm_archive_automation_requests',['order_id'=>$old->id]);
        $this->assertSame(['processed'=>0,'acknowledged'=>0,'blocked'=>0],$automation->process(new EdmTestClient));
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->assertSame(['processed'=>1,'accepted'=>1,'blocked'=>0],$finalAutomation->process(new EdmTestClient));
        $this->assertDatabaseHas('edm_archive_automation_requests',['order_id'=>$order->id,'final_state'=>'accepted_for_processing']);
        $this->assertSame(['processed'=>0,'accepted'=>0,'blocked'=>0],$finalAutomation->process(new EdmTestClient));
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        $this->post($settings,['enabled'=>0])->assertSessionHasNoErrors();
        $this->assertSame(['processed'=>0,'accepted'=>0,'blocked'=>0],$finalAutomation->process(new EdmTestClient));
        $this->assertNull(\App\Services\Invoices\EdmArchiveAutomation::configuration($a));
        $this->assertDatabaseCount('edm_archive_order_loads',1);
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('Otomatik e-Arşiv test taslakları');
    }

    public function test_isolated_real_service_order_trial_uses_single_transport_and_no_checkout(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $smoke=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        config(['app.url'=>$f::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $a=$this->account();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $c=$smoke::prepare('2026-11-28','EA1',$f::STAGING_URL);
        $number='EA12026000000001';$loaded='EA12026000000002';
        $pdf="%PDF-1.4\nfixture\n%%EOF\n";
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'draft_acknowledged','allocated_invoice_id'=>$number,'status_query'=>'matched','xml_query'=>'matched',
            'pdf_query'=>'matched','created_at'=>now(),'updated_at'=>now()]);
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$number,'xml',$c['xml']);
        \App\Services\Invoices\EdmSandboxDocuments::store($smoke::UUID,$a->revision,$number,'pdf',$pdf);
        $signed=str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$c['xml']));
        DB::table('edm_archive_final_trials')->insert(['uuid'=>$smoke::UUID,'account_revision'=>$a->revision,'invoice_id'=>$number,
            'draft_xml_sha256'=>hash('sha256',$c['xml']),'send_state'=>'accepted_for_processing','portal_state'=>'send_succeeded','signature_present'=>true,
            'final_xml_sha256'=>hash('sha256',$signed),'final_pdf_sha256'=>hash('sha256',$pdf),
            'final_xml_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($signed)),
            'final_pdf_ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($pdf)),
            'created_at'=>now(),'updated_at'=>now()]);
        $uuid=null;$xml=null;$sent=false;
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$smoke,$loaded,$pdf,&$uuid,&$xml,&$sent){
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoadInvoiceRequest') {
                $doc=new \DOMDocument();$this->assertTrue($doc->loadXML($request->body(),LIBXML_NONET));
                $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                $uuid=$xp->evaluate('string(//edm:LoadInvoiceRequest/INVOICE/@UUID)');
                $xml=base64_decode($xp->evaluate('string(//edm:LoadInvoiceRequest/INVOICE/CONTENT)'),true);
                $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$loaded,$xml);
                $this->assertDatabaseHas('edm_order_acceptance_trials',['state'=>'load_started']);
                $this->assertSame(0,DB::transactionLevel());
            }
            if ($method==='SendInvoiceRequest') {
                $this->assertFalse($sent);$sent=true;
                $this->assertDatabaseHas('edm_order_acceptance_trials',['state'=>'send_started']);
                $this->assertStringContainsString($smoke::EMAIL,$request->body());
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$f::IDENTIFIER.'</VKN><UNVAN>Fixture Seller</UNVAN><GB>'.$f::GB.'</GB><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$uuid.'" ID="'.$loaded.'"><HEADER><EARCHIVE>false</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>'.($sent?'SEND - SUCCEED':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"><HEADER><SENDER>'.$f::IDENTIFIER.'</SENDER><RECEIVER>11111111111</RECEIVER><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?($sent?str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',$xml):$xml):$pdf).'</CONTENT></INVOICE>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$loaded.'"/>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $service=new \App\Services\Invoices\EdmOrderAcceptance;
        $this->artisan('edm:order-acceptance',['confirmation'=>'NO'])->assertExitCode(1);
        Http::assertNothingSent();
        $r=$service->run('RUN-ONE-ISOLATED-ARCHIVE-ORDER',new EdmTestClient);
        $this->assertSame('send_accepted',$r['state'],$r['diagnostic']??'');
        $this->assertSame('send_succeeded',$r['portal']);
        $this->assertSame('matched',$r['xml']);$this->assertSame('matched',$r['pdf']);
        $this->assertTrue($r['signature_present']);$this->assertFalse($r['signature_verified']);
        $this->assertDatabaseHas('orders',['order_number'=>'NEWTIC-EDM-ACCEPTANCE-01','is_test'=>true,'user_id'=>null]);
        $this->assertDatabaseCount('orders',1);
        $service->run('RUN-ONE-ISOLATED-ARCHIVE-ORDER',new EdmTestClient);
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        $this->assertDatabaseCount('orders',1);
        $this->assertDatabaseCount('edm_order_acceptance_trials',1);
    }

    public function test_live_endpoint_rejects_test_and_untrusted_hosts(): void
    {
        $v=\App\Services\Invoices\EdmLiveEndpoint::class;
        $this->assertSame('https://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc',$v::validate('https://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc'));
        foreach ([EdmTestClient::ENDPOINT,'http://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc','https://portal2.edmbilisim.com.tr.evil.invalid/EFaturaEDM/EFaturaEDM.svc','https://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc?wsdl','https://user:pass@portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc'] as $bad) {
            try {$v::validate($bad);$this->fail('Invalid endpoint allowed');}catch(DomainException){}
        }
    }

    public function test_live_archive_uses_separate_verified_account_and_real_email_once(): void
    {
        $this->exerciseLiveInvoice(false);
    }
    public function test_live_einvoice_uses_verified_merchant_and_recipient(): void
    {
        $this->exerciseLiveInvoice(true);
    }
    public function test_live_anonymous_consumer_requires_explicit_confirmation(): void
    {
        $this->exerciseLiveInvoice(false,true);
    }
    private function exerciseLiveInvoice(bool $einvoice,bool $anonymous=false): void
    {
        $template=null;
        if ($einvoice) {
            $path=getenv('NEWTIC_EDM_SECOND_XSLT');
            if (!$path) $this->markTestSkipped('Official pinned XSLT required');
            $template=file_get_contents($path);
        }
        config(['app.url'=>'https://live-shop.example.invalid','newtic.checkout_test_mode'=>false]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $endpoint='https://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc';
        $seller='1234567891';$buyer=$anonymous?'11111111111':'1234567890';$gb='urn:mail:gb@seller.example.invalid';
        $alias=$einvoice?'urn:mail:pk@buyer.example.invalid':'customer@example.com';
        $series=$einvoice?'NT9':'EA9';$number=$series.'2026000000001';$profile=$einvoice?'TEMELFATURA':'EARSIVFATURA';
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->account();
        $o=$this->dispatchOrder('completed',true,false);
        $owner=\App\Models\User::factory()->create();
        $o->forceFill(['invoice_type'=>$anonymous?'individual':'corporate','tax_number'=>$anonymous?null:$buyer,'billing_tckn'=>null,'company_title'=>$anonymous?null:'Fixture buyer','tax_office'=>$anonymous?null:'Esenler','customer_email'=>'customer@example.com','user_id'=>$owner->id])->save();
        $o->paytrAttempts()->update(['reconciliation_result'=>'callback_success','processed_at'=>now()]);
        $testOrder=$this->dispatchOrder();
        $sent=false;$xml=null;$uuid=null;
        Http::preventStrayRequests();
        Http::fake([$endpoint=>function($req)use($seller,$buyer,$gb,$alias,$series,$number,$profile,$einvoice,&$sent,&$xml,&$uuid){
            $m=$req->header('SOAPAction')[0];
            if ($m==='LoginRequest') {
                $this->assertStringContainsString('<USER_NAME>live-fixture</USER_NAME>',$req->body());
                $this->assertStringNotContainsString('<USER_NAME>fixture</USER_NAME>',$req->body());
            }
            if ($m==='LoadInvoiceRequest') {
                $this->assertSame(0,DB::transactionLevel());
                $this->assertDatabaseHas('edm_live_invoices',['load_state'=>'transport_started']);
                $doc=new \DOMDocument();$this->assertTrue($doc->loadXML($req->body(),LIBXML_NONET));
                $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                $base='//edm:LoadInvoiceRequest/INVOICE';
                $uuid=$xp->evaluate('string('.$base.'/@UUID)');
                $this->assertSame($seller,$xp->evaluate('string('.$base.'/HEADER/SENDER)'));
                $this->assertSame($buyer,$xp->evaluate('string('.$base.'/HEADER/RECEIVER)'));
                $this->assertSame($alias,$xp->evaluate('string('.$base.'/HEADER/TO)'));
                $xml=base64_decode($xp->evaluate('string('.$base.'/CONTENT)'),true);
                $this->assertStringNotContainsString('NOT_FOR_SUBMISSION',$xml);
                if (!$einvoice) $this->assertStringContainsString('customer@example.com',$xml);
                $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$xml);
            }
            if ($m==='SendInvoiceRequest') {
                $this->assertFalse($sent);$sent=true;
                $this->assertDatabaseHas('edm_live_invoices',['send_state'=>'transport_started']);
                $this->assertStringContainsString($alias,$req->body());
                $this->assertSame(0,DB::transactionLevel());
            }
            $flag='false';$bit=$einvoice?'0':'1';
            $body=match($m){
                'LoginRequest'=>'<SESSION_ID>live-fixture-session</SESSION_ID>',
                'CheckCounterRequest'=>'<COUNTER_LEFT>10</COUNTER_LEFT>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$seller.'</VKN><UNVAN>Fixture seller</UNVAN><GB>'.$gb.'</GB><SERIALLIST><SERIAL>'.$series.'</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>'.$bit.'</EARCHIVEFLAG><INTERNETFLAG>'.$bit.'</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'CheckUserRequest'=>$einvoice?'<USER><IDENTIFIER>'.$buyer.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$alias.'</ALIAS></USER>':'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$number.'"/>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$uuid.'" ID="'.$number.'"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>'.$flag.'</EARCHIVE><PROFILEID>'.$profile.'</PROFILEID></HEADER><STATUS>'.($sent?'SEND - SUCCEED':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$uuid.'" ID="'.$number.'"><HEADER><SENDER>'.$seller.'</SENDER><RECEIVER>'.$buyer.'</RECEIVER><PROFILEID>'.$profile.'</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($req->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?($sent?str_replace('</Invoice>','<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"/></Invoice>',$xml):$xml):"%PDF-1.4\nfixture\n%%EOF\n").'</CONTENT></INVOICE>',
                default=>throw new \RuntimeException('Unexpected operation'),
            };
            return Http::response($this->soap(substr($m,0,-7),$body));
        }]);
        $config=new \App\Services\Invoices\EdmLiveConfiguration;
        $config->configure($admin->id,['endpoint'=>$endpoint,'username'=>'live-fixture','password'=>'live-secret','seller_id'=>$seller,'address'=>'Seller address',
            'district'=>'Esenler','city'=>'İstanbul','tax_office'=>'Esenler',($einvoice?'einvoice_series':'archive_series')=>$series],$template);
        Http::assertNotSent(fn($r)=>in_array($r->header('SOAPAction')[0],['LoadInvoiceRequest','SendInvoiceRequest'],true));
        $this->assertFalse(\App\Services\Invoices\EdmLiveConfiguration::active());
        $this->assertStringNotContainsString('live-secret',DB::table('edm_live_accounts')->value('password'));
        $this->actingAs(\App\Models\User::factory()->create())->get(route('admin.edm.live'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.edm.live'))->assertOk()->assertDontSee('live-secret')->assertDontSee($testOrder->order_number);
        $this->post(route('admin.edm.live.select'),['mode'=>'live'])->assertSessionHasErrors('edm');
        $this->post(route('admin.edm.live.select'),['mode'=>'live','confirm_live'=>1])->assertSessionHasNoErrors();
        $svc=new \App\Services\Invoices\EdmLiveInvoiceService;
        $input=['confirm_metadata'=>true,'payment_date'=>'2026-11-28','dispatch_date'=>'2026-11-28','carrier_vkn'=>'1234567890','carrier_title'=>'Fixture carrier'];
        try {$svc->load($testOrder->id,$admin->id,$input);$this->fail('Test order accepted');}catch(DomainException){}
        if ($anonymous) {
            try {$svc->load($o->id,$admin->id,$input);$this->fail('Unconfirmed anonymous order allowed');}catch(DomainException){}
            $input['confirm_anonymous_consumer']=true;
        }
        $result=$svc->load($o->id,$admin->id,$input);
        $this->assertTrue($result['accepted']);
        $id=$result['id'];
        try {$svc->load($o->id,$admin->id,$input);$this->fail('Duplicate load allowed');}catch(DomainException){}
        $this->assertTrue($svc->send($id,$admin->id));
        try {$svc->send($id,$admin->id);$this->fail('Duplicate send allowed');}catch(DomainException){}
        $this->assertSame('send_succeeded',$svc->refresh($id)['portal']);
        $this->assertSame($number,$svc->download($id,'pdf')['number']);
        $url=route('account.orders.live-invoice',['order'=>$o,'format'=>'pdf']);
        $this->actingAs($owner)->get($url)->assertOk();
        $this->actingAs(\App\Models\User::factory()->create())->get($url)->assertNotFound();
        $this->assertDatabaseCount('edm_live_invoices',1);
        $this->assertDatabaseCount('edm_submission_attempts',0);
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->url()===EdmTestClient::ENDPOINT);
        $config->select($admin->id,false);
        $this->assertFalse(\App\Services\Invoices\EdmLiveConfiguration::active());
    }

    public function test_archive_trial_summary_is_redacted_and_read_only(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $account=$this->account();
        Http::preventStrayRequests();Http::fake();
        $this->artisan('edm:archive-trial-summary')->expectsOutput('{"draft":"no_trial","status":"unconfirmed","xml":"unconfirmed","pdf":"unconfirmed","code":null}')->assertExitCode(0);
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::UUID,'account_revision'=>$account->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>str_repeat('a',64),'request_sha256'=>str_repeat('b',64),'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'unconfirmed','diagnostic'=>'Lookup: EDM_11062','created_at'=>now(),'updated_at'=>now()]);
        $this->artisan('edm:archive-trial-summary')->expectsOutput('{"draft":"unconfirmed","status":"unconfirmed","xml":"unconfirmed","pdf":"unconfirmed","code":"EDM_11062"}')->assertExitCode(0);
        $this->assertDatabaseCount('edm_sandbox_trials',1);
        Http::assertNothingSent();
        config(['app.url'=>'https://other.example.test']);
        $this->artisan('edm:archive-trial-summary')->assertExitCode(1);
    }

    public function test_archive_readback_matches_identity_money_and_admin_only_artifacts(): void
    {
        $f=\App\Services\Invoices\EdmArchiveSmokeFixture::class;
        $seller=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$seller::STAGING_URL,'newtic.checkout_test_mode'=>true]);
        $account=$this->account();
        $number='EA12026000000001';
        $c=$f::prepare('2026-11-28','EA1',$seller::STAGING_URL);
        $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$c['xml']);
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::UUID,'account_revision'=>$account->revision,'issue_date'=>'2026-11-28',
            'xml_sha256'=>$c['xml_sha256'],'request_sha256'=>$c['request_sha256'],'series_warnings'=>0,'recipient_warnings'=>0,
            'load_status'=>'draft_acknowledged','allocated_invoice_id'=>$number,'created_at'=>now(),'updated_at'=>now()]);
        $statusAvailable=false;$archiveFlag='false';$statusNumber=$number;$pdfVersion='first';
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$seller,$number,$xml,&$statusAvailable,&$archiveFlag,&$statusNumber,&$pdfVersion){
            $method=$request->header('SOAPAction')[0];
            if ($method==='GetInvoiceStatusRequest'&&!$statusAvailable) return Http::response($this->soap('GetInvoiceStatus',''));
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$f::UUID.'" ID="'.$statusNumber.'"><HEADER><EARCHIVE>'.$archiveFlag.'</EARCHIVE><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><STATUS>LOAD - SUCCEED</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$f::UUID.'" ID="'.$number.'"><HEADER><SENDER>'.$seller::IDENTIFIER.'</SENDER><RECEIVER>11111111111</RECEIVER><PROFILEID>EARSIVFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?$xml:"%PDF-1.4\n".$pdfVersion."\n%%EOF\n").'</CONTENT></INVOICE>',
                default=>throw new \RuntimeException('Unexpected SOAP mutation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $r=(new EdmTestClient)->refreshArchiveSmokeDocuments();
        $this->assertSame('unconfirmed',$r['status_query']);
        $this->assertSame('Lookup: STATUS_EMPTY',$r['status_diagnostic']);
        $this->assertSame('matched',$r['xml_query']);
        $this->assertSame('matched',$r['pdf_query']);
        $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderLoad::ready($account));
        $pdfVersion='second';
        $statusAvailable=true;
        $statusNumber='EA12026000000002';
        $r=(new EdmTestClient)->refreshArchiveSmokeDocuments();
        $this->assertSame('unconfirmed',$r['status_query']);
        $this->assertSame('Lookup: STATUS_ARCHIVE_CORROBORATION_MISMATCH',$r['status_diagnostic']);
        $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderLoad::ready($account));
        $this->assertDatabaseHas('edm_archive_pdf_revisions',['uuid'=>$f::UUID,'sha256'=>hash('sha256',"%PDF-1.4\nfirst\n%%EOF\n")]);
        $this->assertDatabaseHas('edm_sandbox_documents',['uuid'=>$f::UUID,'format'=>'pdf','sha256'=>hash('sha256',"%PDF-1.4\nsecond\n%%EOF\n")]);
        $statusNumber=$number;
        $r=(new EdmTestClient)->refreshArchiveSmokeDocuments();
        $this->assertSame('matched_via_xml',$r['status_query']);
        $this->assertSame('Lookup: STATUS_ARCHIVE_FLAG_CONFLICT',$r['status_diagnostic']);
        $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderLoad::ready($account));
        $this->assertFalse($r['fiscal_success_confirmed']);
        $archiveFlag='true';
        $r=(new EdmTestClient)->refreshArchiveSmokeDocuments();
        $this->assertSame('matched',$r['status_query']);
        $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderLoad::ready($account));
        $this->assertSame('matched',$r['xml_query']);
        $this->assertSame('matched',$r['pdf_query']);
        $this->assertSame('not_reported',$r['archive_report']);
        $this->assertFalse($r['signature_element_present']);
        $this->assertFalse($r['fiscal_success_confirmed']);
        $this->assertDatabaseCount('edm_sandbox_documents',2);
        $url=route('admin.edm.sandbox.download',['uuid'=>$f::UUID,'format'=>'xml']);
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->get($url)->assertForbidden();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Content-Type','application/xml');
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->account();$this->get($url)->assertNotFound();
    }

    public function test_unknown_portal_token_visible_to_admin_does_not_unlock_send(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $number='A012026000000305';
        (new EdmSubmissionJournal)->recordLoadObservation($attempt->id,$attempt->account_revision,true,$number);
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>DRAFT - EXAMPLE_UNKNOWN</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>');
        $updated=(new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
        $this->assertSame('unknown',$updated->last_portal_state);
        $this->assertSame('DRAFT - EXAMPLE_UNKNOWN',$updated->last_portal_token);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()
            ->assertSee('DRAFT - EXAMPLE_UNKNOWN')->assertSee('Nihai gönderim şu anda kapalı')
            ->assertDontSee('EDM gönderimini başlat');
        Http::assertSentCount(3);
    }

    public function test_verified_draft_displays_send_control(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $number='A012026000000305';
        (new EdmSubmissionJournal)->recordLoadObservation($attempt->id,$attempt->account_revision,true,$number);
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>DRAFT</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>');
        $updated=(new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
        $this->assertSame('draft',$updated->last_portal_state);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()->assertSee('EDM gönderimini başlat');
        Http::assertSentCount(3);
    }

    public function test_edm_loaded_draft_displays_send_control_without_sending(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $number='A012026000000305';
        (new EdmSubmissionJournal)->recordLoadObservation($attempt->id,$attempt->account_revision,true,$number);
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>LOAD - SUCCEED</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>');
        $updated=(new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
        $this->assertSame('draft',$updated->last_portal_state);
        $this->assertSame('LOAD - SUCCEED',$updated->last_portal_token);
        $this->assertNull($updated->last_gib_code);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()
            ->assertSee('LOAD - SUCCEED')->assertSee('EDM gönderimini başlat');
        Http::assertSentCount(3);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_edm_load_fail_or_existing_envelope_does_not_unlock_send(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $number='A012026000000305';
        (new EdmSubmissionJournal)->recordLoadObservation($attempt->id,$attempt->account_revision,true,$number);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $states=['<STATUS>LOAD - FAIL</STATUS>','<STATUS>LOAD - SUCCEED</STATUS><GIB_STATUS_CODE>1300</GIB_STATUS_CODE>'];
        Http::preventStrayRequests();
        $sequence=Http::sequence();
        foreach ($states as $state) {
            $sequence->push($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'))
                ->push($this->soap('GetInvoiceStatus','<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER>'.$state.'<DIRECTION>OUT</DIRECTION></INVOICE_STATUS>'))
                ->push($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'));
        }
        Http::fake([EdmTestClient::ENDPOINT=>$sequence]);
        foreach ($states as $state) {
            (new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
            $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()
                ->assertSee('Nihai gönderim şu anda kapalı')->assertDontSee('EDM gönderimini başlat');
        }
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_claim_is_committed_once_and_never_sends(): void
    {
        Http::fake();
        $draft=$this->draft();
        $account=$this->account();
        $attempt=$this->claim($draft,$account);
        $this->assertSame(0,DB::transactionLevel());
        $this->assertSame('outcome_unknown',$attempt->state);
        $this->assertArrayNotHasKey('payload_sha256',$attempt->toArray());
        try {
            $this->claim($draft,$account);
            $this->fail('Second claim accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Yeniden gönderilemez',$e->getMessage());
        }
        $this->assertDatabaseCount('edm_submission_attempts',1);
        Http::assertNothingSent();
    }

    public function test_live_order_never_claims(): void
    {
        Http::fake();
        try {
            $this->claim($this->draft(false),$this->account());
            $this->fail('Live claim accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('test siparişine',$e->getMessage());
        }
        $this->assertDatabaseCount('edm_submission_attempts',0);
        Http::assertNothingSent();
    }

    public function test_nested_transaction_never_claims(): void
    {
        $draft=$this->draft();
        $account=$this->account();
        try {
            DB::transaction(fn()=>$this->claim($draft,$account));
            $this->fail('Nested claim accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('bağımsız',$e->getMessage());
        }
        $this->assertDatabaseCount('edm_submission_attempts',0);
    }

    public function test_reconcile_observes_record_without_declaring_fiscal_success(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="EE12018000000013"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>SEND - SUCCEED</STATUS><GIB_STATUS_CODE>1300</GIB_STATUS_CODE><DIRECTION>Giden</DIRECTION></INVOICE_STATUS>');
        $updated=(new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
        $this->assertSame('provider_record_found',$updated->state);
        $this->assertSame('1300',$updated->last_gib_code);
        $this->assertSame('EE12018000000013',$updated->observed_invoice_number);
        $this->assertSame('preparing',Order::findOrFail($draft->order_id)->status);
        Http::assertSentCount(3);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_empty_lookup_remains_uncertain_and_blocks_claim(): void
    {
        $draft=$this->draft();
        $account=$this->account();
        $attempt=$this->claim($draft,$account);
        $this->statusSequence('');
        $updated=(new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
        $this->assertSame('outcome_unknown',$updated->state);
        $this->assertSame('unconfirmed',$updated->last_lookup_state);
        $this->expectException(DomainException::class);
        $this->claim($draft,$account);
    }

    public function test_rotated_account_cannot_reconcile(): void
    {
        Http::fake();
        $attempt=$this->claim($this->draft(),$this->account());
        $this->account();
        try {
            (new EdmSubmissionJournal)->reconcile($attempt->id,new EdmTestClient());
            $this->fail('Rotated account accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('hesap revizyonuna',$e->getMessage());
        }
        Http::assertNothingSent();
    }

    private function payload(InvoicePreparation $draft): string
    {
        // Minimal synthetic mapping fixture, NOT a valid fiscal document.
        return '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">'
            .'<cbc:UUID>'.$draft->uuid.'</cbc:UUID><cbc:ProfileID>TEMELFATURA</cbc:ProfileID><cbc:InvoiceTypeCode>SATIS</cbc:InvoiceTypeCode><cbc:DocumentCurrencyCode>TRY</cbc:DocumentCurrencyCode><cbc:ID>ABC2009123456789</cbc:ID>'
            .'<cac:AccountingSupplierParty><cac:Party><cac:PartyIdentification><cbc:ID>1234567890</cbc:ID></cac:PartyIdentification></cac:Party></cac:AccountingSupplierParty>'
            .'<cac:AccountingCustomerParty><cac:Party><cac:PartyIdentification><cbc:ID>1234567891</cbc:ID></cac:PartyIdentification></cac:Party></cac:AccountingCustomerParty></Invoice>';
    }

    private function fixturePolicy(): \App\Services\Invoices\EdmSandboxLoadPolicy
    {
        return new class implements \App\Services\Invoices\EdmSandboxLoadPolicy {
            public function authorize(InvoicePreparation $draft,EdmSetting $account,string $xml,string $profile,string $senderAlias,string $receiverAlias): void {}
        };
    }

    public function test_load_transport_claims_before_call_and_ack_is_not_fiscal_success(): void
    {
        $draft=$this->draft();
        $this->account();
        $xml=$this->payload($draft);
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function ($request) use ($draft,$xml) {
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoginRequest') return Http::response($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'));
            if ($method==='LogoutRequest') return Http::response($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'));
            $this->assertSame('LoadInvoiceRequest',$method);
            $this->assertDatabaseHas('edm_submission_attempts',['uuid'=>$draft->uuid,'state'=>'outcome_unknown']);
            $this->assertSame(0,DB::transactionLevel());
            $this->assertStringContainsString(base64_encode($xml),$request->body());
            $this->assertStringContainsString('<GENERATEINVOICEIDONLOAD>false</GENERATEINVOICEIDONLOAD>',$request->body());
            return Http::response($this->soap('LoadInvoice','<INVOICE UUID="'.$draft->uuid.'"/><REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'));
        }]);
        $args=[$draft->id,$xml,'TEMELFATURA','urn:mail:sender@example.test','urn:mail:buyer@example.test',$this->fixturePolicy(),new EdmSubmissionJournal()];
        $result=(new EdmTestClient)->loadSandboxDraft(...$args);
        $this->assertSame('draft_acknowledged',$result['load_status']);
        $this->assertFalse($result['fiscal_success_confirmed']);
        $this->assertDatabaseHas('edm_submission_attempts',['uuid'=>$draft->uuid,'last_load_result'=>'draft_acknowledged','state'=>'outcome_unknown']);
        try {
            (new EdmTestClient)->loadSandboxDraft(...$args);
            $this->fail('Duplicate load accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Yeniden gönderilemez',$e->getMessage());
        }
        Http::assertSentCount(3);
    }

    public function test_load_policy_is_required_and_unsigned_marker_is_rejected(): void
    {
        Http::fake();
        $draft=$this->draft();
        $this->account();
        $party=['identifier'=>'1234567890','name'=>'Test AŞ','address'=>'Örnek','district'=>'Örnek','city'=>'İzmir','tax_office'=>'Örnek'];
        $xml=(new \App\Services\Invoices\UblSaleCandidate(new \App\Services\Invoices\InvoicePreparationXml))->render($draft,$party,$party,'TEMELFATURA','2026-11-26','TEST-1','2026-11-25');
        try {
            (new EdmTestClient)->loadSandboxDraft($draft->id,$xml,'TEMELFATURA','urn:mail:sender@example.test','urn:mail:buyer@example.test',$this->fixturePolicy(),new EdmSubmissionJournal());
            $this->fail('Unsigned candidate sent');
        } catch (DomainException $e) {
            $this->assertStringContainsString('teknik adayı',$e->getMessage());
        }
        $this->assertDatabaseCount('edm_submission_attempts',0);
        Http::assertNothingSent();
        $this->assertFalse(app()->bound(\App\Services\Invoices\EdmSandboxLoadPolicy::class));
    }


    public function test_invoice_center_admin_filters_and_does_not_expose_customer_or_snapshot(): void
    {
        Http::fake();
        $draft=$this->draft();
        $local=$this->draft(false);
        $attempt=$this->claim($draft,$this->account());
        $this->get(route('admin.invoices.index'))->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->get(route('admin.invoices.index'))->assertForbidden();
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $response=$this->actingAs($admin)->get(route('admin.invoices.index',['state'=>'uncertain']))
            ->assertOk()->assertSee($draft->uuid)->assertDontSee($local->uuid)
            ->assertSee('Sonuç belirsiz')->assertDontSee('buyer@example.test')->assertDontSee($draft->snapshot_hash);
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->get(route('admin.invoices.index',['state'=>'local']))->assertOk()->assertSee($local->uuid)->assertDontSee($draft->uuid);
        Http::assertNothingSent();
    }

    public function test_admin_center_reconciles_existing_test_attempt_only(): void
    {
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->statusSequence('<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="EE12018000000013"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>SEND - SUCCEED</STATUS><GIB_STATUS_CODE>1300</GIB_STATUS_CODE><DIRECTION>Giden</DIRECTION></INVOICE_STATUS>');
        $this->actingAs($admin)->post(route('admin.invoices.reconcile',['attempt'=>$attempt->id]))->assertRedirect(route('admin.invoices.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('edm_submission_attempts',['id'=>$attempt->id,'state'=>'provider_record_found','last_gib_code'=>'1300']);
        $this->get(route('admin.invoices.index',['state'=>'observed']))->assertOk()->assertSee('EE12018000000013');
        $this->assertSame('preparing',Order::findOrFail($draft->order_id)->status);
        Http::assertSentCount(3);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_center_does_not_reconcile_attempt_after_order_becomes_non_test(): void
    {
        Http::fake();
        $draft=$this->draft();
        $attempt=$this->claim($draft,$this->account());
        Order::whereKey($draft->order_id)->update(['is_test'=>false]);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->post(route('admin.invoices.reconcile',['attempt'=>$attempt->id]))->assertNotFound();
        Http::assertNothingSent();
    }


    private function smokeFake(bool $accept=true): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function ($request) use ($f,$accept) {
            $method=$request->header('SOAPAction')[0];
            $body=match($method) {
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$f::IDENTIFIER.'</VKN><UNVAN>EDM test</UNVAN><GB>'.$f::GB.'</GB><SERIALLIST><SERIAL>A01</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>0</EARCHIVEFLAG><INTERNETFLAG>0</INTERNETFLAG></SERIALLIST><SERIALLIST><SERIAL>BAD-ROW</SERIAL></SERIALLIST></GetCompanyList>',
                'CheckUserRequest'=>'<USER><IDENTIFIER>'.$f::IDENTIFIER.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$f::PK.'</ALIAS></USER><USER><UNIT>OTHER</UNIT><ALIAS>invalid</ALIAS></USER>',
                'LoadInvoiceRequest'=>$accept?'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$f::UUID.'"/>':'<REQUEST_RETURN><RETURN_CODE>9</RETURN_CODE></REQUEST_RETURN>',
                'GetInvoiceStatusRequest'=>'',
                'GetInvoiceRequest'=>'',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            if ($method==='LoadInvoiceRequest') {
                $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'load_status'=>'reserved_unknown']);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertStringContainsString('<INVOICESERIAL_REQUESTED>A01</INVOICESERIAL_REQUESTED>',$request->body());
                $this->assertStringContainsString('<GENERATEINVOICEIDONLOAD>false</GENERATEINVOICEIDONLOAD>',$request->body());
                $this->assertStringContainsString(base64_encode($f::xml('2026-11-26')),$request->body());
            }
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
    }

    public function test_controlled_smoke_loads_once_with_explicit_warning_exception_and_never_sends(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$f::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-26 12:00:00','Europe/Istanbul'));
        $this->account();
        $this->smokeFake();
        $hash=hash('sha256',$f::xml('2026-11-26'));
        $r=(new EdmTestClient)->runControlledSmoke('2026-11-26',$hash,$f::CONFIRM);
        $this->assertSame('draft_acknowledged',$r['load_status']);
        $this->assertSame('unconfirmed',$r['status_query']);
        $this->assertFalse($r['fiscal_success_confirmed']);
        $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'series_warnings'=>1,'recipient_warnings'=>1]);
        $this->assertDatabaseCount('orders',0);
        $this->assertDatabaseCount('edm_submission_attempts',0);
        $again=(new EdmTestClient)->runControlledSmoke('2026-11-26',$hash,$f::CONFIRM);
        $this->assertTrue($again['already_reserved']);
        Http::assertSentCount(15);
        Http::assertNotSent(fn($r)=>in_array($r->header('SOAPAction')[0],['SendInvoiceRequest','GetInvoiceSerialRequest'],true));
    }

    public function test_controlled_smoke_refuses_wrong_site_or_digest_before_any_http(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-26 12:00:00','Europe/Istanbul'));
        Http::fake();
        foreach (['https://customer.example.test',$f::STAGING_URL] as $site) {
            config(['app.url'=>$site]);
            try {
                (new EdmTestClient)->runControlledSmoke('2026-11-26',str_repeat('a',64),$f::CONFIRM);
                $this->fail('Unverified trial accepted');
            } catch (DomainException $e) {
                $this->assertStringStartsWith('SMOKE_',$e->getMessage());
            }
        }
        $this->assertDatabaseCount('edm_sandbox_trials',0);
        Http::assertNothingSent();
    }

    public function test_controlled_smoke_uncertain_load_cannot_be_repeated(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$f::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-26 12:00:00','Europe/Istanbul'));
        $this->account();
        $this->smokeFake(false);
        $hash=hash('sha256',$f::xml('2026-11-26'));
        $r=(new EdmTestClient)->runControlledSmoke('2026-11-26',$hash,$f::CONFIRM);
        $this->assertSame('unconfirmed',$r['load_status']);
        $this->assertSame('Lookup: SMOKE_ACK_UNCONFIRMED',$r['diagnostic']);
        $this->assertTrue((new EdmTestClient)->runControlledSmoke('2026-11-26',$hash,$f::CONFIRM)['already_reserved']);
        $this->assertDatabaseCount('edm_sandbox_trials',1);
        Http::assertSentCount(15);
    }


    public function test_sandbox_fault_preserves_only_encrypted_descriptions_without_retry(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$f::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-26 12:00:00','Europe/Istanbul'));
        $this->account();
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function ($request) use ($f) {
            $method=$request->header('SOAPAction')[0];
            if ($method==='LoadInvoiceRequest') {
                $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'load_status'=>'reserved_unknown']);
                return Http::response('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault><faultstring>private outer message</faultstring><detail><RequestFault xmlns="http://tempuri.org/"><ERROR_CODE xmlns="">11047</ERROR_CODE><ERROR_SHORT_DES xmlns="">Invoice ID invalid</ERROR_SHORT_DES><ERROR_LONG_DES xmlns="">Serial issue; fixture-session; Password: secret</ERROR_LONG_DES><STACKTRACE xmlns="">private-stack</STACKTRACE></RequestFault></detail></s:Fault></s:Body></s:Envelope>',500);
            }
            $body=match($method) {
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$f::IDENTIFIER.'</VKN><UNVAN>EDM test</UNVAN><GB>'.$f::GB.'</GB><SERIALLIST><SERIAL>A01</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>0</EARCHIVEFLAG><INTERNETFLAG>0</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'CheckUserRequest'=>'<USER><IDENTIFIER>'.$f::IDENTIFIER.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$f::PK.'</ALIAS></USER>',
                'GetInvoiceStatusRequest','GetInvoiceRequest'=>'',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $r=(new EdmTestClient)->runControlledSmoke('2026-11-26',hash('sha256',$f::xml('2026-11-26')),$f::CONFIRM);
        $this->assertSame('Lookup: EDM_11047',$r['diagnostic']);
        $this->assertSame(['number_or_series'],$r['fault_hints']);
        $this->assertArrayNotHasKey('fault_detail_ciphertext',$r);
        $stored=DB::table('edm_sandbox_trials')->where('uuid',$f::UUID)->first();
        $this->assertNotNull($stored->fault_detail_ciphertext);
        $this->assertStringNotContainsString('Invoice ID invalid',$stored->fault_detail_ciphertext);
        $decoded=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored->fault_detail_ciphertext),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('Invoice ID invalid',$decoded['ERROR_SHORT_DES']);
        $this->assertStringContainsString('Serial issue',$decoded['ERROR_LONG_DES']);
        $this->assertStringNotContainsString('fixture-session',json_encode($decoded));
        $this->assertStringNotContainsString('secret',json_encode($decoded));
        $this->assertStringNotContainsString('private-stack',json_encode($decoded));
        $this->assertTrue((new EdmTestClient)->runControlledSmoke('2026-11-26',hash('sha256',$f::xml('2026-11-26')),$f::CONFIRM)['already_reserved']);
        Http::assertSentCount(15);
    }

    public function test_second_numbered_smoke_with_pinned_template(): void
    {
        $path=getenv('NEWTIC_EDM_SECOND_XSLT');
        if (!$path) $this->markTestSkipped('Pinned official template required.');
        $template=file_get_contents($path);
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $s=\App\Services\Invoices\EdmSecondSandboxFixture::class;
        config(['app.url'=>$f::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-26 12:00:00','Europe/Istanbul'));
        $account=$this->account();
        DB::table('edm_sandbox_trials')->insert(['uuid'=>$f::UUID,'account_revision'=>$account->revision,
            'issue_date'=>'2026-11-26','xml_sha256'=>str_repeat('a',64),'request_sha256'=>str_repeat('b',64),
            'series_warnings'=>1,'recipient_warnings'=>1,'load_status'=>'unconfirmed','diagnostic'=>'Lookup: EDM_11047',
            'created_at'=>now(),'updated_at'=>now()]);
        $candidate=$s::prepare('2026-11-26',$template);
        $number='A012026000000001';
        $doc=new \DOMDocument();
        $this->assertTrue($doc->loadXML($candidate['xml'],LIBXML_NONET));
        $xp=new \DOMXPath($doc);
        $xp->registerNamespace('i','urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->query('/i:Invoice/cbc:ID')->item(0)->textContent=$number;
        $xml=$doc->saveXML();
        $pdf="%PDF-1.4\n% mock transport fixture\n%%EOF\n";
        $oldVisible=true;
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request) use($s,$f,$number,$xml,$pdf,$candidate,&$oldVisible) {
            $method=$request->header('SOAPAction')[0];
            $old=str_contains($request->body(),$f::UUID);
            if ($old&&in_array($method,['GetInvoiceStatusRequest','GetInvoiceRequest'],true)) {
                if ($oldVisible&&$method==='GetInvoiceStatusRequest') {
                    return Http::response($this->soap('GetInvoiceStatus','<INVOICE_STATUS UUID="'.$f::UUID.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>DRAFT</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>'));
                }
                return Http::response('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault><faultstring>not found</faultstring><detail><RequestFault><ERROR_CODE>11017</ERROR_CODE></RequestFault></detail></s:Fault></s:Body></s:Envelope>',500);
            }
            $body=match($method) {
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$f::IDENTIFIER.'</VKN><UNVAN>EDM test</UNVAN><GB>'.$f::GB.'</GB><SERIALLIST><SERIAL>A01</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>0</EARCHIVEFLAG><INTERNETFLAG>0</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                'CheckUserRequest'=>'<USER><IDENTIFIER>'.$f::IDENTIFIER.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$f::PK.'</ALIAS></USER>',
                'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$s::UUID.'" ID="'.$number.'"/>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$s::UUID.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>DRAFT</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'GetInvoiceRequest'=>'<INVOICE UUID="'.$s::UUID.'" ID="'.$number.'"><HEADER><SENDER>'.$f::IDENTIFIER.'</SENDER><RECEIVER>'.$f::IDENTIFIER.'</RECEIVER><PROFILEID>TEMELFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>PDF</INVOICE_CONTENT_TYPE>')?$pdf:$xml).'</CONTENT></INVOICE>',
                default=>throw new \RuntimeException('Unexpected SOAP method'),
            };
            if ($method==='LoadInvoiceRequest') {
                $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$s::UUID,'load_status'=>'reserved_unknown']);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertStringContainsString('<GENERATEINVOICEIDONLOAD>true</GENERATEINVOICEIDONLOAD>',$request->body());
                $this->assertStringContainsString('<INVOICESERIAL_REQUESTED>A01</INVOICESERIAL_REQUESTED>',$request->body());
                $this->assertStringContainsString(base64_encode($candidate['xml']),$request->body());
            }
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $client=new EdmTestClient;
        $args=['2026-11-26',$template,$candidate['xml_sha256'],'LOAD-ONE-NUMBERED-TEST-DRAFT'];
        $blocked=$client->runSecondControlledSmoke(...$args);
        $this->assertSame('blocked_first_readback',$blocked['load_status']);
        $this->assertDatabaseCount('edm_sandbox_trials',1);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'));
        $oldVisible=false;
        $result=$client->runSecondControlledSmoke(...$args);
        $this->assertSame('draft_acknowledged',$result['load_status']);
        $this->assertSame($number,$result['allocated_invoice_id']);
        foreach (['status_query','xml_query','pdf_query'] as $field) $this->assertSame('matched',$result[$field]);
        $this->assertFalse($result['fiscal_success_confirmed']);
        $this->assertDatabaseCount('edm_sandbox_trials',2);
        $this->assertDatabaseCount('edm_sandbox_documents',2);
        $this->assertDatabaseCount('orders',0);
        $this->assertDatabaseHas('edm_sandbox_trials',['uuid'=>$f::UUID,'diagnostic'=>'Lookup: EDM_11047']);
        $this->assertTrue($client->runSecondControlledSmoke(...$args)['already_reserved']);
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $row=DB::table('edm_sandbox_documents')->where('format','pdf')->first();
        $this->assertStringNotContainsString('%PDF-1.4',$row->ciphertext);
        $download=route('admin.edm.sandbox.download',['uuid'=>$s::UUID,'format'=>'pdf']);
        $this->get($download)->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->get($download)->assertForbidden();
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $response=$this->actingAs($admin)->get($download)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertSame($pdf,$response->getContent());
        $this->assertStringContainsString('attachment',$response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->get(route('admin.edm.sandbox.download',['uuid'=>$s::UUID,'format'=>'xml']))->assertOk()->assertSee($number);
        $this->get(route('admin.edm.edit'))->assertOk()->assertSee($s::UUID)->assertSee($number)->assertSee('PDF indir');
        $this->account();
        $this->get($download)->assertNotFound();
    }

    public function test_second_pdf_transport_rejects_wrong_number_and_non_pdf(): void
    {
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $s=\App\Services\Invoices\EdmSecondSandboxFixture::class;
        $number='A012026000000001';
        foreach ([['A012026000000002',"%PDF-1.4\n%%EOF"],[$number,'not pdf']] as [$id,$content]) {
            $doc=new \DOMDocument();
            $doc->loadXML('<GetInvoiceResponse><INVOICE UUID="'.$s::UUID.'" ID="'.$id.'"><HEADER><SENDER>'.$f::IDENTIFIER.'</SENDER><RECEIVER>'.$f::IDENTIFIER.'</RECEIVER><PROFILEID>TEMELFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode($content).'</CONTENT></INVOICE></GetInvoiceResponse>',LIBXML_NONET);
            try {
                \App\Services\Invoices\EdmSandboxDocuments::pdf($doc->documentElement,$s::UUID,$number);
                $this->fail('Invalid PDF evidence accepted');
            } catch (\App\Services\Invoices\EdmLookupFailure $e) {
                $this->assertContains($e->safeCode,['PDF_IDENTITY_MISMATCH','PDF_CONTENT_INVALID']);
            }
        }
    }


    private function dispatchOrder(string $status='completed',bool $paid=true,bool $isolated=true): Order
    {
        $o=Order::create(['order_number'=>'PK-'.Str::random(12),'checkout_token'=>(string)Str::uuid(),
            'customer_name'=>'Private Buyer','customer_email'=>'private@example.test','phone'=>'05321234567',
            'address_label'=>'Ev','city'=>'İzmir','district'=>'Karşıyaka','street_address'=>'Private address',
            'payment_method'=>'paytr','status'=>$status,'subtotal_cents'=>12000,'shipping_cents'=>0,
            'total_cents'=>12000,'currency'=>'TRY','is_test'=>$isolated,'placed_at'=>now()]);
        $o->items()->create(['product_name'=>'Private personalized label','sku'=>'SKU-X','quantity'=>2,
            'unit_price_cents'=>6000,'line_total_cents'=>12000,'vat_rate'=>20]);
        if ($paid) $o->paytrAttempts()->create(['merchant_oid'=>'NT'.Str::random(16),'amount_cents'=>12000,
            'paid_total_cents'=>12000,'currency'=>'TRY','status'=>'success','is_test'=>$isolated]);
        return $o;
    }

    public function test_manual_invoice_center_lists_verified_orders_and_accepts_single_and_bulk_requests(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        Http::fake();
        $this->account();
        $a=$this->dispatchOrder('completed'); $b=$this->dispatchOrder('preparing');
        $unpaid=$this->dispatchOrder('completed',false); $cancelled=$this->dispatchOrder('cancelled'); $live=$this->dispatchOrder('completed',true,false);
        $this->get(route('admin.invoices.index'))->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->post(route('admin.invoices.create'),['orders'=>[$a->id]])->assertForbidden();
        $admin=\App\Models\User::factory()->create(); $admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()->assertSee('Fatura kesilmesi bekleyen siparişler')
            ->assertSee($a->order_number)->assertSee($b->order_number)->assertDontSee($unpaid->order_number)->assertDontSee($cancelled->order_number)->assertDontSee($live->order_number);
        $this->post(route('admin.invoices.create'),['orders'=>[$a->id,$b->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('invoice_dispatch_requests',2);
        $this->assertDatabaseCount('invoice_preparations',2);
        $this->assertDatabaseHas('invoice_dispatch_requests',['order_id'=>$a->id,'state'=>'queued','source'=>'manual','requested_by'=>$admin->id]);
        foreach ([$a,$unpaid,$cancelled,$live] as $o) $this->post(route('admin.invoices.create'),['orders'=>[$o->id]])->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('invoice_dispatch_requests',2);
        $this->assertDatabaseCount('edm_submission_attempts',0);
        $this->assertTrue(app(\App\Services\Invoices\InvoiceDispatch::class)->process()['connection_pending']);
        Http::assertNothingSent();
    }

    public function test_portable_store_requires_its_own_profile_before_queueing_test_orders(): void
    {
        config(['app.url'=>'https://independent-shop.example.test','newtic.checkout_test_mode'=>true]);
        Http::preventStrayRequests();
        Http::fake();
        $this->account();
        $test=$this->dispatchOrder();
        $live=$this->dispatchOrder('completed',true,false);
        $service=app(\App\Services\Invoices\InvoiceDispatch::class);
        try {$service->enqueue($test->id,null,null);$this->fail('Unverified merchant accepted');}catch(DomainException $e){$this->assertSame('MERCHANT_EINVOICE_ROUTE_REQUIRED',$e->getMessage());}
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->assertTrue($service->process()['connection_pending']);
        config(['newtic.checkout_test_mode'=>false]);
        try {
            $service->enqueue($live->id,null,null);
            $this->fail('Live order accepted by sandbox worker');
        } catch (DomainException $e) {}
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->assertTrue($service->process()['connection_pending']);
        Http::assertNothingSent();
    }

    public function test_order_archive_preflight_reads_series_without_reserving_invoice(): void
    {
        config(['app.url'=>'https://independent-shop.example.test','newtic.checkout_test_mode'=>true]);
        $this->account();
        $order=$this->dispatchOrder();
        $order->forceFill(['invoice_type'=>'individual','billing_tckn'=>null])->save();
        $order->paytrAttempts()->update(['reconciliation_result'=>'callback_success','processed_at'=>now()]);
        $year=now('Europe/Istanbul')->format('Y');
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>Http::sequence()
            ->push($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'))
            ->push($this->soap('GetCompany','<GetCompanyList><VKN>3230512384</VKN><UNVAN>Fixture</UNVAN><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>'.$year.'</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>'))
            ->push($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'))]);
        $admin=\App\Models\User::factory()->create();
        $admin->forceFill(['is_admin'=>true])->save();
        $url=route('admin.invoices.order-preflight',['order'=>$order->id]);
        $data=['seller_id'=>'3230512384','synthetic_confirm'=>1,'anonymous_test'=>1];
        $this->post($url,$data)->assertRedirect(route('admin.login'));
        $this->actingAs($admin)->post($url,array_diff_key($data,['synthetic_confirm'=>1]))->assertSessionHasErrors('invoice');
        $this->post($url,$data)->assertOk()->assertSee('Sentetik bireysel e-Arşiv adayı')
            ->assertSee('EA1')->assertSee('https://independent-shop.example.test')->assertSee('Belgeyle doğrulanmalı')
            ->assertDontSee('private@example.test');
        $this->assertDatabaseCount('invoice_preparations',0);
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->assertDatabaseCount('edm_submission_attempts',0);
        Http::assertSentCount(3);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest')||$r->hasHeader('SOAPAction','LoadInvoiceRequest'));
        config(['newtic.checkout_test_mode'=>false]);
        $this->post($url,$data)->assertNotFound();
    }

    public function test_archive_metadata_confirmation_blocks_old_invoice_flow_and_detects_changed_order(): void
    {
        config(['app.url'=>'https://independent-shop.example.test','newtic.checkout_test_mode'=>true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 12:00:00','Europe/Istanbul'));
        $account=$this->account();
        $order=$this->dispatchOrder();
        $order->forceFill(['invoice_type'=>'individual','billing_tckn'=>null])->save();
        $order->paytrAttempts()->update(['reconciliation_result'=>'callback_success','processed_at'=>now()]);
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>Http::sequence()
            ->push($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'))
            ->push($this->soap('GetCompany','<GetCompanyList><VKN>3230512384</VKN><UNVAN>Fixture</UNVAN><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>'))
            ->push($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'))
            ->push($this->soap('Login','<SESSION_ID>fixture-session</SESSION_ID>'))
            ->push($this->soap('GetCompany','<GetCompanyList><VKN>3230512384</VKN><UNVAN>Fixture</UNVAN><SERIALLIST><SERIAL>EA1</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>1</EARCHIVEFLAG><INTERNETFLAG>1</INTERNETFLAG></SERIALLIST></GetCompanyList>'))
            ->push($this->soap('Logout','<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>'))]);
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $url=route('admin.invoices.order-preflight',['order'=>$order->id]);
        $data=['seller_id'=>'3230512384','synthetic_confirm'=>1,'anonymous_test'=>1,'save_metadata'=>1,'archive_series'=>'EA1',
            'confirm_metadata'=>1,'payment_date'=>'2026-11-28','dispatch_date'=>'2026-11-28','carrier_vkn'=>'1234567890','carrier_title'=>'Synthetic Carrier'];
        $this->actingAs($admin)->post($url,$data)->assertOk()->assertSee('Doğrulanan e-Arşiv bilgileri kaydedildi');
        $row=DB::table('edm_archive_order_metadata')->where('order_id',$order->id)->first();
        $this->assertSame('EA1',$row->series);
        $this->assertStringNotContainsString('Synthetic Carrier',$row->metadata_ciphertext);
        $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderMetadata::verified($order->fresh(),$account));
        $this->post(route('admin.invoices.create'),['orders'=>[$order->id]])->assertSessionHasErrors('invoice');
        $this->post(route('admin.orders.invoice-preparation.store',['order'=>$order->id]),['shipping_rate'=>20])->assertRedirect()->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('invoice_preparations',0);
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $order->forceFill(['street_address'=>'Changed address'])->save();
        $this->assertFalse(\App\Services\Invoices\EdmArchiveOrderMetadata::verified($order->fresh(),$account));
        Http::assertSentCount(3);
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('Hazırlık artık güncel değil');
        $this->post($url,$data)->assertRedirect()->assertSessionHasErrors('invoice');
        Http::assertSentCount(3);

        $this->post($url,array_merge($data,['replace_metadata'=>1,'carrier_title'=>'Corrected Carrier']))->assertOk();
        $current=DB::table('edm_archive_order_metadata')->where('order_id',$order->id)->first();
        $history=DB::table('edm_archive_order_metadata_history')->where('order_id',$order->id)->first();
        $this->assertNotNull($history);
        $previous=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($history->previous_ciphertext),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame($row->metadata_ciphertext,$previous['metadata_ciphertext']);
        $this->assertNotSame($row->metadata_ciphertext,$current->metadata_ciphertext);
        $this->assertTrue(\App\Services\Invoices\EdmArchiveOrderMetadata::verified($order->fresh(),$account));
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('Yerel sipariş bilgileri son doğrulanmış kayıtla eşleşiyor.');
        $this->post(route('admin.invoices.create'),['orders'=>[$order->id]])->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('invoice_preparations',0);
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->assertDatabaseCount('edm_archive_order_metadata_history',1);
        $candidateUrl=route('admin.invoices.archive-candidate',['order'=>$order->id]);
        $seller=['name'=>'Synthetic Seller','address'=>'Test seller address','district'=>'Esenler',
            'city'=>'İstanbul','tax_office'=>'Esenler','confirm_local'=>1];
        $this->actingAs(\App\Models\User::factory()->create())->post($candidateUrl,$seller)->assertForbidden();
        $response=$this->actingAs($admin)->post($candidateUrl,$seller)->assertOk()
            ->assertHeader('Content-Type','application/xml; charset=UTF-8');
        $xml=$response->getContent();
        $this->assertStringContainsString('NOT_FOR_SUBMISSION',$xml);
        $this->assertStringContainsString('EARSIVFATURA',$xml);
        $this->assertStringContainsString($order->order_number,$xml);
        $this->assertStringContainsString('Corrected Carrier',$xml);
        $this->assertStringContainsString('private@example.test',$xml);
        $this->assertStringContainsString('120.00',$xml);
        $this->assertStringContainsString('3230512384',$xml);
        $this->assertStringContainsString('11111111111',$xml);
        $this->assertDatabaseCount('invoice_preparations',0);
        $this->assertDatabaseCount('edm_submission_attempts',0);
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $order->forceFill(['street_address'=>'Changed once more'])->save();
        $this->post($candidateUrl,$seller)->assertRedirect()->assertSessionHasErrors('invoice');
        config(['newtic.checkout_test_mode'=>false]);
        $this->post($candidateUrl,$seller)->assertNotFound();
        Http::assertSentCount(6);
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
    }

    public function test_buyer_classification_fails_closed_on_uncertain_lookup(): void
    {
        $class=\App\Services\Invoices\EdmOrderArchivePreflight::class;
        $this->assertSame('einvoice',$class::documentType(['status'=>'ok','data'=>['aliases'=>['urn:mail:pk@example.test'],'sender_aliases'=>[]]]));
        $this->assertSame('archive_candidate',$class::documentType(['status'=>'ok','data'=>['aliases'=>[],'sender_aliases'=>[]]]));
        $this->assertSame('unknown',$class::documentType(['status'=>'ok','data'=>['aliases'=>[],'sender_aliases'=>['urn:mail:gb@example.test']]]));
        $this->assertSame('unknown',$class::documentType(['status'=>'ok','data'=>['aliases'=>[],'sender_aliases'=>[],'unverified_records'=>1]]));
        $this->assertSame('unknown',$class::documentType(['status'=>'failed']));
    }

    public function test_completion_automation_is_opt_in_and_does_not_capture_historical_orders(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        $account=$this->account(); $o=$this->dispatchOrder();
        $admin=\App\Models\User::factory()->create(); $admin->forceFill(['is_admin'=>true])->save();
        $this->assertFalse((bool)$account->fresh()->auto_invoice);
        $this->actingAs($admin)->post(route('admin.invoices.settings'),['auto_invoice'=>1,'shipping_vat_rate'=>20])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool)$account->fresh()->auto_invoice);
        $dispatch=app(\App\Services\Invoices\InvoiceDispatch::class);
        try {$dispatch->enqueue($o->id,null,null,'auto');$this->fail('Historical order auto-selected');}catch(DomainException){}
        DB::table('order_status_changes')->insert(['order_id'=>$o->id,'from_status'=>'shipped','to_status'=>'completed','source'=>'admin','created_at'=>now()->addSecond()]);
        $router=new \App\Services\Invoices\EdmOrderTypeRouter;
        try {$dispatch->enqueue($o->id,null,null,'auto');$this->fail('Unclassified order auto-selected');}catch(DomainException){}
        $o->forceFill(['invoice_type'=>'individual','billing_tckn'=>null])->save();
        Http::preventStrayRequests();
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f){
            $m=$request->header('SOAPAction')[0];
            $body=match($m){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'CheckUserRequest'=>'<USER><IDENTIFIER>'.$f::IDENTIFIER.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$f::PK.'</ALIAS></USER>',
                default=>throw new \RuntimeException('Unexpected SOAP operation'),
            };
            return Http::response($this->soap(substr($m,0,-7),$body));
        }]);
        $result=$router->inspect($o,$account->fresh(),new EdmTestClient);
        $this->assertSame('archive_metadata_required',$result->route_state);
        Http::assertNothingSent();
        try {$dispatch->enqueue($o->id,null,null,'auto');$this->fail('Archive candidate auto-selected as e-invoice');}catch(DomainException){}
        $o->forceFill(['invoice_type'=>'corporate','tax_number'=>$f::IDENTIFIER,'company_title'=>'Fixture','tax_office'=>'Esenler'])->save();
        $this->assertNull($router::current($o,$account->fresh()));
        $result=$router->inspect($o,$account->fresh(),new EdmTestClient);
        $this->assertSame('einvoice_test_ready',$result->route_state);
        $this->assertDatabaseHas('edm_order_type_decisions',['order_id'=>$o->id,'document_type'=>'einvoice']);
        $o->forceFill(['tax_number'=>'1234567890'])->save();
        try {$dispatch->enqueue($o->id,null,null,'auto');$this->fail('Changed identity auto-selected');}catch(DomainException){}
        $o->forceFill(['tax_number'=>$f::IDENTIFIER])->save();
        $dispatch->enqueue($o->id,null,null,'auto');
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest')||$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->assertDatabaseHas('invoice_dispatch_requests',['order_id'=>$o->id,'source'=>'auto']);
        $this->post(route('admin.invoices.settings'),['auto_invoice'=>0])->assertRedirect();
        $this->assertFalse((bool)$account->fresh()->auto_invoice);
    }

    public function test_queued_order_draft_payload_with_pinned_template_preserves_money_not_customer_data(): void
    {
        $path=getenv('NEWTIC_EDM_SECOND_XSLT');
        if (!$path) $this->markTestSkipped('Pinned official template required.');
        $o=$this->dispatchOrder();
        $draft=app(\App\Services\Invoices\InvoicePreparationService::class)->prepare($o,null);
        $fields=\App\Services\Invoices\EdmOrderDraftPayload::fields($draft,'2026-11-27',file_get_contents($path));
        $xml=base64_decode($fields['INVOICE']['CONTENT'],true);
        $this->assertStringNotContainsString('Private',$xml);
        $this->assertStringNotContainsString('private@example.test',$xml);
        $this->assertStringContainsString('120.00',$xml);
        \App\Services\Invoices\EdmUblNamespace::assertTransport($xml);
        $this->assertStringContainsString($draft->uuid,$xml);
        $this->assertSame('true',$fields['GENERATEINVOICEIDONLOAD']);
        $this->assertSame('A01',$fields['INVOICE']['HEADER']['INVOICESERIAL_REQUESTED']);
    }


    public function test_order_dispatch_worker_with_pinned_template_calls_edm_once_after_numbered_trial(): void
    {
        $this->exerciseEinvoiceRoute(false);
    }

    public function test_explicit_einvoice_route_preserves_actual_test_recipient_and_alias(): void
    {
        $this->exerciseEinvoiceRoute(true);
    }

    public function test_new_domain_uses_own_einvoice_sender_series_and_recipient(): void
    {
        $this->exerciseEinvoiceRoute(true,true);
    }

    private function exerciseEinvoiceRoute(bool $identified,bool $portable=false): void
    {
        $path=getenv('NEWTIC_EDM_SECOND_XSLT');
        if (!$path) $this->markTestSkipped('Pinned official template required.');
        $template=file_get_contents($path);
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        $second=\App\Services\Invoices\EdmSecondSandboxFixture::class;
        $service=\App\Services\Invoices\InvoiceDispatch::class;
        $site=$portable?'https://new-store.example.invalid':$f::STAGING_URL;
        $sender=$portable?'1234567891':$f::IDENTIFIER;$gb=$portable?'urn:mail:gb@new-store.example.invalid':$f::GB;
        $series=$portable?'NT9':'A01';$number=$series.'2026000000002';
        config(['app.url'=>$site]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 12:00:00','Europe/Istanbul'));
        $account=$this->account();$order=$this->dispatchOrder();
        $dispatcher=app($service);
        $buyer=$identified?'1234567890':$f::IDENTIFIER;$alias=$identified?'urn:mail:pk@test.example.invalid':$f::PK;
        if ($identified) $order->forceFill(['invoice_type'=>'corporate','tax_number'=>$buyer,'company_title'=>'Authorized synthetic buyer','tax_office'=>'Esenler'])->save();
        if (!$portable) DB::table('edm_sandbox_trials')->insert(['uuid'=>$second::UUID,'account_revision'=>$account->revision,
            'issue_date'=>'2026-11-27','xml_sha256'=>str_repeat('a',64),'request_sha256'=>str_repeat('b',64),
            'series_warnings'=>0,'recipient_warnings'=>0,'load_status'=>'draft_acknowledged',
            'allocated_invoice_id'=>'A012026000000001','created_at'=>now(),'updated_at'=>now()]);
        $file=$service::templatePath();
        $this->assertFileDoesNotExist($file);
        if (!is_dir(dirname($file))) mkdir(dirname($file),0700,true);
        file_put_contents($file,$template);
        try {
            $draft=null;$xml=null;$sent=false;
            Http::preventStrayRequests();
            Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$order,$buyer,$alias,$identified,$sender,$gb,$series,$number,&$draft,&$xml,&$sent){
                $m=$request->header('SOAPAction')[0];
                if ($m==='LoadInvoiceRequest') {
                    $this->assertDatabaseHas('invoice_dispatch_requests',['order_id'=>$order->id,'state'=>'processing']);
                    $this->assertDatabaseHas('edm_submission_attempts',['uuid'=>$draft->uuid,'state'=>'outcome_unknown']);
                    $this->assertSame(0,DB::transactionLevel());
                    $this->assertStringContainsString('<RECEIVER>'.$buyer.'</RECEIVER>',$request->body());
                    $this->assertStringContainsString('<TO>'.$alias.'</TO>',$request->body());
                    $this->assertStringContainsString('<SENDER>'.$sender.'</SENDER>',$request->body());
                    $this->assertStringContainsString('<FROM>'.$gb.'</FROM>',$request->body());
                    $this->assertStringContainsString('<INVOICESERIAL_REQUESTED>'.$series.'</INVOICESERIAL_REQUESTED>',$request->body());
                    $doc=new \DOMDocument();$doc->loadXML($request->body(),LIBXML_NONET);
                    $xp=new \DOMXPath($doc);$xp->registerNamespace('edm','http://tempuri.org/');
                    $xml=base64_decode($xp->evaluate('string(//edm:LoadInvoiceRequest/INVOICE/CONTENT)'),true);
                    $xml=str_replace(\App\Services\Invoices\UblSaleCandidate::EDM_SERIAL_SENTINEL,$number,$xml);
                    if ($identified) $this->assertDatabaseCount('edm_einvoice_attempt_routes',1);
                    $this->assertStringContainsString('<GENERATEINVOICEIDONLOAD>true</GENERATEINVOICEIDONLOAD>',$request->body());
                }
                if ($m==='SendInvoiceRequest') {
                    $this->assertFalse($sent);$sent=true;
                    $this->assertStringContainsString($buyer,$request->body());
                    $this->assertStringContainsString($alias,$request->body());
                    $this->assertStringContainsString($sender,$request->body());
                    $this->assertStringContainsString($gb,$request->body());
                }
                $body=match($m){
                    'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                    'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                    'GetCompanyRequest'=>'<GetCompanyList><VKN>'.$sender.'</VKN><UNVAN>EDM test</UNVAN><GB>'.$gb.'</GB><SERIALLIST><SERIAL>'.$series.'</SERIAL><YEAR>2026</YEAR><ACTIVEFLAG>1</ACTIVEFLAG><EARCHIVEFLAG>0</EARCHIVEFLAG><INTERNETFLAG>0</INTERNETFLAG></SERIALLIST></GetCompanyList>',
                    'CheckUserRequest'=>'<USER><IDENTIFIER>'.$buyer.'</IDENTIFIER><UNIT>PK</UNIT><ALIAS>'.$alias.'</ALIAS></USER>',
                    'LoadInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$draft->uuid.'" ID="'.$number.'"/>',
                    'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>'.($sent?'PACKAGE - PROCESSING':'DRAFT').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                    'GetInvoiceRequest'=>'<INVOICE UUID="'.$draft->uuid.'" ID="'.$number.'"><HEADER><SENDER>'.$sender.'</SENDER><RECEIVER>'.$buyer.'</RECEIVER><PROFILEID>TEMELFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode(str_contains($request->body(),'<INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>')?$xml:"%PDF-1.4\nfixture\n%%EOF\n").'</CONTENT></INVOICE>',
                    'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$draft->uuid.'" ID="'.$number.'"/>',
                    default=>throw new \RuntimeException('Unexpected SOAP method'),
                };
                return Http::response($this->soap(substr($m,0,-7),$body));
            }]);
            if ($identified) {
                $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
                if ($portable) {
                    $this->assertFalse($service::ready($account));
                    $this->actingAs($admin);
                    (new \App\Services\Invoices\EdmMerchantProfile)->configure($account,new EdmTestClient,$admin->id,[
                        'seller_id'=>$sender,'address'=>'Synthetic sender','district'=>'Esenler','city'=>'İstanbul','tax_office'=>'Esenler','einvoice_series'=>$series
                    ],$template);
                    $this->assertTrue($service::ready($account));
                    $this->assertDatabaseCount('edm_sandbox_trials',0);
                    try {$dispatcher->enqueue($order->id,$admin->id,null);$this->fail('Missing route allowed');}catch(DomainException){}
                }
                $url=route('admin.invoices.einvoice-route',['order'=>$order]);
                $this->actingAs($admin)->post($url,['alias'=>'urn:mail:wrong@example.invalid','confirm_test_recipient'=>1])->assertSessionHasErrors('invoice');
                $this->post($url,['confirm_test_recipient'=>1])->assertSessionHasNoErrors();
                $this->assertDatabaseCount('edm_einvoice_order_routes',1);
            }
            $dispatcher->enqueue($order->id,null,null);
            $draft=InvoicePreparation::where('order_id',$order->id)->firstOrFail();
            $this->assertSame(1,$dispatcher->process()['processed']);
            $this->assertSame(0,$dispatcher->process()['processed']);
            $this->assertDatabaseHas('invoice_dispatch_requests',['order_id'=>$order->id,'state'=>'acknowledged']);
            $this->assertDatabaseHas('edm_submission_attempts',['uuid'=>$draft->uuid,'last_load_result'=>'draft_acknowledged','observed_invoice_number'=>$number]);
            $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'))->count());
            Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
            $this->assertSame('completed',$order->fresh()->status);
            if ($identified) {
                $attempt=\App\Models\EdmSubmissionAttempt::where('uuid',$draft->uuid)->firstOrFail();
                $this->post(route('admin.invoices.documents.refresh',['attempt'=>$attempt]))->assertSessionHasNoErrors();
                $this->assertDatabaseCount('edm_order_documents',2);
                $this->post(route('admin.invoices.send',['attempt'=>$attempt]),['confirm_send'=>1])->assertSessionHasNoErrors();
                $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
                $this->assertTrue($sent);
            }
        } finally {unlink($file);}
    }


    public function test_historical_vat_confirmation_fills_only_missing_lines_and_no_false_success(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        Http::fake();
        $this->account();
        $o=$this->dispatchOrder();
        $old=$o->items()->firstOrFail();
        $old->forceFill(['vat_rate'=>null,'quantity'=>1,'line_total_cents'=>6000])->save();
        $known=$o->items()->create(['product_name'=>'Known rate','sku'=>'VAT-KNOWN','quantity'=>1,
            'unit_price_cents'=>6000,'line_total_cents'=>6000,'vat_rate'=>10]);
        $o->forceFill(['shipping_cents'=>1200,'total_cents'=>13200])->save();
        $o->paytrAttempts()->update(['amount_cents'=>13200,'paid_total_cents'=>13200]);
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get(route('admin.invoices.index'))->assertOk()->assertSee('Eksik ürün KDV oranını onayla');
        $this->post(route('admin.invoices.create'),['orders'=>[$o->id],'shipping_rate'=>20])
            ->assertSessionHasErrors('invoice')->assertSessionMissing('success');
        $this->assertNull($old->fresh()->vat_rate);
        $this->assertDatabaseCount('invoice_dispatch_requests',0);
        $this->post(route('admin.invoices.create'),['orders'=>[$o->id],'missing_product_rate'=>20])
            ->assertSessionHasErrors('invoice')->assertSessionMissing('success');
        $this->assertNull($old->fresh()->vat_rate);
        $this->assertDatabaseCount('invoice_vat_confirmations',0);
        $this->post(route('admin.invoices.create'),['orders'=>[$o->id],'shipping_rate'=>20,'missing_product_rate'=>20])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(20,$old->fresh()->vat_rate);
        $this->assertSame(10,$known->fresh()->vat_rate);
        $this->assertDatabaseHas('invoice_vat_confirmations',['order_item_id'=>$old->id,'confirmed_by'=>$admin->id,'vat_rate'=>20]);
        $this->assertDatabaseCount('invoice_vat_confirmations',1);
        $draft=InvoicePreparation::where('order_id',$o->id)->firstOrFail();
        $this->assertSame(13200,$draft->gross_cents);
        $this->assertSame([20,10,20],array_column($draft->amounts['lines'],'rate'));
        $this->assertDatabaseHas('invoice_dispatch_requests',['order_id'=>$o->id,'state'=>'queued']);
        $this->post(route('admin.invoices.create'),['orders'=>[$o->id],'missing_product_rate'=>1])
            ->assertSessionHasErrors('invoice')->assertSessionMissing('success');
        $this->assertSame(20,$old->fresh()->vat_rate);
        $this->assertDatabaseCount('invoice_preparations',1);
        Http::assertNothingSent();
    }


    public function test_provider_order_document_access_requires_admin_and_same_account(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        $a=$this->account();$draft=$this->draft();$attempt=$this->claim($draft,$a);
        $attempt->forceFill(['state'=>'provider_record_found','last_load_result'=>'draft_acknowledged','observed_invoice_number'=>'A012026000000304'])->save();
        $url=route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'pdf']);
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs(\App\Models\User::factory()->create())->get($url)->assertForbidden();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->get($url)->assertNotFound();
        $pdf="%PDF-1.4\nfixture\n%%EOF\n";
        DB::table('edm_order_documents')->insert(['attempt_id'=>$attempt->id,'format'=>'pdf','account_revision'=>$a->revision,
            'invoice_id'=>$attempt->observed_invoice_number,'sha256'=>hash('sha256',$pdf),'byte_count'=>strlen($pdf),
            'signature_present'=>false,'ciphertext'=>\Illuminate\Support\Facades\Crypt::encryptString(base64_encode($pdf)),'created_at'=>now()]);
        $this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf')->assertHeader('Cache-Control','max-age=0, no-store, private');
        $this->account();$this->get($url)->assertNotFound();
    }

    public function test_new_order_payload_preserves_order_reference_and_catalog_labels(): void
    {
        $path=getenv('NEWTIC_EDM_SECOND_XSLT');
        if (!$path) $this->markTestSkipped('Pinned official template required.');
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 12:00:00','Europe/Istanbul'));
        $o=$this->dispatchOrder();
        $draft=app(\App\Services\Invoices\InvoicePreparationService::class)->prepare($o,null);
        $r=\App\Services\Invoices\EdmOrderDraftPayload::fields($draft,'2026-11-27',file_get_contents($path),$o);
        $xml=base64_decode($r['INVOICE']['CONTENT'],true);
        $this->assertStringContainsString($o->order_number,$xml);
        $this->assertStringContainsString('Private personalized label',$xml);
        $this->assertStringContainsString('Sipariş alıcısı: Private Buyer',$xml);
        $this->assertStringNotContainsString('private@example.test',$xml);
        \App\Services\Invoices\EdmOrderDocuments::assertAmounts($xml,$draft);
    }

    public function test_send_rejects_changed_order_tax_before_any_edm_request(): void
    {
        config(['app.url'=>\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL]);
        $a=$this->account();$o=$this->dispatchOrder();
        $draft=app(\App\Services\Invoices\InvoicePreparationService::class)->prepare($o,null);
        $attempt=$this->claim($draft,$a);
        $attempt->forceFill(['state'=>'provider_record_found','last_load_result'=>'draft_acknowledged','observed_invoice_number'=>'A012026000000304'])->save();
        $o->items()->update(['vat_rate'=>10]);
        Http::preventStrayRequests();Http::fake();
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->post(route('admin.invoices.send',['attempt'=>$attempt->id]),['confirm_send'=>1])
            ->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('edm_order_send_requests',0);
        Http::assertNothingSent();
    }

    public function test_order_documents_and_explicit_send_with_pinned_template(): void
    {
        $path=getenv('NEWTIC_EDM_SECOND_XSLT');
        if (!$path) $this->markTestSkipped('Pinned official template required.');
        $f=\App\Services\Invoices\EdmSandboxSmokeFixture::class;
        config(['app.url'=>$f::STAGING_URL]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 12:00:00','Europe/Istanbul'));
        $a=$this->account();$o=$this->dispatchOrder();
        $draft=app(\App\Services\Invoices\InvoicePreparationService::class)->prepare($o,null);
        $attempt=$this->claim($draft,$a);
        $number='A012026000000304';
        $attempt->forceFill(['state'=>'provider_record_found','last_load_result'=>'draft_acknowledged','observed_invoice_number'=>$number])->save();
        $r=\App\Services\Invoices\EdmOrderDraftPayload::fields($draft,'2026-11-27',file_get_contents($path),$o);
        $xml=base64_decode($r['INVOICE']['CONTENT'],true);
        $doc=new \DOMDocument();$doc->loadXML($xml,LIBXML_NONET);
        $xp=new \DOMXPath($doc);$xp->registerNamespace('i','urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $xp->registerNamespace('cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->query('/i:Invoice/cbc:ID')->item(0)->textContent=$number;
        $xml=$doc->saveXML();$pdf="%PDF-1.4\nmock only\n%%EOF\n";$sent=false;
        Http::preventStrayRequests();
        Http::fake([EdmTestClient::ENDPOINT=>function($request)use($f,$attempt,$number,$xml,$pdf,&$sent){
            $method=$request->header('SOAPAction')[0];
            if ($method==='GetInvoiceRequest') {
                $this->assertStringNotContainsString('<ISARCHIVED>true</ISARCHIVED>',$request->body());
                $this->assertStringContainsString('<UUID>'.$attempt->uuid.'</UUID>',$request->body());
                if (str_contains($request->body(),'<DIRECTION>OUT</DIRECTION>')) return Http::response($this->soap('GetInvoice',''));
                $content=str_contains($request->body(),'<INVOICE_CONTENT_TYPE>PDF</INVOICE_CONTENT_TYPE>')?$pdf:$xml;
                return Http::response($this->soap('GetInvoice','<INVOICE UUID="'.$attempt->uuid.'" ID="'.$number.'"><HEADER><SENDER>'.$f::IDENTIFIER.'</SENDER><RECEIVER>'.$f::IDENTIFIER.'</RECEIVER><PROFILEID>TEMELFATURA</PROFILEID></HEADER><CONTENT>'.base64_encode($content).'</CONTENT></INVOICE>'));
            }
            if ($method==='SendInvoiceRequest') {
                $this->assertDatabaseHas('edm_order_send_requests',['attempt_id'=>$attempt->id,'state'=>'transport_started']);
                $this->assertSame(0,DB::transactionLevel());
                $this->assertStringContainsString('UUID="'.$attempt->uuid.'"',$request->body());
                $this->assertStringNotContainsString('<CONTENT>',$request->body());
                $sent=true;
            }
            $body=match($method){
                'LoginRequest'=>'<SESSION_ID>fixture-session</SESSION_ID>',
                'LogoutRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN>',
                'GetInvoiceStatusRequest'=>'<INVOICE_STATUS UUID="'.$attempt->uuid.'" ID="'.$number.'"><HEADER><EARCHIVE>false</EARCHIVE></HEADER><STATUS>'.($sent?'PACKAGE - PROCESSING':'LOAD - SUCCEED').'</STATUS><DIRECTION>OUT</DIRECTION></INVOICE_STATUS>',
                'SendInvoiceRequest'=>'<REQUEST_RETURN><RETURN_CODE>0</RETURN_CODE></REQUEST_RETURN><INVOICE UUID="'.$attempt->uuid.'" ID="'.$number.'"/>',
                default=>throw new \RuntimeException('Unexpected method'),
            };
            return Http::response($this->soap(substr($method,0,-7),$body));
        }]);
        $admin=\App\Models\User::factory()->create();$admin->forceFill(['is_admin'=>true])->save();
        $this->actingAs($admin)->post(route('admin.invoices.documents.refresh',['attempt'=>$attempt->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('edm_order_documents',2);
        $this->get(route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'xml']))->assertOk()->assertSee($number);
        $this->assertSame($pdf,$this->get(route('admin.invoices.documents.download',['attempt'=>$attempt->id,'format'=>'pdf']))->assertOk()->getContent());
        $url=route('admin.invoices.send',['attempt'=>$attempt->id]);
        $this->post($url,[])->assertSessionHasErrors('confirm_send');
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'));
        $this->post($url,['confirm_send'=>1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('edm_order_send_requests',['attempt_id'=>$attempt->id,'state'=>'accepted_for_processing']);
        $this->assertSame('packaging',$attempt->fresh()->last_portal_state);
        $this->assertNull($attempt->fresh()->last_gib_code);
        $this->post($url,['confirm_send'=>1])->assertSessionHasErrors('invoice');
        $this->assertSame(1,Http::recorded(fn($r)=>$r->hasHeader('SOAPAction','SendInvoiceRequest'))->count());
        Http::assertNotSent(fn($r)=>$r->hasHeader('SOAPAction','LoadInvoiceRequest'));
    }

}
