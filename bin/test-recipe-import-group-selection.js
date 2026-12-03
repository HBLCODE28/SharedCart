'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../htdocs/app.js'), 'utf8');
const start = source.match(/^function startPendingRecipeImport\([^\n]*\) \{[\s\S]*?^\}/m);
const binding = source.match(/^\$\('#btnStartRecipeImport'\)\.on\('click', [^\n]+\);/m);
assert.ok(start && binding, 'Import function and click handler must exist');
let click, selected, share, requests;
const chain = { prop() { return this; }, text() { return this; }, addClass() { return this; }, removeClass() { return this; }, val() { return selected; }, on(type, handler) { assert.equal(type, 'click'); click = handler; return this; } };
const ajax = { done() { return this; }, fail() { return this; }, always() { return this; } };
const context = vm.createContext({ $: () => chain, pendingRecipeShareId: () => share, showRecipeImportProgress() {}, apiCall(method, url, data) { requests.push(JSON.parse(JSON.stringify({ method, url, data }))); return ajax; } });
vm.runInContext(start[0] + '\n' + binding[0], context);
function check(label, choice, pending, invoke, expected) {
  selected = choice; share = pending; requests = [];
  invoke();
  assert.deepEqual(requests, expected == null ? [] : [{ method: 'POST', url: '/recipe-imports', data: { group_id: expected, share_id: pending } }]);
  console.log('PASS: ' + label);
}
const event = { type: 'click', preventDefault() {} };
check('multiple groups: click uses first selected group', '12', 'share-test', () => click(event), 12);
check('multiple groups: click uses changed group', '34', 'share-test', () => click(event), 34);
check('single group: explicit ID takes precedence', '34', 'share-test', () => vm.runInContext('startPendingRecipeImport(12)', context), 12);
check('no selected group: no request', '', 'share-test', () => click(event), null);
check('no pending share: no request', '34', '', () => click(event), null);
