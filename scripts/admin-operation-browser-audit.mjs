// Isolated browser regression: synthetic fixture, no real provider or merchant calls.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {chromium} from 'playwright';
const assets = new Map(await Promise.all([
  ['resources/js/admin-operation-feedback.js','text/javascript'],
  ['resources/js/admin-operation-state.js','text/javascript'],
  ['resources/css/admin-mobile-navigation.css','text/css']
].map(async ([path,type]) => ['/'+path,{type,body:await readFile(new URL('../'+path,import.meta.url))}])));
const html = flash => `<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/resources/css/admin-mobile-navigation.css"><style>body{margin:0;font-family:Arial,sans-serif}main{padding:150px 12px 30px;min-height:100vh}button,a{font:inherit}main a{display:block;margin:14px 0}form{margin:20px 0}</style><body class="admin-body"><div class="admin-app-active"><div class="admin-workspace"><main>${flash}<form method="POST" action="/submit" data-order-progress="Fatura oluşturma isteği gönderiliyor"><input name="orders[]" value="1" type="hidden"><input name="rate" required value="20"><button type="submit">Fatura oluştur</button></form><a id="pdf" href="/pdf" data-order-pdf="Belge hazırlanıyor">PDF</a><a id="bad" href="/bad" data-order-pdf="Belge hazırlanıyor">Bad PDF</a><section id="order-shipping" tabindex="-1">Kargo</section></main><nav class="newtic-order-quickbar" aria-label="Sipariş hızlı işlemleri">${['Barkodu görüntüle','Fatura görüntüle','Hazırlama fişi'].map(label=>`<a class="newtic-quick-action" href="#order-shipping"><span class="newtic-quick-icon" aria-hidden="true">□</span><span class="newtic-quick-label">${label}</span></a>`).join('')}</nav></div><nav class="admin-mobile-nav">${['Siparişler','Ürünler','Analizler','Daha Fazla'].map(label=>`<a class="admin-mobile-nav-item" href="#order-shipping">${label}</a>`).join('')}</nav></div><script type="module" src="/resources/js/admin-operation-feedback.js"></script></body></html>`;
const counts={pdf:0,post:0};
let validPost=false;
const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms));
const server=createServer(async (req,res)=>{
  const url=new URL(req.url,'http://localhost').pathname;
  const asset=assets.get(url);
  if(asset){res.writeHead(200,{'Content-Type':asset.type});res.end(asset.body);return;}
  if(url==='/pdf'){counts.pdf++;await delay(650);res.writeHead(200,{'Content-Type':'application/pdf','Content-Disposition':'attachment; filename="test.pdf"'});res.end('%PDF-1.4\nsynthetic fixture');return;}
  if(url==='/bad'){res.writeHead(200,{'Content-Type':'text/html'});res.end('<html>not a PDF</html>');return;}
  if(url==='/submit'&&req.method==='POST'){counts.post++;let body='';for await(const part of req)body+=part;validPost=new URLSearchParams(body).get('rate')==='20';res.writeHead(303,{Location:'/success'});res.end();return;}
  const flash=url==='/success'?'<div class="admin-alert-success">Saved</div>':url==='/error'?'<div class="admin-alert-error">Error</div>':'';
  res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});res.end(html(flash));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port;
let browser;
try{
  browser=await chromium.launch({headless:true});
  const context=await browser.newContext({viewport:{width:320,height:700},reducedMotion:'reduce',acceptDownloads:true});
  await context.route('**/*',route=>route.request().url().startsWith(origin+'/')?route.continue():route.abort());
  const page=await context.newPage();const errors=[];page.on('pageerror',error=>errors.push(error.message));
  const panel=page.locator('.newtic-operation-progress');
  const open=async(path='/')=>{await page.goto(origin+path);await panel.waitFor({state:'attached'});};
  await open();
  for(const width of [320,360,390,768,900]){
    await page.setViewportSize({width,height:700});
    const geometry=await page.evaluate(()=>{
      const rect=el=>el.getBoundingClientRect();
      const tray=document.querySelector('.newtic-order-quickbar'),nav=document.querySelector('.admin-mobile-nav');
      return {trayBottom:rect(tray).bottom,navTop:rect(nav).top,overflow:document.documentElement.scrollWidth>innerWidth,actions:[...tray.querySelectorAll('a')].map(a=>({height:rect(a).height,scroll:a.scrollHeight,client:a.clientHeight}))};
    });
    assert.ok(Math.abs(geometry.trayBottom-geometry.navTop)<=1,`tray gap/overlap at ${width}: ${JSON.stringify(geometry)}`);
    assert.equal(geometry.overflow,false);
    assert.ok(geometry.actions.every(x=>x.height>=44&&x.scroll<=x.client+1),`action overflow at ${width}`);
  }
  await page.setViewportSize({width:1024,height:700});assert.equal(await page.locator('.newtic-order-quickbar').isVisible(),false);
  await page.setViewportSize({width:320,height:700});
  const download=page.waitForEvent('download');
  await page.locator('#pdf').click();
  await panel.locator('[data-state]').count(); // panel is itself the state container
  assert.equal(await panel.getAttribute('data-state'),'pending');
  assert.equal(await panel.locator('.newtic-operation-symbol').textContent(),'🤔');
  assert.equal(await panel.locator('.newtic-operation-symbol').getAttribute('aria-hidden'),'true');
  assert.equal(await panel.locator('.newtic-operation-symbol').evaluate(e=>getComputedStyle(e).animationName),'none');
  assert.equal(await panel.locator('.newtic-operation-meter span').evaluate(e=>getComputedStyle(e).animationName),'none');
  await page.locator('#pdf').click();
  assert.equal((await download).suggestedFilename(),'test.pdf');
  await page.waitForFunction(()=>document.querySelector('.newtic-operation-progress').dataset.state==='confirmed');
  assert.equal(counts.pdf,1);
  assert.equal(await panel.locator('.newtic-operation-symbol').textContent(),'🎉');
  await page.locator('#bad').click();await panel.getByText('PDF alınamadı').waitFor();
  assert.equal(await panel.getAttribute('data-state'),'review');
  assert.equal(await panel.locator('.newtic-operation-symbol').textContent(),'😕');
  await panel.getByRole('button',{name:'İşlem bildirimini kapat'}).click();assert.equal(await panel.isVisible(),false);
  await page.locator('form button').click();await page.waitForURL(origin+'/success');
  await panel.getByText('Sunucu yanıtı alındı').waitFor();
  assert.equal(await panel.getAttribute('data-state'),'acknowledged');assert.equal(counts.post,1);assert.ok(validPost);
  assert.equal(await panel.locator('.newtic-operation-symbol').textContent(),'🙂');
  for(const [target,expected] of [['/error','review'],['/unknown','unknown']]){
    await page.evaluate(()=>sessionStorage.setItem('newtic-admin-operation-pending',JSON.stringify({kind:'post',at:Date.now()})));
    await open(target);await panel.waitFor({state:'visible'});assert.equal(await panel.getAttribute('data-state'),expected);
    assert.equal(await panel.locator('.newtic-operation-symbol').textContent(),expected==='unknown'?'🧐':'😕');
  }
  await open();
  const duplicate=await page.evaluate(()=>{
    const form=document.querySelector('form');
    const submit=()=>{const e=new SubmitEvent('submit',{bubbles:true,cancelable:true});form.dispatchEvent(e);return e.defaultPrevented;};
    const first=submit(),second=submit();window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));const third=submit();
    return [first,second,third,document.querySelector('.newtic-operation-progress').dataset.state];
  });
  assert.deepEqual(duplicate,[false,true,true,'unknown']);
  assert.deepEqual(errors,[]);
  console.log('PASS: isolated Chromium fixture: mobile geometry, reduced motion, PDF validation/download, duplicate clicks/POST, form payload, acknowledgment, unknown and error states.');
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
