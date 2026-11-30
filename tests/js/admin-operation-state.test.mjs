import test from 'node:test';
import assert from 'node:assert/strict';
import {freshPending,isPdfResponse,ordinaryClick,postOutcome} from '../../resources/js/admin-operation-state.js';

test('success flash only acknowledges a request; errors and absent flash never confirm',()=>{
 assert.equal(postOutcome({success:true}),'acknowledged');
 assert.equal(postOutcome({success:true,failure:true}),'review');
 assert.equal(postOutcome({failure:true}),'review');
 assert.equal(postOutcome(),'unknown');
});
test('pending marker accepts only recent native POSTs',()=>{
 const now=200000;
 assert.equal(freshPending({kind:'post',at:now},now),true);
 assert.equal(freshPending({kind:'post',at:now-180000},now),true);
 for(const value of [null,{}, {kind:'pdf',at:now},{kind:'post',at:now+1},{kind:'post',at:now-180001},{kind:'post',at:'200000'}]) assert.ok(!freshPending(value,now));
});
test('PDF requires successful response, exact MIME and signature',()=>{
 assert.equal(isPdfResponse(true,'Application/PDF; charset=binary','%PDF-',42),true);
 for(const values of [[false,'application/pdf','%PDF-',42],[true,'text/html','%PDF-',42],[true,'application/pdfx','%PDF-',42],[true,'application/pdf','<html',42],[true,'application/pdf','%PDF-',4]]) assert.equal(isPdfResponse(...values),false);
});
test('modified and non-primary clicks retain native navigation',()=>{
 assert.equal(ordinaryClick({button:0}),true);
 for(const event of [{button:1},{button:0,defaultPrevented:true},{button:0,ctrlKey:true},{button:0,metaKey:true},{button:0,shiftKey:true},{button:0,altKey:true}]) assert.equal(ordinaryClick(event),false);
});
