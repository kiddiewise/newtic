<section class="footer-editor-group" data-footer-group>
  <div class="footer-editor-group-head"><label>Başlık<input data-group-field="title" name="groups[{{ $gi }}][title]" maxlength="100" required value="{{ $group['title'] }}"></label><label>Sıra<input data-group-field="position" name="groups[{{ $gi }}][position]" type="number" min="0" max="999" required value="{{ $group['position'] }}"></label><button type="button" class="admin-danger" data-footer-remove-group>Grubu kaldır</button></div>
  <div data-footer-links>@foreach($group['links']??[] as $li=>$link) @include('admin.footer.link',compact('gi','li','link')) @endforeach</div>
  <button type="button" class="admin-secondary" data-footer-add-link>+ Bağlantı ekle</button>
</section>