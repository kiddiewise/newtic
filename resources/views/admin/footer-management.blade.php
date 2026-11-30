@extends('admin.layout')
@section('title','Footer Yönetimi | NEWTIC')
@section('content')
<div class="footer-editor" data-footer-editor>
<header class="admin-page-heading admin-heading-actions"><div><p class="admin-eyebrow">MAĞAZA VE İÇERİK</p><h1>Footer Yönetimi</h1><p>Mağazanın alt bölümünü tek ekrandan düzenleyin.</p></div><a class="admin-secondary" href="{{ route('home') }}#store-footer" target="_blank" rel="noopener noreferrer">Mağazada görüntüle ↗</a></header>
<nav class="footer-editor-nav" aria-label="Footer bölümleri">@foreach(['footer-layout'=>'Tasarım ve bağlantılar','footer-contact'=>'Müşteri hizmetleri','footer-marks'=>'Ödeme logoları','footer-pages'=>'Sayfalar'] as $id=>$title)<a class="admin-secondary" href="#{{ $id }}">{{ $title }}</a>@endforeach</nav>
<form id="footer-layout" class="admin-form footer-editor-form" method="POST" action="{{ route('admin.footer.save') }}" enctype="multipart/form-data">
@csrf @method('PATCH')
<section class="admin-panel"><div class="admin-panel-title"><h2>Logo ve görünüm</h2></div>
<div class="footer-editor-brand"><div class="footer-editor-logo"><img src="{{ asset($config['logo_path'] ?: \App\Models\ShopAppearance::current()->desktopLogo()) }}" alt="Footer logosu" width="170" height="43"><small>Mevcut footer logosu</small></div><div class="admin-settings-grid footer-editor-fields">
<label>Footer logosu<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"><small>PNG, JPG veya WebP · En çok 3 MB</small></label>
<label>Logo genişliği (px)<input type="number" name="logo_width" min="80" max="300" required value="{{ old('logo_width',$config['logo_width']) }}"></label>
<label>Logo sütun sırası<input type="number" name="brand_position" min="0" max="999" required value="{{ old('brand_position',$config['brand_position']) }}"></label>
<label class="admin-check"><input type="hidden" name="logo_visible" value="0"><input type="checkbox" name="logo_visible" value="1" @checked(old('logo_visible',$config['logo_visible']))> Logo gösterilsin</label>
<label class="admin-check"><input type="checkbox" name="remove_logo" value="1"> Mağazanın genel logosuna dön</label>
</div></div>
<label>Marka açıklaması<textarea name="brand_description" rows="3" maxlength="1000">{{ old('brand_description',$config['brand_description']??\App\Support\StoreIdentity::description()) }}</textarea></label>
<div class="footer-editor-fields">@foreach(['background'=>'Arka plan','text_color'=>'Metin rengi','heading_color'=>'Başlık rengi'] as $key=>$label)<label>{{ $label }}<input name="{{ $key }}" maxlength="7" pattern="#[0-9a-fA-F]{6}" value="{{ old($key,$config[$key]) }}" placeholder="Varsayılan tema"><small>HEX renk kodu (örn. #ffffff); boşsa mevcut tema.</small></label>@endforeach</div>
<label>En alt telif / bilgi satırı<input name="copyright" maxlength="300" value="{{ old('copyright',$config['copyright']??('© '.date('Y').' '.\App\Support\StoreIdentity::name().' · Tüm hakları saklıdır · NEWTIC')) }}"></label>
</section>
<section class="admin-panel"><div class="admin-panel-title"><h2>Başlıklar ve bağlantılar</h2><button class="admin-secondary" type="button" data-footer-add-group>+ Başlık ekle</button></div><p class="admin-description">Sırası küçük olan sütun önce gelir. Sayfa seçin veya özel URL ekleyin. Yayınlanmış yasal sayfalar ve çerez tercihleri erişilebilir kalır.</p>
<div data-footer-groups>@foreach($config['groups'] as $gi=>$group) @include('admin.footer.group',compact('gi','group')) @endforeach</div>
<template data-footer-group-template>@include('admin.footer.group',['gi'=>0,'group'=>['title'=>'','position'=>60,'links'=>[]]])</template>
<template data-footer-link-template>@include('admin.footer.link',['gi'=>0,'li'=>0,'link'=>['target'=>'route:home','label'=>'','url'=>'']])</template>
</section>
<section class="admin-panel"><h2>Diğer başlıklar ve sosyal medya</h2><div class="footer-editor-fields">
@foreach(['service_title'=>'Müşteri hizmetleri başlığı','payment_title'=>'Ödeme başlığı','social_title'=>'Sosyal medya başlığı','trust_title'=>'Güven işaretleri başlığı','app_title'=>'Uygulama bağlantıları başlığı'] as $key=>$label)<label>{{ $label }}<input name="{{ $key }}" required maxlength="100" value="{{ old($key,$config[$key]) }}"></label>@endforeach
<label>Müşteri hizmetleri sütun sırası<input type="number" name="service_position" min="0" max="999" required value="{{ old('service_position',$config['service_position']) }}"></label>
@foreach(['instagram_url'=>'Instagram','youtube_url'=>'YouTube','facebook_url'=>'Facebook','x_url'=>'X'] as $key=>$label)<label>{{ $label }}<input type="url" name="social[{{ $key }}]" maxlength="500" value="{{ old('social.'.$key,$social[$key]??'') }}" placeholder="https://"></label>@endforeach
</div><label>Ödeme açıklaması (aktif ödeme hizmeti yokken)<textarea name="payment_text" rows="2" maxlength="1000">{{ old('payment_text',$config['payment_text']) }}</textarea></label></section>
<div class="footer-editor-save"><button class="admin-primary" type="submit">Footer tasarımını kaydet</button></div>
</form>
<div class="admin-panel" id="footer-contact">
  <div class="admin-panel-title"><h2>Satıcı kimliği ve iletişim</h2></div>
  <form method="POST" action="{{ route('admin.legal.profile') }}" class="admin-form admin-settings-grid">
    @csrf @method('PATCH')<input type="hidden" name="return_view" value="footer">
    <label>Ticari unvan / satıcı adı *<input name="legal_name" maxlength="220" value="{{ old('legal_name', $profile->legal_name) }}" placeholder="Tescilli ticari unvan"></label>
    <label>İletişim e-postası *<input name="contact_email" type="email" maxlength="255" value="{{ old('contact_email', $profile->contact_email) }}" placeholder="destek@magaza.com"></label>
    <label>Telefon *<input name="contact_phone" maxlength="35" value="{{ old('contact_phone', $profile->contact_phone) }}" placeholder="+90 ..."></label>
    <label>KEP adresi<input name="kep_address" type="email" maxlength="255" value="{{ old('kep_address', $profile->kep_address) }}" placeholder="ornek@hs01.kep.tr"></label>
    <label>MERSİS numarası (varsa / uygunsa)<input name="mersis_number" maxlength="40" value="{{ old('mersis_number', $profile->mersis_number) }}"></label>
    <label>Vergi dairesi<input name="tax_office" maxlength="130" value="{{ old('tax_office', $profile->tax_office) }}"></label>
    <label>Vergi kimlik numarası<input name="tax_number" maxlength="30" value="{{ old('tax_number', $profile->tax_number) }}"></label>
    <label>Destek çalışma saatleri<input name="support_hours" maxlength="160" value="{{ old('support_hours', $profile->support_hours) }}" placeholder="Hafta içi 09.00–18.00"></label>
    <label class="admin-full">Şirket / işyeri açık adresi *<textarea name="registered_address" maxlength="2000" rows="3">{{ old('registered_address', $profile->registered_address) }}</textarea></label>
    <label class="admin-full admin-check">
      <input type="hidden" name="show_paytr_disclosure" value="0">
      <input type="checkbox" name="show_paytr_disclosure" value="1" @checked(old('show_paytr_disclosure', $profile->show_paytr_disclosure))>
      PAYTR işyeri sözleşmeme ve aktif hesabıma uygun ödeme hizmeti bilgilendirmesini göster
      <small>Yalnızca gerçekten PAYTR kullanıyorsan etkinleştir. Bu işaret kart tahsilatını açmaz.</small>
    </label>
    <div class="admin-form-actions"><button type="submit" class="admin-primary">Satıcı bilgilerini kaydet</button></div>
  </form>
</div>

<section class="admin-panel" id="footer-marks"><div class="admin-panel-title"><h2>Ödeme, banka ve diğer logolar</h2></div><p class="admin-description">Etkin ve kullanım yetkisi onaylanmış logolar footer’da gösterilir. Bu ayar ödeme yöntemini açmaz. Yalnızca mağazanızda kullanmaya yetkili olduğunuz ödeme markalarını yayınlayın.</p>
<div class="footer-editor-marks">@foreach($marks as $mark)
<article class="footer-editor-mark"><div class="footer-editor-mark-visual"><img src="{{ asset($mark->image_path) }}" alt="{{ $mark->title }}" width="80" height="38"><span>{{ $mark->is_active&&$mark->use_authorized?'Footer’da gösteriliyor':'Kapalı' }} · {{ \App\Models\MerchantFooterMark::TYPES[$mark->type]??$mark->type }}</span></div>
<form class="admin-form" method="POST" action="{{ route('admin.footer.marks.update',$mark) }}">@csrf @method('PATCH')<input type="hidden" name="return_view" value="footer"><label>Ad<input name="title" maxlength="100" required value="{{ $mark->title }}"></label><label>Sıra<input type="number" name="sort_order" min="0" max="9999" required value="{{ $mark->sort_order }}"></label><label>Resmi bağlantı<input type="url" name="verification_url" maxlength="500" value="{{ $mark->verification_url }}"></label><label class="admin-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($mark->is_active)> Etkin</label><label class="admin-check"><input type="checkbox" name="authorization_confirmed" value="1" @checked($mark->use_authorized)> Kullanım yetkim var</label><button class="admin-primary" type="submit">Kaydet</button></form>
<form method="POST" action="{{ route('admin.legal.marks.destroy',$mark) }}" onsubmit="return confirm('Bu logo kaldırılsın mı?')">@csrf @method('DELETE')<input type="hidden" name="return_view" value="footer"><button class="admin-danger" type="submit">Kaldır</button></form></article>
@endforeach</div><details class="newtic-editor-disclosure"><summary><span><strong>+ Yeni logo ekle</strong><small>Banka, ödeme, güven veya uygulama görseli</small></span><x-admin-icon name="arrow-right"/></summary><form method="POST" action="{{ route('admin.legal.marks.store') }}" enctype="multipart/form-data" class="admin-form admin-settings-grid">
    @csrf<input type="hidden" name="return_view" value="footer">
    <label>Görsel türü
      <select name="type" required>
        @foreach(\App\Models\MerchantFooterMark::TYPES as $type => $label)
          <option value="{{ $type }}" @selected(old('type') === $type)>{{ $label }}</option>
        @endforeach
      </select>
    </label>
    <label>Görsel açıklaması
      <input name="title" required maxlength="100" placeholder="Örn. izinli ödeme kuruluşu logosu" value="{{ old('title') }}">
    </label>
    <label>Görsel seç (PNG/JPG/WebP, 2 MB)
      <input type="file" name="image" accept="image/png,image/jpeg,image/webp" required>
    </label>
    <label>Doğrulama veya resmi mağaza bağlantısı (HTTPS)
      <input type="url" name="verification_url" maxlength="500" placeholder="https://" value="{{ old('verification_url') }}">
      <small>Güven damgaları ve mobil uygulamalar için zorunlu. Ödeme markasında varsa resmi link ekleyin.</small>
    </label>
    <label>Gösterim sırası
      <input type="number" name="sort_order" min="0" max="9999" value="{{ old('sort_order', 0) }}">
    </label>
    <label class="admin-check admin-full">
      <input type="checkbox" name="authorization_confirmed" value="1" required>
      Görseli yayınlamak için geçerli kullanım hakkımın, gerçek üyeliğimin veya aktif ödeme hizmeti yetkimin bulunduğunu doğruluyorum.
    </label>
    <div class="admin-form-actions"><button type="submit" class="admin-primary">İzinli görseli ekle</button></div>
  </form>
</details></section>
<section class="admin-panel" id="footer-pages"><div class="admin-panel-title"><h2>İçerik sayfaları</h2></div><p class="admin-description">Özel sayfanızı oluşturun, yayınlayın ve yukarıdaki bağlantı grubuna ekleyin. Taslaklar ziyaretçilere gösterilmez.</p>
<details class="newtic-editor-disclosure" @if($pages->isEmpty()||$errors->any()) open @endif><summary><strong>+ Yeni sayfa oluştur</strong><x-admin-icon name="arrow-right"/></summary>
@include('admin.footer.page-form',['page'=>null])</details>
@foreach($pages as $page)<details class="newtic-editor-disclosure"><summary><span><strong>{{ $page->title }}</strong><small>{{ $page->is_published?'Yayında':'Taslak' }}</small></span><x-admin-icon name="arrow-right"/></summary>@include('admin.footer.page-form',compact('page'))<form method="POST" action="{{ route('admin.footer.pages.destroy',$page) }}" onsubmit="return confirm('Sayfa kalıcı olarak silinsin mi?')">@csrf @method('DELETE')<button class="admin-danger" type="submit">Sayfayı sil</button></form></details>@endforeach
<h2>Yasal sayfalar</h2>
@foreach(\App\Models\MerchantLegalPage::LABELS as $slug=>$title) @php($document=$legalPages[$slug]??null)
<details class="newtic-editor-disclosure" id="{{ $slug }}"><summary><span><strong>{{ $document?->title??$title }}</strong><small>{{ $document?->is_published?'Yayında':'Taslak' }}</small></span><x-admin-icon name="arrow-right"/></summary>
<form class="admin-form" method="POST" action="{{ route('admin.legal.page',$slug) }}">@csrf @method('PATCH')<input type="hidden" name="return_view" value="footer"><label>Başlık<input name="title" maxlength="180" required value="{{ $document?->title??$title }}"></label><label>İçerik<textarea name="body" rows="8" maxlength="50000">{{ $document?->body }}</textarea><small>Yayın için en az 200 karakter; hukuki kontrol gereklidir.</small></label><label class="admin-check"><input type="hidden" name="is_published" value="0"><input type="checkbox" name="is_published" value="1" @checked($document?->is_published)> Hukuki kontrolü tamamladım, yayınla</label><button class="admin-primary" type="submit">Sayfayı kaydet</button></form></details>@endforeach
</section></div>
@endsection
