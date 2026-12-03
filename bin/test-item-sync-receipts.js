'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(__dirname+'/../htdocs/app.js','utf8');
const section=source.slice(source.indexOf('function reconcileConfirmedAdds('),source.indexOf("$('#btnOfflineSyncRetry')",source.indexOf('function reconcileConfirmedAdds(')));
let queue=[],mode='success',calls=[],reloads=0, sessionChange=false;
const c=vm.createContext({navigator:{onLine:true},hasAuthenticatedSession:true,currentUserId:7,authStateVersion:1,currentGroupId:4,offlineSyncRunning:false,offlineLoadFailed:false,currentLanguage:'he',readOfflineStore:()=>({queue:structuredClone(queue)}),writeOfflineStore:s=>{queue=s.queue;return true},removeOfflineEntry:id=>{queue=queue.filter(a=>a.id!==id)},apiCall:async(method,path,payload)=>{calls.push({method,path,payload});if(sessionChange){c.authStateVersion++;return {id:5}}if(method==='GET')return {confirmed:mode==='lost'||mode==='malformed',id:5};if(mode==='success')return {id:5};if(mode==='malformed')return '<html>';if(mode==='lost')throw {status:200};if(mode==='temporary')throw {status:503};throw {status:409}},isConnectionFailure:x=>x.status===0,apiErr:()=> 'server rejection',mainText:()=> 'network unavailable',updateOfflineStatus:()=>{},renderVisibleItems:()=>{},loadItems:()=>{reloads++},alert:()=>{},uiText:k=>k});
vm.runInContext(section,c);
const item=(id='abc',groupId=4)=>({id,groupId,state:'pending',type:'add',payload:{name:'milk',quantity:1}});
async function run(m){queue=[item()];mode=m;calls=[];await vm.runInContext('syncOfflineQueue()',c)}
(async()=>{
 await run('success');assert.equal(queue.length,0);assert.equal(calls.length,1);assert.equal(calls[0].payload.client_request_id,'abc');
 await run('lost');assert.equal(queue.length,0);assert.equal(calls.length,2);assert.match(calls[1].path,/client_request_id=abc/);
 await run('malformed');assert.equal(queue.length,0);assert.equal(calls.length,2);
 await run('temporary');assert.equal(queue[0].state,'pending');assert.ok(queue[0].retryAt>Date.now());assert.match(queue[0].error,/503/);assert.equal(c.offlineLoadFailed,false);const n=calls.length;await vm.runInContext('syncOfflineQueue()',c);assert.equal(calls.length,n);
 await run('duplicate');assert.equal(queue[0].state,'failed');assert.match(queue[0].error,/409/);assert.doesNotMatch(queue[0].error,/network/);
 queue=[{...item('abc'),state:'failed'},item('xyz'),item('abc',8)];vm.runInContext("reconcileConfirmedAdds(4,[{client_request_id:'abc'}])",c);assert.deepEqual(queue.map(x=>[x.id,x.groupId]),[['xyz',4],['abc',8]]);
 queue=[item()];sessionChange=true;await vm.runInContext('syncOfflineQueue()',c);assert.equal(queue.length,1);assert.equal(c.offlineSyncRunning,false);
 console.log('PASS confirmed add, lost/malformed response, temporary retry, actual 409, group-scoped reconciliation and session isolation');
})().catch(e=>{console.error(e);process.exit(1)});
