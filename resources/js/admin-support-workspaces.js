// Reveal invalid fields without disabling or removing any optional input.
document.querySelectorAll('[data-editor-workspace]').forEach(form=>{
  form.addEventListener('invalid',event=>{
    for(let el=event.target.parentElement;el&&el!==form;el=el.parentElement)
      if(el instanceof HTMLDetailsElement)el.open=true;
  },true);
  const external=[...document.querySelectorAll('[data-editor-external-submit]')].filter(button=>button.form===form);
  const originalText=new Map(external.map(button=>[button,button.textContent]));
  form.addEventListener('submit',event=>{
    if(event.defaultPrevented||!form.checkValidity())return;
    for(const button of external){button.disabled=true;button.textContent='Kaydediliyor…';}
  });
  window.addEventListener('pageshow',event=>{if(event.persisted)for(const button of external){button.disabled=false;button.textContent=originalText.get(button);}});
});
const categories=document.querySelector('[data-category-workspace]');
if(categories){
  const box=categories.querySelector('[data-category-search]'),input=box?.querySelector('input');
  const rows=[...categories.querySelectorAll('[data-category-tree-item]')];
  const count=categories.querySelector('[data-category-match-count]'),empty=categories.querySelector('[data-category-no-match]');
  const normalize=value=>value.toLocaleLowerCase('tr-TR').normalize('NFC').trim();
  if(box&&input&&rows.length){
    box.hidden=false;
    const filter=()=>{
      const query=normalize(input.value);let found=0;
      for(const row of rows){const match=normalize(row.dataset.categoryQuery||'').includes(query);row.hidden=!match;if(match)found++;}
      if(count)count.textContent=found+' / '+rows.length+' kategori';
      if(empty)empty.hidden=found!==0;
    };
    input.addEventListener('input',filter);filter();
  }
}
