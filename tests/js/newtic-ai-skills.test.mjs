import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync, readdirSync} from 'node:fs';
import {initialState,transition} from '../../docs/ai-skills/prototype/motion-state.mjs';
const root=new URL('../../',import.meta.url);
const read=path=>readFileSync(new URL(path,root),'utf8');
test('eight repo skills are discoverable, named and documented',()=>{
 const path='.agents/skills/';
 const names=readdirSync(new URL(path,root),{withFileTypes:true}).filter(x=>x.isDirectory()).map(x=>x.name).sort();
 assert.deepEqual(names,['newtic-animations','newtic-brand-mascot','newtic-hostinger-deploy','newtic-laravel-testing','newtic-mobile-ux','newtic-performance','newtic-quality-control','newtic-ui-design']);
 for(const name of names){const content=read(path+name+'/SKILL.md');assert.ok(content.startsWith('---\nname: '+name+'\ndescription: '));assert.ok(content.includes('\n---\n'));assert.ok(read(path+'README.md').includes(name+'/SKILL.md'));}
 assert.ok(read('AGENTS.md').includes('.agents/skills/README.md'));
 assert.ok(read(path+'LICENSE-MengTo.txt').includes('Copyright (c) 2026 Meng To'));
 for(const pattern of ['/.agents export-ignore','/DESIGN.md export-ignore','/AGENTS.md export-ignore'])assert.ok(read('.gitattributes').includes(pattern));
});
test('pending blocks duplicate start and stale result',()=>{
 const pending=transition(initialState,{type:'start'});assert.equal(pending.status,'pending');assert.equal(pending.attempt,1);
 assert.equal(transition(pending,{type:'start'}),pending);
 assert.equal(transition(pending,{type:'confirmed',attempt:0,verified:true}),pending);
 assert.equal(transition(pending,{type:'confirmed',attempt:1,verified:true}).status,'confirmed');
});
test('unverified result remains unknown and cannot resubmit',()=>{
 const pending=transition(initialState,{type:'start'});
 for(const type of ['timeout','network-error','unverified','confirmed','rejected']){
   const unknown=transition(pending,{type,attempt:1});assert.equal(unknown.status,'unknown');
   assert.equal(transition(unknown,{type:'start'}),unknown);
   assert.equal(transition(unknown,{type:'status-result',attempt:1,outcome:'confirmed'}),unknown);
   assert.equal(transition(unknown,{type:'status-result',attempt:1,verified:true,outcome:'confirmed'}).status,'confirmed');
   const absent=transition(unknown,{type:'status-result',attempt:1,verified:true,outcome:'not-created'});
   assert.equal(absent.status,'failed');assert.equal(transition(absent,{type:'start'}).attempt,2);
 }
});
test('definitive rejection allows a fresh attempt, confirmed does not',()=>{
 const pending=transition(initialState,{type:'start'});
 const failed=transition(pending,{type:'rejected',attempt:1,definitive:true});
 assert.equal(failed.status,'failed');assert.equal(transition(failed,{type:'start'}).attempt,2);
 const confirmed=transition(pending,{type:'confirmed',attempt:1,verified:true});
 assert.equal(transition(confirmed,{type:'start'}),confirmed);
});
