// Native anchors remain functional without JS. Open only the targeted disclosure.
const workspace=document.querySelector('[data-order-workspace]');
if(workspace){
  const allowed=new Set(['order-items','order-shipping','order-invoice','order-customer','order-payment','order-manage','order-returns']);
  function reveal(hash,focus=false){
    const id=hash.replace(/^#/,'');
    if(!allowed.has(id))return;
    const target=document.getElementById(id);
    if(!target||!workspace.contains(target))return;
    for(let node=target;node&&node!==workspace;node=node.parentElement)if(node instanceof HTMLDetailsElement)node.open=true;
    const inner=target.querySelector('[data-workspace-panel]');
    if(inner)inner.open=true;
    if(focus){
      if(!target.hasAttribute('tabindex'))target.tabIndex=-1;
      target.focus({preventScroll:true});
      target.scrollIntoView({block:'start',behavior:'instant'});
    }
  }
  document.addEventListener('click',event=>{
    const link=event.target.closest('a[data-workspace-jump]');
    if(!link||event.defaultPrevented||event.button!==0||event.metaKey||event.ctrlKey||event.altKey||event.shiftKey)return;
    const hash=link.getAttribute('href')||'';
    if(!hash.startsWith('#'))return;
    event.preventDefault();
    if(location.hash!==hash)history.pushState(null,'',hash);
    reveal(hash,true);
  });
  window.addEventListener('hashchange',()=>reveal(location.hash,true));
  if(location.hash)requestAnimationFrame(()=>reveal(location.hash,true));
}
