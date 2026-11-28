<?php
return [
    'signature_binary'=>env('EDM_XMLSEC_BINARY','/usr/bin/xmlsec1'),
    'signature_trust_pem'=>env('EDM_SIGNATURE_TRUST_PEM',''),
    'signature_trust_sha256'=>env('EDM_SIGNATURE_TRUST_SHA256',''),
];
