// Real Blade HTTP-response fixtures from a blank, synthetic Laravel test database.
import assert from 'node:assert/strict';
import {readFile,mkdir,stat} from 'node:fs/promises';
import {resolve,extname,sep} from 'node:path';
import {chromium} from 'playwright';
const root=resolve('public'),fixtures=resolve('storage/app/admin-foundation-fixtures'),output=resolve('admin-foundation-audit');
await mkdir(output,{recursive:true});
const types={'.css':'text/css','.js':'text/javascript','.webp':'image/webp','.png':'image/png','.svg':'image/svg+xml','.woff2':'font/woff2','.json':'application/json','.webmanifest':'application/manifest+json'};
const browser=await chromium.launch({headless:true});
const context=await browser.newContext({reducedMotion:'reduce',viewport:{width:1440,height:960},serviceWorkers:'block'});
await context.route('**/*',async route=>{
 const req=route.request(),url=new URL(req.url());
 if(req.method()!=='GET'||!['localhost','127.0.0.1'].includes(url.hostname))return route.abort();
 if(/^\/fixture\/(dashboard|orders|invoices|products|order-detail|live-order-detail|product-editor|category-tree|analytics|blog-editor|brand-settings|shipping-settings|announcements|footer-editor|footer-store)$/.test(url.pathname)){
   const body=await readFile(resolve(fixtures,url.pathname.split('/').pop()+'.html'));
   return route.fulfill({contentType:'text/html; charset=utf-8',body});
 }
 const path=resolve(root,'.'+url.pathname);
 if(!path.startsWith(root+sep)||!/^\/(build|assets|storage)\//.test(url.pathname))return route.fulfill({status:404,body:''});
 try{if(!(await stat(path)).isFile())throw Error('not file');return route.fulfill({contentType:types[extname(path)]||'application/octet-stream',body:await readFile(path)});}catch{return route.fulfill({status:404,body:''});}
});
const page=await context.newPage();
const report=[];
try{
 for(const name of ['dashboard','orders','invoices','products','order-detail','live-order-detail','product-editor','category-tree','analytics','blog-editor','brand-settings','shipping-settings','announcements','footer-editor']){
   await page.goto('http://localhost/fixture/'+name);
   await page.locator('[data-newtic-admin-shell]').waitFor();
   await page.waitForFunction(()=>getComputedStyle(document.body).getPropertyValue('--nt-primary').trim()==='#166c50');
   for(const width of [320,360,390,768,1024,1440]){
     await page.setViewportSize({width,height:width<901?820:960});
     await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
     const result=await page.evaluate(()=>{
       const visible=el=>!!el&&el.getClientRects().length>0&&getComputedStyle(el).display!=='none';
       const nav=document.querySelector('.admin-mobile-nav');
       const primary=document.querySelector('[data-admin-primary-nav]');
       const header=document.querySelector('.admin-topbar');
       const search=document.querySelector('.admin-global-search');
       const rect=search.getBoundingClientRect();
       const workspace=document.querySelector('.admin-workspace').getBoundingClientRect();
       return {bodyWidth:document.documentElement.scrollWidth,viewport:innerWidth,workspaceRight:workspace.right,headerRight:header.getBoundingClientRect().right,searchLeft:rect.left,searchRight:rect.right,navVisible:visible(nav),navHeight:nav.getBoundingClientRect().height,primaryLinks:primary.querySelectorAll('a').length,desktopContext:visible(document.querySelector('.newtic-desktop-context')),background:getComputedStyle(document.body).backgroundColor,activeColor:getComputedStyle(document.querySelector('.admin-side-link.is-active')).backgroundColor};
     });
     assert.ok(result.workspaceRight<=width+1&&result.headerRight<=width+1,`${name} ${width} shell overflow: ${JSON.stringify(result)}`);
     assert.ok(result.searchLeft>=-1&&result.searchRight<=width+1,`${name} ${width} search overflow`);
     assert.equal(result.primaryLinks,4);
     assert.equal(result.navVisible,width<=900);
     assert.equal(result.desktopContext,width>900);
     if(width<=900)assert.ok(Math.abs(result.navHeight-77)<=1,`${name} ${width} nav height changed: ${result.navHeight}`);
     assert.ok(result.bodyWidth<=width+1,`${name} ${width} page overflow: ${JSON.stringify(await page.evaluate(()=>[...document.querySelectorAll('body *')].filter(el=>el.getClientRects().length&&el.getBoundingClientRect().right>innerWidth+1).slice(0,12).map(el=>({tag:el.tagName,class:el.className,right:el.getBoundingClientRect().right}))))}`);
     if(name.endsWith('order-detail')){
       await page.locator('.newtic-fulfillment-actions a[href="#order-shipping"]').click();
       assert.equal(await page.locator('#order-shipping details[data-workspace-panel]').getAttribute('open'),'');
       await page.locator('.newtic-fulfillment-actions a[href="#order-invoice"]').click();
       assert.equal(await page.locator('#order-invoice details[data-workspace-panel]').getAttribute('open'),'');
       assert.equal(await page.evaluate(()=>document.activeElement.id),'order-invoice');
       assert.ok(await page.locator('[data-inline-invoice]').isVisible());
       assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),`${name} ${width} expanded panel overflow`);
       if(width<=900){
          const g=await page.evaluate(()=>({bottom:document.querySelector('.newtic-order-quickbar').getBoundingClientRect().bottom,top:document.querySelector('.admin-mobile-nav').getBoundingClientRect().top}));
          assert.ok(Math.abs(g.bottom-g.top)<=1,`quickbar overlap ${name} ${width}`);
       }
       if([390,1440].includes(width))await page.screenshot({path:resolve(output,name+'-open-'+width+'.png'),fullPage:true});
       await page.locator('#order-invoice details[data-workspace-panel]>summary').click();
       await page.locator('#order-shipping details[data-workspace-panel]>summary').click();
     }
     if(name==='product-editor'){
       const form=page.locator('#admin-product-editor');
       assert.ok(await form.locator('[name="regular_price"]').isVisible());
       const seo=form.locator('details[data-editor-disclosure]').filter({has:page.locator('[name="weight_kg"]')});
       assert.equal(await seo.getAttribute('open'),null);
       const before=await form.evaluate(el=>new FormData(el).get('seo_title'));
       await seo.locator('summary').click();
       assert.ok(await form.locator('[name="seo_title"]').isVisible());
       await form.locator('[name="weight_kg"]').fill('-1');
       await seo.locator('summary').click();
       await form.evaluate(el=>el.checkValidity());
       assert.equal(await seo.getAttribute('open'),'');
       assert.equal(await form.evaluate(el=>new FormData(el).get('seo_title')),before);
       await form.locator('[name="weight_kg"]').fill('');
       await seo.locator('summary').click();
       assert.ok(await page.evaluate(()=>document.querySelector('[data-editor-external-submit]').form.id==='admin-product-editor'));
     }
     if(name==='category-tree'){
       await page.locator('#category-tree-query').fill('Örnek Kategori');
       assert.equal(await page.locator('[data-category-tree-item]:visible').count(),1);
       await page.locator('#category-tree-query').fill('eşleşmeyen');
       assert.ok(await page.locator('[data-category-no-match]').isVisible());
       await page.locator('#category-tree-query').fill('');
     }
     if(name==='analytics')assert.ok((await page.locator('.analytics-summary .analytics-kpi').first().textContent()).includes('Doğrulanmış ciro'));
     if(name==='footer-editor'){
       const groups=page.locator('[data-footer-groups]');
       const before=await groups.locator('[data-footer-group]').count();
       await page.locator('[data-footer-add-group]').click();
       const group=groups.locator('[data-footer-group]').last();
       await group.locator('[data-group-field="title"]').fill('Yeni grup');
       await group.locator('[data-footer-add-link]').click();
       await group.locator('[data-footer-add-link]').click();
       const links=group.locator('[data-footer-link]');
       await links.first().locator('[data-link-field="target"]').selectOption('url');
       await links.first().locator('[data-link-field="url"]').fill('/sayfa/ornek');
       await links.first().locator('[data-footer-move="1"]').click();
       assert.equal(await links.last().locator('[data-link-field="url"]').inputValue(),'/sayfa/ornek');
       assert.equal(await links.last().locator('[data-link-field="target"]').getAttribute('name'),'groups['+before+'][links][1][target]');
       assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'footer editor expanded overflow');
       await links.last().locator('[data-footer-remove-link]').click();
       page.once('dialog',dialog=>dialog.accept());
       await group.locator('[data-footer-remove-group]').click();
       assert.equal(await groups.locator('[data-footer-group]').count(),before);
       for(const title of ['Visa','Mastercard','TROY']){
         const logo=page.locator('.footer-editor-mark img[alt="'+title+'"]');
         await logo.scrollIntoViewIfNeeded();
         await logo.evaluate(img=>img.decode());
         assert.ok(await logo.evaluate(img=>img.complete&&img.naturalWidth>0));
       }
     }
     report.push({name,width,...result});
     if([390,1440].includes(width))await page.screenshot({path:resolve(output,name+'-'+width+'.png'),fullPage:true});
   }
 }
 await page.goto('http://localhost/fixture/footer-store');
 for(const width of [320,360,390,768,1024,1440]){
   await page.setViewportSize({width,height:900});
   await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
   const footer=page.locator('#store-footer');
   await footer.scrollIntoViewIfNeeded();
   assert.ok(await footer.getByText('Özel bağlantılar',{exact:true}).isVisible());
   assert.ok(await footer.locator('a[href$="/sayfa/ornek"]').isVisible());
   for(const title of ['Visa','Mastercard','TROY']){
     const logo=footer.locator('img[alt="'+title+'"]');
     await logo.scrollIntoViewIfNeeded();
     await logo.evaluate(img=>img.decode());
     await logo.waitFor({state:'visible',timeout:5000});
     const dimensions=await logo.evaluate(img=>({width:img.getBoundingClientRect().width,height:img.getBoundingClientRect().height,naturalWidth:img.naturalWidth}));
     assert.ok(dimensions.width>=60&&dimensions.height>=24&&dimensions.naturalWidth>0,`${title} ${width}px: ${JSON.stringify(dimensions)}`);
   }
   assert.equal(await footer.getByText('Bu internet sitesindeki ödeme hizmetleri PAYTR',{exact:false}).count(),0);
   assert.ok(await footer.locator('[data-open-cookie-preferences]').isVisible());
   assert.ok(await footer.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'store footer overflow at '+width);
 }
 await page.setViewportSize({width:1440,height:960});
 await page.goto('http://localhost/fixture/dashboard');
 await page.keyboard.press('Tab');
 assert.equal(await page.evaluate(()=>document.activeElement.classList.contains('newtic-skip-link')),true);
 await page.keyboard.press('Enter');
 assert.equal(await page.evaluate(()=>document.activeElement.id),'admin-content');
 await page.setViewportSize({width:390,height:820});
 await page.locator('[data-admin-more-open]').click();
 await page.locator('[data-admin-more-dialog][open]').waitFor();
 const group=page.locator('[data-admin-more-dialog] .newtic-mobile-more-group').first();
 assert.equal(await group.getAttribute('open'),'');
 assert.ok(await group.getByText('Fatura Yönetimi',{exact:true}).isVisible());
 assert.ok(await group.getByText('Kargo Operasyonları',{exact:true}).isVisible());
 await page.keyboard.press('Escape');
 await page.locator('[data-admin-more-dialog]').waitFor({state:'hidden'});
 console.log(JSON.stringify(report,null,2));
 console.log('PASS: real rendered Blade shell, responsive search and navigation, keyboard skip link and mobile More.');
}finally{await browser.close();}
