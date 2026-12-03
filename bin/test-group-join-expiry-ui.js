'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '..', 'htdocs');
const app = fs.readFileSync(path.join(root, 'app.js'), 'utf8');
const html = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const sw = fs.readFileSync(path.join(root, 'sw.js'), 'utf8');
const block = app.slice(app.indexOf('let joinExpiryNotices = []'), app.indexOf('const shareLinkCache = new Map()'));
const requests = [];
const elements = [];
const container = { children: [], hidden: true, empty(){ this.children=[]; return this; }, addClass(){this.hidden=true;return this;}, toggleClass(cls, value){this.hidden=value;return this;}, append(...x){this.children.push(...x);return this;} };
function $(selector) {
    if(selector === '#joinExpiryNotices') return container;
    const element = {selector, children:[], value:'', text(v){this.value=v;return this;}, on(event,cb){this.click=cb;return this;}, prop(){return this;}, append(...x){this.children.push(...x);return this;}};
    elements.push(element); return element;
}
function apiCall(method, endpoint, data) {
    const r = {method,endpoint,data, done(cb){this.onDone=cb;return this;}, fail(cb){this.onFail=cb;return this;}, always(cb){this.onAlways=cb;return this;}, resolve(v){this.onDone?.(v);this.onAlways?.();}};
    requests.push(r); return r;
}
const context=vm.createContext({ $, apiCall, alert(){}, currentLanguage:'he', hasAuthenticatedSession:true,currentUserId:1,authStateVersion:0,navigator:{onLine:true},document:{hidden:false} });
vm.runInContext(block,context);
const run = s => vm.runInContext(s,context);
run('loadJoinExpiryNotices(); loadJoinExpiryNotices()');
assert.equal(requests.length,1);
assert.equal(requests[0].endpoint,'/profile/join-expiry-notices');
requests[0].resolve({notices:[{id:'1',group_name:'<script>test</script>'}]});
assert.equal(container.hidden,false);
assert.match(container.children[0].children[0].value, /<script>test<\/script>/); // inserted via .text(), not HTML
assert.match(container.children[0].children[0].value, /4 ימים/);
container.children[0].children[1].click();
assert.equal(requests[1].method,'POST');
assert.equal(requests[1].data.notice_id,'1');
requests[1].resolve({acknowledged:true});
assert.equal(container.hidden,true);
assert.equal(requests[2].method,'GET');
run('authStateVersion++; hasAuthenticatedSession=false; resetJoinExpiryNotices()');
requests[2].resolve({notices:[{id:'2',group_name:'private'}]});
assert.equal(container.hidden,true);
run('loadJoinExpiryNotices()');
assert.equal(requests.length,3);
assert.ok(html.includes('id="joinExpiryNotices"'));
assert.ok(html.includes('app.js?v=20261203-ai-cost-sync-5') && sw.includes('app.js?v=20261203-ai-cost-sync-5'));
assert.ok(app.includes("$('#btnStartRecipeImport').on('click', () => startPendingRecipeImport());"));
console.log('PASS: notice loading, safe rendering, acknowledgement, logout protection, cache version, previous group import fix');
