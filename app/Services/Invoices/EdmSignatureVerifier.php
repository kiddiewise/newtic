<?php
namespace App\Services\Invoices;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Symfony\Component\Process\Process;

/** Strict XMLDSig verification, not qualified signature or fiscal approval. */
final class EdmSignatureVerifier
{
    private const DS='http://www.w3.org/2000/09/xmldsig#';
    private const C14N=['http://www.w3.org/TR/2001/REC-xml-c14n-20010315','http://www.w3.org/2001/10/xml-exc-c14n#','http://www.w3.org/2006/12/xml-c14n11'];
    public function verify(#[\SensitiveParameter] string $xml): array
    {
        $result=static fn(string $state)=>['state'=>$state,'signature_verified'=>$state==='verified','qualified_signature_verified'=>false,'revocation_verified'=>false,'fiscal_success_confirmed'=>false];
        if ($xml===''||strlen($xml)>2*1024*1024||preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) return $result('invalid_xml');
        $d=new DOMDocument();
        if (!@$d->loadXML($xml,LIBXML_NONET)||$d->doctype||$d->documentElement?->namespaceURI!=='urn:oasis:names:specification:ubl:schema:xsd:Invoice-2'||$d->documentElement->localName!=='Invoice') return $result('invalid_xml');
        $x=new DOMXPath($d);$x->registerNamespace('ds',self::DS);
        $s=$x->query('//ds:Signature');
        if ($s->length!==1) return $result($s->length===0?'unsigned':'unsupported_signature');
        $sig=$s->item(0);
        if ($x->query('ds:SignedInfo',$sig)->length!==1||$x->query('ds:SignatureValue',$sig)->length!==1
            ||$x->query('ds:KeyInfo/ds:X509Data/ds:X509Certificate',$sig)->length<1
            ||$x->query('ds:KeyInfo/*[not(self::ds:X509Data)]',$sig)->length!==0
            ||$x->query('//ds:RetrievalMethod|//ds:Manifest',$sig)->length!==0) return $result('unsupported_signature');
        $ids=[];$args=[];
        foreach ($x->query('//*[@Id or @ID or @id or @xml:id]') as $node) {
            foreach (['Id','ID','id'] as $name) {
                if (!$node->hasAttribute($name)) continue;
                $id=$node->getAttribute($name);
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,199}$/D',$id)||isset($ids[$id])) return $result('ambiguous_id');
                $ids[$id]=$node;
                $args[$name.':'.$node->namespaceURI.':'.$node->localName]=['--id-attr:'.$name,($node->namespaceURI?$node->namespaceURI.':':'').$node->localName];
            }
            if ($node->hasAttributeNS('http://www.w3.org/XML/1998/namespace','id')) return $result('unsupported_id');
        }
        $refs=$x->query('ds:SignedInfo/ds:Reference',$sig);
        if ($refs->length<1||$refs->length>8) return $result('unsupported_reference');
        $rootCovered=false;
        foreach ($refs as $ref) {
            if (!$ref->hasAttribute('URI')) return $result('unsupported_reference');
            $uri=$ref->getAttribute('URI');
            if ($uri!==''&&(!str_starts_with($uri,'#')||!isset($ids[substr($uri,1)]))) return $result('external_or_unknown_reference');
            $root=$uri===''||$ids[substr($uri,1)]===$d->documentElement;
            if (!$root) {
                $target=$ids[substr($uri,1)];$inside=false;
                for ($n=$target;$n instanceof DOMElement;$n=$n->parentNode) if ($n===$sig) {$inside=true;break;}
                if (!$inside) return $result('unsupported_reference');
            }
            $transforms=$x->query('ds:Transforms/ds:Transform',$ref);$enveloped=false;
            foreach ($transforms as $t) {
                $alg=$t->getAttribute('Algorithm');
                if ($alg===self::DS.'enveloped-signature'&&$root&&!$enveloped) {$enveloped=true;continue;}
                if (!in_array($alg,self::C14N,true)) return $result('unsupported_transform');
            }
            if ($root) {if (!$enveloped) return $result('unsupported_transform');$rootCovered=true;}
            $digest=$x->query('ds:DigestMethod',$ref);
            if ($digest->length!==1||!in_array($digest->item(0)->getAttribute('Algorithm'),['http://www.w3.org/2001/04/xmlenc#sha256','http://www.w3.org/2001/04/xmldsig-more#sha384','http://www.w3.org/2001/04/xmlenc#sha512'],true)) return $result('unsupported_digest');
        }
        if (!$rootCovered) return $result('invoice_not_signed');
        $canon=$x->query('ds:SignedInfo/ds:CanonicalizationMethod',$sig);
        $method=$x->query('ds:SignedInfo/ds:SignatureMethod',$sig);
        if ($canon->length!==1||!in_array($canon->item(0)->getAttribute('Algorithm'),self::C14N,true)
            ||$method->length!==1||!in_array($method->item(0)->getAttribute('Algorithm'),['http://www.w3.org/2001/04/xmldsig-more#rsa-sha256','http://www.w3.org/2001/04/xmldsig-more#rsa-sha384','http://www.w3.org/2001/04/xmldsig-more#rsa-sha512'],true)) return $result('unsupported_algorithm');
        $binary=(string)config('edm.signature_binary','/usr/bin/xmlsec1');
        $ca=(string)config('edm.signature_trust_pem','');
        $pin=strtolower((string)config('edm.signature_trust_sha256',''));
        if (!str_starts_with($binary,'/')||!is_file($binary)||!is_executable($binary)||!function_exists('proc_open')) return $result('verifier_unavailable');
        if (!str_starts_with($ca,'/')||!is_readable($ca)||!is_file($ca)||!preg_match('/^[a-f0-9]{64}$/D',$pin)||!hash_equals($pin,hash_file('sha256',$ca))) return $result('trust_not_configured');
        $file=tempnam(sys_get_temp_dir(),'nt-edm-sign-');
        if ($file===false) return $result('verifier_unavailable');
        try {
            chmod($file,0600);
            if (file_put_contents($file,$xml,LOCK_EX)!==strlen($xml)) return $result('verifier_unavailable');
            $cmd=[$binary,'--verify','--enabled-reference-uris','empty,same-doc','--enabled-key-data','x509','--trusted-pem',$ca];
            foreach ($args as $arg) array_push($cmd,...$arg);
            $cmd[]=$file;
            $p=new Process($cmd,null,null,null,15);
            $p->disableOutput();$p->run();
            return $result($p->isSuccessful()?'verified':'verification_failed');
        } catch(\Throwable) {return $result('verifier_unavailable');}
        finally {@unlink($file);}
    }
}
