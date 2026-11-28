<?php
namespace Tests\Feature;

use App\Services\Invoices\EdmSignatureVerifier;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class EdmSignatureVerifierTest extends TestCase
{
    public function test_unsigned_and_external_xml_are_rejected(): void
    {
        $v=new EdmSignatureVerifier;
        $this->assertSame('unsigned',$v->verify('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>')['state']);
        $this->assertSame('invalid_xml',$v->verify('<!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///etc/passwd">]><Invoice>&x;</Invoice>')['state']);
        $this->assertFalse($v->verify('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><Signature xmlns="http://www.w3.org/2000/09/xmldsig#"/></Invoice>')['signature_verified']);
    }

    public function test_local_xmlsec_checks_signature_and_rejects_tampering_and_unpinned_ca(): void
    {
        if (!is_executable('/usr/bin/xmlsec1')) $this->markTestSkipped('xmlsec1 is required for the real cryptographic regression.');
        $dir=sys_get_temp_dir().'/newtic-sign-'.bin2hex(random_bytes(12));mkdir($dir,0700);
        try {
            $key=$dir.'/key.pem';$cert=$dir.'/cert.pem';$input=$dir.'/input.xml';$output=$dir.'/signed.xml';
            $p=new Process(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',$key,'-out',$cert,'-subj','/CN=NEWTIC isolated XML signature test','-days','2','-addext','basicConstraints=critical,CA:TRUE']);
            $p->mustRun();
            file_put_contents($input,<<<'XML'
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><Total>120.00</Total><ds:Signature><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="http://www.w3.org/TR/2001/REC-xml-c14n-20010315"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><ds:Reference URI=""><ds:Transforms><ds:Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue/></ds:Reference></ds:SignedInfo><ds:SignatureValue/><ds:KeyInfo><ds:X509Data><ds:X509Certificate/></ds:X509Data></ds:KeyInfo></ds:Signature></Invoice>
XML);
            (new Process(['/usr/bin/xmlsec1','--sign','--privkey-pem',$key.','.$cert,'--output',$output,$input]))->mustRun();
            $xml=file_get_contents($output);
            config(['edm.signature_binary'=>'/usr/bin/xmlsec1','edm.signature_trust_pem'=>$cert,'edm.signature_trust_sha256'=>hash_file('sha256',$cert)]);
            $v=new EdmSignatureVerifier;
            $r=$v->verify($xml);
            $this->assertTrue($r['signature_verified'],$r['state']);
            $this->assertFalse($r['qualified_signature_verified']);
            $this->assertFalse($r['fiscal_success_confirmed']);
            $this->assertSame('verification_failed',$v->verify(str_replace('120.00','121.00',$xml))['state']);
            $this->assertSame('external_or_unknown_reference',$v->verify(str_replace('URI=""','URI="https://example.invalid/reference"',$xml))['state']);
            config(['edm.signature_trust_sha256'=>str_repeat('0',64)]);
            $this->assertSame('trust_not_configured',$v->verify($xml)['state']);
        } finally {
            foreach(glob($dir.'/*')?:[] as $file) unlink($file);
            rmdir($dir);
        }
    }
}
