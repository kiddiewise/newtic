// Optional selection feedback; native form submission and server validation remain unchanged.
const workspace=document.querySelector('.invoice-workspace');
const bulk=workspace?.querySelector('#invoice-bulk');
if(bulk){
  const boxes=[...workspace.querySelectorAll('[data-invoice-select]')];
  const label=workspace.querySelector('[data-invoice-selection]');
  const submit=workspace.querySelector('button[form="invoice-bulk"]');
  const disabled=submit?.disabled;
  const update=()=>{
    const count=boxes.filter(box=>!box.disabled&&box.checked).length;
    if(label) label.textContent=count?count+' sipariş seçildi':'Seçim yapın';
    if(submit) submit.disabled=!!disabled||count===0;
  };
  boxes.forEach(box=>box.addEventListener('change',update));
  window.addEventListener('pageshow',update);
  update();
}
