<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class MerchantFooterSetting extends Model {
    protected $fillable=['id','configuration'];
    protected $casts=['configuration'=>'array'];
    public static function defaults(): array {
        $link=fn($target,$label='')=>['target'=>$target,'label'=>$label,'url'=>''];
        return [
            'logo_path'=>null,'logo_visible'=>true,'logo_width'=>170,'brand_position'=>10,'brand_description'=>null,
            'service_position'=>50,'service_title'=>'Müşteri Hizmetleri',
            'payment_title'=>'Ödeme Yöntemleri','payment_text'=>'Etkin ödeme seçenekleri siparişin ödeme adımında gösterilir.',
            'social_title'=>'Bizi Takip Edin','trust_title'=>'Doğrulanabilir işaretler','app_title'=>'Resmi mobil uygulamalar',
            'social'=>null,'copyright'=>null,'background'=>null,'text_color'=>null,'heading_color'=>null,
            'groups'=>[
                ['title'=>'Kurumsal','position'=>20,'links'=>[$link('legal:hakkimizda'),$link('legal:iletisim'),$link('legal:islem-rehberi'),$link('legal:uyelik-sozlesmesi'),$link('route:search','Tüm ürünler'),$link('route:blog.index','Blog & Rehber')]],
                ['title'=>'Yardım Merkezi','position'=>30,'links'=>[$link('legal:on-bilgilendirme-formu'),$link('legal:mesafeli-satis-sozlesmesi'),$link('legal:teslimat-ve-iade'),$link('route:account.index','Siparişlerim')]],
                ['title'=>'Gizlilik & KVKK','position'=>40,'links'=>[$link('legal:kvkk-aydinlatma'),$link('legal:gizlilik-politikasi'),$link('legal:cerez-politikasi'),$link('cookie','Çerez tercihleri')]],
            ],
        ];
    }
    public static function current(): array {
        return array_replace(static::defaults(),static::query()->find(1)?->configuration??[]);
    }
    public static function routes(): array {
        return ['home'=>'Ana sayfa','search'=>'Tüm ürünler','blog.index'=>'Blog & Rehber','account.index'=>'Siparişlerim','cart.index'=>'Sepetim'];
    }
    public static function safeUrl(?string $url): bool {
        if(!$url || preg_match('/[\x00-\x20\x7f\\\\]/',$url)) return false;
        if(str_starts_with($url,'/')&&!str_starts_with($url,'//')) return true;
        return str_starts_with($url,'https://') && filter_var($url,FILTER_VALIDATE_URL)!==false && !parse_url($url,PHP_URL_USER) && !parse_url($url,PHP_URL_PASS);
    }
    public static function publicGroups(array $configuration,array $legal): array {
        $pages=MerchantContentPage::query()->where('is_published',true)->get()->keyBy('id');
        $groups=[];$seen=[];
        foreach($configuration['groups'] as $group){
            $links=[];
            foreach($group['links']??[] as $link){
                $target=$link['target'];$label=$link['label']??'';$url=null;
                if(str_starts_with($target,'legal:') && isset($legal[$slug=substr($target,6)])){
                    $url=route('legal.show',$slug);$label=$label?:$legal[$slug]->title;
                }elseif(str_starts_with($target,'page:') && ($page=$pages->get((int)substr($target,5)))){
                    $url=route('content.show',$page->slug);$label=$label?:$page->title;
                }elseif(str_starts_with($target,'route:') && isset(static::routes()[$name=substr($target,6)])){
                    $url=route($name);$label=$label?:static::routes()[$name];
                }elseif($target==='url' && static::safeUrl($link['url']??null)){
                    $url=$link['url'];$label=$label?:$url;
                }elseif($target==='cookie'){$label=$label?:'Çerez tercihleri';}
                else continue;
                $links[]=['target'=>$target,'label'=>$label,'url'=>$url];$seen[$target]=true;
            }
            if($links)$groups[]=['title'=>$group['title'],'position'=>$group['position'],'links'=>$links];
        }
        // Published legal documents and privacy controls must remain discoverable.
        $missing=[];
        foreach($legal as $slug=>$page)if(!isset($seen['legal:'.$slug]))$missing[]=['target'=>'legal:'.$slug,'label'=>$page->title,'url'=>route('legal.show',$slug)];
        if(!isset($seen['cookie']))$missing[]=['target'=>'cookie','label'=>'Çerez tercihleri','url'=>null];
        if($missing)$groups[]=['title'=>'Yasal bilgiler','position'=>999,'links'=>$missing];
        return $groups;
    }
}
