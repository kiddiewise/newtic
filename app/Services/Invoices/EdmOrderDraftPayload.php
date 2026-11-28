<?php
namespace App\Services\Invoices;

use App\Models\InvoicePreparation;
use DomainException;
use DOMDocument;
use DOMXPath;

/** Sandbox transport only: preserve quantities, taxes and amounts, replace
 * names and identifiers with the provider's own example identities. */
final class EdmOrderDraftPayload
{
    public static function fields(InvoicePreparation $draft,string $date,string $template,?\App\Models\Order $order=null,?array $route=null,bool $live=false): array {
        EdmSecondSandboxFixture::templateKind($template);
        $snapshot=$draft->amounts;
        InvoiceSnapshotRules::validate($snapshot);
        if (!hash_equals($draft->snapshot_hash,hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))) throw new DomainException('ORDER_SNAPSHOT_CHANGED');
        // Existing Polaris test site alone has explicit merchant consent for
        // site-entered synthetic names and addresses. Other stores use the
        // anonymized path, even for test orders.
        if ($live && (!$order||$order->is_test||!isset($route['merchant'])||EdmLiveConfiguration::account()->profile!==$route['merchant'])) throw new DomainException('LIVE_ORDER_DATA_SCOPE');
        if ($order!==null && ((!$live&&(!InvoiceDispatch::staging()||!$order->is_test))||$order->id!==$draft->order_id))
            throw new DomainException('ORDER_DATA_SCOPE');
        if (!EdmMerchantProfile::legacy()&&empty($route['merchant'])) $order=null;
        if ($order===null) {
            foreach ($snapshot['lines'] as $i=>&$line) $line['label']=$line['kind']==='shipping'?'Kargo':'Ürün '.($i+1);
            unset($line);
        }
        $copy=new InvoicePreparation(['uuid'=>$draft->uuid,'gross_cents'=>$draft->gross_cents,'amounts'=>$snapshot,
            'snapshot_hash'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]);
        $f=EdmSandboxSmokeFixture::class;
        $party=['identifier'=>$f::IDENTIFIER,'name'=>'EDM Bilişim Sistemleri ve Danışmanlık Hizmetleri A.Ş.',
            'address'=>'Cansızoğlu işhanı No:7/35 Mecidiyeköy','district'=>'Şişli','city'=>'İstanbul','tax_office'=>'Esenler'];
        if (isset($route['merchant'])) $party=$route['merchant']['seller'];
        $buyer=$party;
        if ($order!==null) {
            // Keep the verified EDM sandbox VKN/aliases. Site-entered test
            // recipient names and addresses are included in UBL note, not
            // assigned a false tax identity. Actual recipient routing is separate.
            $buyer['address']=$order->street_address;
            $buyer['district']=$order->district;
            $buyer['city']=$order->city;
        }
        if ($route!==null) {
            if ($order===null) throw new DomainException('EINVOICE_ROUTE_SCOPE');
            $buyer=$route['buyer'];
        }
        $xml=(new UblSaleCandidate(new InvoicePreparationXml))->rehearseEdmDraft($copy,$party,$buyer,$f::PROFILE,$date,$order?->order_number??$draft->uuid,$order?->placed_at?->timezone('Europe/Istanbul')->toDateString()??$date)['xml'];
        $doc=new DOMDocument();
        if (!$doc->loadXML($xml,LIBXML_NONET)||$doc->doctype) throw new DomainException('ORDER_XML_INVALID');
        $xp=new DOMXPath($doc);
        $xp->registerNamespace('cac','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root=$doc->documentElement;
        $cac='urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
        $cbc='urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
        $add=static function($parent,$ns,$name,$value=null) use($doc){
            $el=$doc->createElementNS($ns,$name);$parent->appendChild($el);
            if ($value!==null) $el->appendChild($doc->createTextNode($value));
            return $el;
        };
        if ($order!==null&&$route===null) {
            $note=$add($root,$cbc,'cbc:Note','Sipariş alıcısı: '.($order->company_title?:$order->customer_name));
            $currency=$doc->getElementsByTagNameNS($cbc,'DocumentCurrencyCode')->item(0);
            $root->insertBefore($note,$currency);
        }
        $ref=$add($root,$cac,'cac:AdditionalDocumentReference');
        $root->insertBefore($ref,$xp->query('cac:Signature',$root)->item(0));
        $add($ref,$cbc,'cbc:ID',$draft->uuid);
        $add($ref,$cbc,'cbc:IssueDate',$date);
        $bin=$add($add($ref,$cac,'cac:Attachment'),$cbc,'cbc:EmbeddedDocumentBinaryObject',base64_encode($template));
        foreach (['filename'=>UblSaleCandidate::EDM_SERIAL_SENTINEL.'.xslt','characterSetCode'=>'UTF-8','encodingCode'=>'Base64','mimeCode'=>'application/xml'] as $k=>$v) $bin->setAttribute($k,$v);
        $xml=$doc->saveXML();
        EdmUblNamespace::assertTransport($xml);
        (new UblCandidatePreflight)->validateProviderDraft($xml,$snapshot,$draft->uuid,$f::PROFILE);
        $fields=EdmSandboxLoadPayload::fields($xml,$draft->uuid,$f::PROFILE,$route['merchant']['gb']??$f::GB,$route['alias']??$f::PK);
        $header=$fields['INVOICE']['HEADER'];
        $fields['INVOICE']['HEADER']=array_slice($header,0,6,true)+['INVOICESERIAL_REQUESTED'=>$route['merchant']['einvoice_series']??$f::SERIES]+array_slice($header,6,null,true);
        $fields['GENERATEINVOICEIDONLOAD']='true';
        return $fields;
    }
}
