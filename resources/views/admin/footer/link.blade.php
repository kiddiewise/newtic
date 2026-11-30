<div class="footer-editor-link" data-footer-link>
  <label>Bağlantı metni<input data-link-field="label" name="groups[{{ $gi }}][links][{{ $li }}][label]" maxlength="150" value="{{ $link['label']??'' }}" placeholder="Sayfa başlığını kullan"></label>
  <label>Hedef<select data-link-field="target" name="groups[{{ $gi }}][links][{{ $li }}][target]" required>
    <optgroup label="Yasal sayfalar">@foreach(\App\Models\MerchantLegalPage::LABELS as $slug=>$label)<option value="legal:{{ $slug }}" @selected($link['target']==='legal:'.$slug)>{{ $legalPages[$slug]->title??$label }} @unless(isset($legalPages[$slug])&&$legalPages[$slug]->is_published)(taslak)@endunless</option>@endforeach</optgroup>
    <optgroup label="Mağaza">@foreach($targets as $key=>$label)<option value="route:{{ $key }}" @selected($link['target']==='route:'.$key)>{{ $label }}</option>@endforeach<option value="cookie" @selected($link['target']==='cookie')>Çerez tercihleri</option></optgroup>
    <optgroup label="Özel sayfalar">@foreach($pages as $page)<option value="page:{{ $page->id }}" @selected($link['target']==='page:'.$page->id)>{{ $page->title }} @unless($page->is_published)(taslak)@endunless</option>@endforeach</optgroup>
    <option value="url" @selected($link['target']==='url')>Özel bağlantı (URL)</option>
  </select></label>
  <label data-footer-url>Bağlantı adresi<input data-link-field="url" name="groups[{{ $gi }}][links][{{ $li }}][url]" maxlength="500" value="{{ $link['url']??'' }}" placeholder="https://... veya /sayfa"></label>
  <div class="footer-editor-link-actions"><button class="admin-secondary" type="button" data-footer-move="-1" aria-label="Bağlantıyı yukarı taşı">↑</button><button class="admin-secondary" type="button" data-footer-move="1" aria-label="Bağlantıyı aşağı taşı">↓</button><button type="button" class="admin-danger" data-footer-remove-link>Sil</button></div>
</div>