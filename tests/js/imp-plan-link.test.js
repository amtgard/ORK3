const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const FILE = path.join(__dirname, '../../orkui/template/revised-frontend/script/imp/imp-plan-link.js');
const source = fs.readFileSync(FILE, 'utf8');
const factory = require(FILE);

const HANDOFF = {
  ItemId: 51, Title: 'Thursday Instagram blast', DateLabel: 'Thu, Dec 10', ChannelsLabel: 'Instagram, Facebook',
  Kind: 'image', Sizes: [{Key: 'ig_portrait', Channels: ['Instagram']}, {Key: 'landscape', Channels: ['Facebook']}],
  Format: '', EventId: 0, EventDetailId: 0, ReplaceAssetId: 0, Remaining: 4,
  BackUrl: '/i.php?Route=ImpPlan/item/p1&id=51'
};

let api;
function fakeApi(reply) {
  const calls = [];
  const answer = (route) => Promise.resolve(Object.assign({status: 0}, (reply && reply(route)) || {}));
  return {
    calls,
    post(route, fields) { calls.push({how: 'post', route, fields}); return answer(route); },
    upload(route, fd) {
      const fields = {};
      let file = null;
      for (const [k, v] of fd.entries()) {
        if (k === 'file') file = v; else fields[k] = v;
      }
      calls.push({how: 'upload', route, fields, file});
      return answer(route);
    }
  };
}
function make(config, reply) {
  api = fakeApi(reply);
  return factory({config, api});
}
const jpeg = new Blob([new Uint8Array([0xff, 0xd8, 0xff, 0xe0])], {type: 'image/jpeg'});
const pdf = new Blob(['%PDF-1.4\n'], {type: 'application/pdf'});

// A tiny DOM, enough for done().
function fakeEl() {
  const doc = {
    createElement(tag) { return mk(tag); },
    createTextNode(t) { return {nodeType: 3, textContent: String(t)}; }
  };
  function mk(tag) {
    const el = {
      tagName: String(tag).toUpperCase(), ownerDocument: doc, children: [], attrs: {}, hidden: true, className: '',
      appendChild(c) { this.children.push(c); return c; },
      setAttribute(k, v) { this.attrs[k] = String(v); },
      set textContent(v) { this.children = v === '' ? [] : [{nodeType: 3, textContent: String(v)}]; this._t = String(v); },
      get textContent() { return this.children.map((c) => c.textContent).join(''); },
      set innerHTML(v) { throw new Error('innerHTML must not be used'); }
    };
    return el;
  }
  return mk('div');
}

test('inactive without a plan context', () => {
  assert.equal(make({plan: null}).active(), false);
  assert.deepEqual(make({plan: null}).sizesNeeded(), []);
  assert.equal(make({plan: null}).backUrl(), '');
  assert.equal(make({plan: null}).ctx, null);
  assert.equal(make({}).active(), false);
  assert.equal(make(undefined).active(), false);
});

test('active with a handoff; ctx is the handoff object', () => {
  const L = make({plan: HANDOFF});
  assert.equal(L.active(), true);
  assert.equal(L.ctx, HANDOFF);
  assert.equal(L.backUrl(), HANDOFF.BackUrl);
});

test('sizesNeeded lists the handoff sizes in order', () => {
  assert.deepEqual(make({plan: HANDOFF}).sizesNeeded(), ['ig_portrait', 'landscape']);
  assert.deepEqual(make({plan: {...HANDOFF, Sizes: []}}).sizesNeeded(), []);
});

test('attach posts to the full route with the item id, and the replace id only once', async () => {
  const L = make({plan: {...HANDOFF, ReplaceAssetId: 9}}, () => ({asset_id: 70, count: 1, caption_added: true, ready_ok: false}));
  const r = await L.attach({blob: jpeg, kind: 'image', origin: 'studio', sizeKey: 'ig_portrait', altText: 'a', photoIds: [3], filename: 'a.jpg'});
  await L.attach({blob: jpeg, kind: 'image', origin: 'studio', sizeKey: 'landscape', altText: 'a', photoIds: [3], filename: 'b.jpg'});
  assert.equal(api.calls[0].how, 'upload');
  assert.equal(api.calls[0].route, 'ImpPlanAjax/attach');
  assert.equal(api.calls[0].fields.item_id, String(HANDOFF.ItemId));
  assert.equal(api.calls[0].fields.origin, 'studio');
  assert.equal(api.calls[0].fields.kind, 'image');
  assert.equal(api.calls[0].fields.size_key, 'ig_portrait');
  assert.equal(api.calls[0].fields.alt_text, 'a');
  assert.equal(api.calls[0].fields.photo_ids, '[3]');
  assert.equal(api.calls[0].fields.replace_asset_id, '9');
  assert.equal(api.calls[1].fields.replace_asset_id, '0');
  assert.equal(api.calls[0].file.name, 'a.jpg');
  assert.equal(api.calls[0].file.size, jpeg.size);
  assert.equal(r.asset_id, 70);
  assert.equal(r.ready_ok, false);
});

test('a failed first attach keeps the replace id for the retry', async () => {
  let fail = true;
  api = fakeApi();
  const realUpload = api.upload;
  api.upload = function (route, fd) {
    const p = realUpload.call(this, route, fd);
    if (fail) { fail = false; return p.then(() => { throw new Error('nope'); }); }
    return p;
  };
  const L = factory({config: {plan: {...HANDOFF, ReplaceAssetId: 9}}, api});
  await assert.rejects(L.attach({blob: jpeg, kind: 'image', sizeKey: 'ig_portrait', photoIds: []}), /nope/);
  await L.attach({blob: jpeg, kind: 'image', sizeKey: 'ig_portrait', photoIds: []});
  assert.equal(api.calls[0].fields.replace_asset_id, '9');
  assert.equal(api.calls[1].fields.replace_asset_id, '9');
});

test('an image attach defaults to the studio origin and a .jpg filename', async () => {
  const L = make({plan: HANDOFF});
  await L.attach({blob: jpeg, kind: 'image', sizeKey: 'landscape', altText: '', photoIds: [4, 5]});
  assert.equal(api.calls[0].fields.origin, 'studio');
  assert.match(api.calls[0].file.name, /\.jpg$/);
  assert.equal(api.calls[0].fields.design_id, undefined);
});

test('a PDF over 5 MB is refused before any request', async () => {
  await assert.rejects(make({plan: HANDOFF}).attach({blob: {size: 5242881}, kind: 'pdf'}), /over 5 MB/);
  assert.equal(api.calls.length, 0);
  await assert.rejects(make({plan: HANDOFF}).attach({blob: {size: 5242881}, kind: 'pdf'}), /That PDF is over 5 MB\. Attach the design instead\./);
});

test('nothing is sent without a plan context or a file', async () => {
  await assert.rejects(make({plan: null}).attach({blob: jpeg, kind: 'image'}));
  assert.equal(api.calls.length, 0);
  await assert.rejects(make({plan: HANDOFF}).attach({kind: 'image'}));
  assert.equal(api.calls.length, 0);
  await assert.rejects(make({plan: HANDOFF}).attach({blob: jpeg, kind: 'gif'}));
  assert.equal(api.calls.length, 0);
  await assert.rejects(make({plan: null}).attachDesign({designId: 1, rev: 1}));
  await assert.rejects(make({plan: null}).attachKit({kitItemId: 1}));
  assert.equal(api.calls.length, 0);
});

test('attachKit and attachDesign use their own routes', async () => {
  let L = make({plan: HANDOFF}, () => ({kit: [{Id: 8, Label: 'Press letter'}]}));
  const k = await L.attachKit({kitItemId: 8, label: 'Press letter'});
  assert.equal(api.calls[0].how, 'post');
  assert.equal(api.calls[0].route, 'ImpPlanAjax/attachkit');
  assert.deepEqual(api.calls[0].fields, {item_id: 51, kit_item_id: 8, label: 'Press letter'});
  assert.deepEqual(k.kit, [{Id: 8, Label: 'Press letter'}]);

  L = make({plan: {...HANDOFF, Kind: 'print'}}, () => ({asset_id: 12, ready_ok: true}));
  const d = await L.attachDesign({designId: 44, rev: 3, label: 'Flyer', photoIds: [3, 7], formatKey: 'letter'});
  assert.equal(api.calls[0].how, 'post');
  assert.equal(api.calls[0].route, 'ImpPlanAjax/attachdesign');
  assert.deepEqual(api.calls[0].fields, {item_id: 51, design_id: 44, design_rev: 3, label: 'Flyer', photo_ids: [3, 7], format_key: 'letter'});
  assert.equal(d.asset_id, 12);
  assert.equal(d.ready_ok, true);
});

test('attachDesign and attachKit refuse locally without their ids', async () => {
  await assert.rejects(make({plan: HANDOFF}).attachDesign({label: 'x', photoIds: []}), /Save the design first/);
  await assert.rejects(make({plan: HANDOFF}).attachDesign({designId: 4, rev: 0}), /Save the design first/);
  await assert.rejects(make({plan: HANDOFF}).attachKit({label: 'x'}));
  assert.equal(api.calls.length, 0);
});

test('a print attach sends the design id and rev, and is refused locally without them', async () => {
  await make({plan: HANDOFF}).attach({blob: pdf, kind: 'pdf', origin: 'print', designId: 44, rev: 3, photoIds: [], filename: 'f.pdf'});
  assert.deepEqual([api.calls[0].fields.origin, api.calls[0].fields.design_id, api.calls[0].fields.design_rev], ['print', '44', '3']);
  assert.equal(api.calls[0].fields.kind, 'pdf');
  assert.equal(api.calls[0].file.name, 'f.pdf');
  await assert.rejects(make({plan: HANDOFF}).attach({blob: pdf, kind: 'pdf', origin: 'print', photoIds: []}), /Save the design first/);
  assert.equal(api.calls.length, 0);
});

test('a PDF of exactly 5 MB is sent', async () => {
  const L = make({plan: HANDOFF});
  await L.attach({blob: new Blob([new Uint8Array(5242880)], {type: 'application/pdf'}), kind: 'pdf', origin: 'print', designId: 1, rev: 1, photoIds: []});
  assert.equal(api.calls.length, 1);
});

test('the Back to the plan link opens the post-now kit only when the item is ready to post', () => {
  const L = make({plan: {...HANDOFF, BackUrl: '/i.php?Route=ImpPlan/item/p1&id=5'}});
  assert.equal(L.backLink(true), '/i.php?Route=ImpPlan/item/p1&id=5&kit=1');
  assert.equal(L.backLink(false), '/i.php?Route=ImpPlan/item/p1&id=5');
  assert.equal(make({plan: null}).backLink(true), '');
});

test('done fills the element with the title and the back link, text only', () => {
  const L = make({plan: {...HANDOFF, Title: '<b>Blast</b>'}});
  const el = fakeEl();
  L.done(el, 1, true);
  assert.equal(el.hidden, false);
  assert.match(el.textContent, /^Attached to <b>Blast<\/b>/);
  const a = el.children.find((c) => c.tagName === 'A');
  assert.ok(a);
  assert.equal(a.attrs.href, HANDOFF.BackUrl + '&kit=1');
  assert.equal(a.textContent, 'Back to the plan');

  const el2 = fakeEl();
  L.done(el2, 2, false);
  assert.match(el2.textContent, /2 files/);
  assert.match(el2.textContent, /<b>Blast<\/b>/);
  assert.equal(el2.children.find((c) => c.tagName === 'A').attrs.href, HANDOFF.BackUrl);

  // A second call replaces, never appends.
  L.done(el2, 1, false);
  assert.equal(el2.children.filter((c) => c.tagName === 'A').length, 1);
  assert.doesNotThrow(() => L.done(null, 1, true));
});

test('done goes back by itself only when the post is ready, and only while its link is still there', () => {
  const run = (readyOk, present) => {
    const waits = [];
    let clicks = 0;
    globalThis.window = { setTimeout: (fn, ms) => waits.push([fn, ms]) };
    try {
      const el = fakeEl();
      make({plan: HANDOFF}).done(el, 1, readyOk);
      const a = el.children.find((c) => c.tagName === 'A');
      a.click = () => { clicks += 1; };
      el.ownerDocument.body = { contains: () => present };
      waits.forEach((w) => w[0]());
    } finally { delete globalThis.window; }
    return [waits.length, clicks];
  };
  assert.deepEqual(run(true, true), [1, 1]);
  assert.deepEqual(run(true, false), [1, 0]);
  assert.deepEqual(run(false, true), [0, 0]);
});

test('the module never subscribes to the export event', () => {
  assert.ok(!/\.on\(\s*['"]export['"]/.test(source));
  assert.ok(!/addEventListener\(\s*['"]export['"]/.test(source));
  assert.ok(!/innerHTML/.test(source));
});
