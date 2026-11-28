<?php
namespace App\Services\Invoices;

use DomainException;

final class EdmLiveEndpoint
{
    public static function validate(string $url): string
    {
        $url=trim($url);
        $p=parse_url($url);
        $host=strtolower($p['host']??'');
        if (!is_array($p)||($p['scheme']??null)!=='https'||!preg_match('/^[a-z0-9-]+\.edmbilisim\.com\.tr$/D',$host)
            ||str_contains($host,'test')||str_contains($host,'sandbox')||str_contains($host,'demo')
            ||isset($p['user'])||isset($p['pass'])||isset($p['port'])||isset($p['query'])||isset($p['fragment'])
            ||!preg_match('~^/EFaturaEDM[A-Za-z0-9]*/EFaturaEDM\.svc$~D',$p['path']??''))
            throw new DomainException('LIVE_ENDPOINT_INVALID');
        return 'https://'.$host.$p['path'];
    }
}
