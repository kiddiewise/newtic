const editor=document.querySelector('[data-footer-editor]');
if(editor){
 const form=editor.querySelector('#footer-layout'),groups=editor.querySelector('[data-footer-groups]');
 const groupTemplate=editor.querySelector('[data-footer-group-template]'),linkTemplate=editor.querySelector('[data-footer-link-template]');
 const sync=()=>{
  [...groups.querySelectorAll('[data-footer-group]')].forEach((group,gi)=>{
   group.querySelectorAll('[data-group-field]').forEach(el=>el.name='groups['+gi+']['+el.dataset.groupField+']');
   [...group.querySelectorAll('[data-footer-link]')].forEach((link,li)=>{
    link.querySelectorAll('[data-link-field]').forEach(el=>el.name='groups['+gi+'][links]['+li+']['+el.dataset.linkField+']');
    link.querySelector('[data-footer-url]').hidden=link.querySelector('[data-link-field="target"]').value!=='url';
   });
  });
 };
 editor.addEventListener('change',event=>{if(event.target.matches('[data-link-field="target"]'))sync();});
 editor.addEventListener('click',event=>{
  const button=event.target.closest('button');if(!button)return;
  const group=button.closest('[data-footer-group]'),link=button.closest('[data-footer-link]');
  if(button.hasAttribute('data-footer-add-group')){if(groups.children.length>=12)return;groups.append(groupTemplate.content.cloneNode(true));groups.lastElementChild.querySelector('input').focus();}
  else if(button.hasAttribute('data-footer-add-link')&&group){const list=group.querySelector('[data-footer-links]');if(list.children.length>=20)return;list.append(linkTemplate.content.cloneNode(true));list.lastElementChild.querySelector('input').focus();}
  else if(button.hasAttribute('data-footer-remove-group')&&group){if(confirm('Bu bağlantı grubu kaldırılsın mı?'))group.remove();}
  else if(button.hasAttribute('data-footer-remove-link')&&link)link.remove();
  else if(button.hasAttribute('data-footer-move')&&link){const other=Number(button.dataset.footerMove)<0?link.previousElementSibling:link.nextElementSibling;if(other){if(Number(button.dataset.footerMove)<0)other.before(link);else other.after(link);button.focus();}}
  else return;
  sync();
 });
 form.addEventListener('submit',sync);sync();
}
