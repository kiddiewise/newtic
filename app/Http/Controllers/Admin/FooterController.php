<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{MerchantFooterSetting,MerchantFooterMark,MerchantLegalPage,MerchantLegalProfile,MerchantContentPage,MegaMenuSetting};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

final class FooterController extends Controller {
    public function index(){
        $config=MerchantFooterSetting::current();
        $social=$config['social']??MegaMenuSetting::current()->only(['instagram_url','youtube_url','facebook_url','x_url']);
        return view('admin.footer-management',[
            'config'=>$config,'social'=>$social,'profile'=>MerchantLegalProfile::current(),
            'legalPages'=>MerchantLegalPage::query()->get()->keyBy('slug'),
            'pages'=>MerchantContentPage::query()->orderBy('title')->get(),
            'marks'=>MerchantFooterMark::query()->orderBy('type')->orderBy('sort_order')->orderBy('id')->get(),
            'targets'=>MerchantFooterSetting::routes(),
        ]);
    }
    public function save(Request $request){
        $data=$request->validate([
            'logo'=>['nullable','image','mimes:png,jpg,jpeg,webp','max:3072','dimensions:max_width=2400,max_height=1600'],
            'remove_logo'=>['nullable','boolean'],'logo_visible'=>['required','boolean'],'logo_width'=>['required','integer','between:80,300'],
            'brand_position'=>['required','integer','between:0,999'],'service_position'=>['required','integer','between:0,999'],
            'brand_description'=>['nullable','string','max:1000'],'service_title'=>['required','string','max:100'],
            'payment_title'=>['required','string','max:100'],'payment_text'=>['nullable','string','max:1000'],
            'social_title'=>['required','string','max:100'],'trust_title'=>['required','string','max:100'],'app_title'=>['required','string','max:100'],
            'copyright'=>['nullable','string','max:300'],
            'background'=>['nullable','regex:/^#[0-9a-fA-F]{6}$/D'],'text_color'=>['nullable','regex:/^#[0-9a-fA-F]{6}$/D'],'heading_color'=>['nullable','regex:/^#[0-9a-fA-F]{6}$/D'],
            'social'=>['nullable','array:instagram_url,youtube_url,facebook_url,x_url'],'social.*'=>['nullable','url','starts_with:https://','max:500'],
            'groups'=>['nullable','array','max:12'],'groups.*'=>['array:title,position,links'],
            'groups.*.title'=>['required','string','max:100'],'groups.*.position'=>['required','integer','between:0,999'],
            'groups.*.links'=>['nullable','array','max:20'],'groups.*.links.*'=>['array:label,target,url'],
            'groups.*.links.*.label'=>['nullable','string','max:150'],'groups.*.links.*.target'=>['required','string','max:100'],
            'groups.*.links.*.url'=>['nullable','string','max:500'],
        ]);
        $allowed=array_merge(['cookie','url'],array_map(fn($v)=>'legal:'.$v,array_keys(MerchantLegalPage::LABELS)),array_map(fn($v)=>'route:'.$v,array_keys(MerchantFooterSetting::routes())),MerchantContentPage::query()->pluck('id')->map(fn($id)=>'page:'.$id)->all());
        $groups=[];
        foreach($data['groups']??[] as $i=>$group){
            $links=[];
            foreach($group['links']??[] as $j=>$link){
                if(!in_array($link['target'],$allowed,true)||($link['target']==='url'&&!MerchantFooterSetting::safeUrl($link['url']??null)))
                    throw ValidationException::withMessages(["groups.$i.links.$j.target"=>'Geçerli sayfa veya güvenli HTTPS / site içi bağlantı seçin.']);
                $links[]=['target'=>$link['target'],'label'=>$link['label']??'','url'=>$link['target']==='url'?($link['url']??''):''];
            }
            $groups[]=['title'=>$group['title'],'position'=>$group['position'],'links'=>$links];
        }
        $old=MerchantFooterSetting::current();$path=$old['logo_path'];$newPath=null;
        if($request->hasFile('logo'))$path=$newPath='storage/'.$request->file('logo')->store('footer-brand','public');
        elseif($request->boolean('remove_logo'))$path=null;
        unset($data['logo'],$data['remove_logo']);
        $data['groups']=$groups;$data['logo_path']=$path;
        // Empty text is an intentional override, not a return to defaults.
        foreach(['brand_description','payment_text','copyright'] as $key)$data[$key]=$data[$key]??'';
        $data['social']=array_replace(array_fill_keys(['instagram_url','youtube_url','facebook_url','x_url'],null),$data['social']??[]);
        try{MerchantFooterSetting::query()->updateOrCreate(['id'=>1],['configuration'=>$data]);}
        catch(\Throwable $e){if($newPath)Storage::disk('public')->delete(substr($newPath,8));throw $e;}
        if($old['logo_path']!==$path && str_starts_with((string)$old['logo_path'],'storage/footer-brand/'))Storage::disk('public')->delete(substr($old['logo_path'],8));
        return redirect()->route('admin.footer.index')->with('success','Footer düzeni kaydedildi.');
    }
    public function createPage(Request $request){return $this->savePage($request,new MerchantContentPage);}
    public function updatePage(Request $request,MerchantContentPage $page){return $this->savePage($request,$page);}
    private function savePage(Request $request,MerchantContentPage $page){
        $data=$request->validate(['title'=>['required','string','max:180'],'slug'=>['required','regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D','max:80',Rule::unique('merchant_content_pages')->ignore($page->id)],'body'=>['required','string','max:50000'],'is_published'=>['required','boolean']]);
        $page->fill($data)->save();
        return redirect()->route('admin.footer.index')->withFragment('footer-pages')->with('success','İçerik sayfası kaydedildi.');
    }
    public function deletePage(MerchantContentPage $page){
        $config=MerchantFooterSetting::current();
        foreach($config['groups'] as $group)foreach($group['links'] as $link)if($link['target']==='page:'.$page->id)
            return back()->withErrors(['page'=>'Önce footer bağlantısını kaldırın.']);
        $page->delete();return redirect()->route('admin.footer.index')->withFragment('footer-pages')->with('success','Sayfa kaldırıldı.');
    }
    public function show(string $slug){
        $page=MerchantContentPage::query()->where('slug',$slug)->where('is_published',true)->firstOrFail();
        return response()->view('store.content-page',compact('page'));
    }
}
