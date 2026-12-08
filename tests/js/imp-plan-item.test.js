const test = require('node:test');
const assert = require('node:assert/strict');
const I = require('../../orkui/template/revised-frontend/script/imp/imp-plan-item.js');

// The scope's channels as Controller_ImpPlan::item hands them to the page.
const chans = [
  { ChannelId: 7, Name: 'Park Instagram', Platform: 'instagram', OpenUrl: 'https://www.instagram.com/wetlands', DefaultSize: 'ig_portrait' },
  { ChannelId: 8, Name: 'Park Discord', Platform: 'discord', OpenUrl: '', DefaultSize: 'landscape' }
];

// ---------------------------------------------------------------------------
// kitRows
// ---------------------------------------------------------------------------

test('kitRows: one row per channel, a channel override wins over the shared caption, one row when there are no channels', () => {
  const rows = I.kitRows({ caption: 'Shared', overrides: { 7: 'Just for Insta' }, channels: [{ id: 7, state: 'pending' }, { id: 8, state: 'posted' }] }, chans);
  assert.deepEqual(rows.map(r => r.caption), ['Just for Insta', 'Shared']);
  assert.equal(I.kitRows({ caption: 'x', overrides: {}, channels: [] }, chans).length, 1);
});

test('kitRows carries each channel name, open link and state from the channel list', () => {
  const rows = I.kitRows({ caption: 'Shared', overrides: {}, channels: [{ id: 7, state: 'pending' }, { id: 8, state: 'posted' }] }, chans);
  assert.deepEqual(rows.map(r => [r.channelId, r.name, r.openUrl, r.state]), [
    [7, 'Park Instagram', 'https://www.instagram.com/wetlands', 'pending'],
    [8, 'Park Discord', '', 'posted']
  ]);
});

test('kitRows reads an Item as ImpPlanItem::get shapes it, and a blank override falls back to the shared caption', () => {
  const item = {
    Caption: 'Come to park day',
    Status: 'ready',
    Channels: [
      { ChannelId: 7, Name: 'Park Instagram', Platform: 'instagram', OpenUrl: 'https://www.instagram.com/wetlands', DefaultSize: 'ig_portrait', CaptionOverride: '   ', State: 'pending' },
      { ChannelId: 9, Name: 'Old page', Platform: 'facebook_page', OpenUrl: '', DefaultSize: 'ig_portrait', CaptionOverride: 'FB words', State: 'skipped' }
    ]
  };
  const rows = I.kitRows(item, chans);
  assert.deepEqual(rows.map(r => [r.channelId, r.name, r.caption, r.state]), [
    [7, 'Park Instagram', 'Come to park day', 'pending'],
    [9, 'Old page', 'FB words', 'skipped']
  ]);
});

test('the one row of an item without channels is posted once the item is', () => {
  const one = I.kitRows({ Caption: 'x', Status: 'posted', Channels: [] }, chans);
  assert.equal(one.length, 1);
  assert.equal(one[0].channelId, 0);
  assert.equal(one[0].state, 'posted');
  assert.equal(I.kitRows({ Caption: 'x', Status: 'ready', Channels: [] }, chans)[0].state, 'pending');
});

// ---------------------------------------------------------------------------
// The image each row offers
// ---------------------------------------------------------------------------

test('kitImage: the usable image of the channel default size, else the first usable image, else null', () => {
  const assets = [
    { AssetId: 1, Kind: 'design', SizeKey: '', Blocked: false },
    { AssetId: 2, Kind: 'image', SizeKey: 'landscape', Blocked: true },
    { AssetId: 3, Kind: 'image', SizeKey: 'ig_square', Blocked: false },
    { AssetId: 4, Kind: 'image', SizeKey: 'ig_portrait', Blocked: false }
  ];
  assert.equal(I.kitImage(assets, 'ig_portrait').AssetId, 4);
  assert.equal(I.kitImage(assets, 'landscape').AssetId, 3);   // the landscape one is blocked
  assert.equal(I.kitImage(assets, '').AssetId, 3);
  assert.equal(I.kitImage([{ AssetId: 2, Kind: 'image', Blocked: true }], 'landscape'), null);
  assert.equal(I.kitImage([], 'x'), null);
});

test('usableImages counts images that are neither blocked nor gone', () => {
  assert.equal(I.usableImages([{ Kind: 'image' }, { Kind: 'image', Blocked: true }, { Kind: 'image', Gone: true }, { Kind: 'pdf' }]), 1);
  assert.equal(I.usableImages(null), 0);
});

// ---------------------------------------------------------------------------
// Post now and kit-first
// ---------------------------------------------------------------------------

test('Post now is offered for a social item with a usable image or image made elsewhere, whatever its status', () => {
  const img = [{ Kind: 'image', Blocked: false }];
  assert.equal(I.canPostNow({ Type: 'social', Status: 'draft', Assets: img }), true);
  assert.equal(I.canPostNow({ Type: 'social', Status: 'posted', Assets: img }), true);
  assert.equal(I.canPostNow({ Type: 'social', Status: 'draft', Assets: [], ImageElsewhere: true }), true);
  assert.equal(I.canPostNow({ Type: 'social', Status: 'draft', Assets: [] }), false);
  assert.equal(I.canPostNow({ Type: 'social', Status: 'draft', Assets: [{ Kind: 'image', Blocked: true }] }), false);
  assert.equal(I.canPostNow({ Type: 'print', Status: 'todo', Assets: img }), false);
  assert.equal(I.canPostNow(null), false);
});

test('the kit comes first for a Ready or Scheduled post, or when the URL asks for it', () => {
  assert.equal(I.kitFirst({ Type: 'social', Status: 'ready' }, false), true);
  assert.equal(I.kitFirst({ Type: 'social', Status: 'scheduled' }, false), true);
  assert.equal(I.kitFirst({ Type: 'social', Status: 'draft' }, false), false);
  assert.equal(I.kitFirst({ Type: 'social', Status: 'draft' }, true), true);
  assert.equal(I.kitFirst({ Type: 'print', Status: 'todo' }, true), false);
  assert.equal(I.kitFirst(null, true), false);
});

// ---------------------------------------------------------------------------
// URLs
// ---------------------------------------------------------------------------

test('replaceUrl appends the asset id with &, never ?', () => {
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5', 9), '/i.php?Route=Imp/studio/p1&plan=5&replace=9');
});

test('replaceUrl replaces an earlier replace and gives nothing without a studio link or an asset', () => {
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5&replace=3&size=story', 9), '/i.php?Route=Imp/studio/p1&plan=5&size=story&replace=9');
  assert.equal(I.replaceUrl('', 9), '');
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5', 0), '/i.php?Route=Imp/studio/p1&plan=5');
});

test('fileUrl builds the byte route, with &dl=1 for a download', () => {
  assert.equal(I.fileUrl('index.php?Route=', 12, 'thumb'), 'index.php?Route=ImpPlan/file/12.thumb');
  assert.equal(I.fileUrl('index.php?Route=', 12, 'full', true), 'index.php?Route=ImpPlan/file/12.full&dl=1');
  assert.equal(I.fileUrl('index.php?Route=', 0, 'full'), '');
});

test('fileName: a safe slug of the title and size, with the extension of its type', () => {
  assert.equal(I.fileName('Spring War: come fight!', 'ig_portrait', 'image/jpeg'), 'spring-war-come-fight-ig_portrait.jpg');
  assert.equal(I.fileName('', '', 'image/png'), 'post.png');
  assert.equal(I.fileName('Flyer', 'landscape', 'application/pdf'), 'flyer-landscape.pdf');
});

// ---------------------------------------------------------------------------
// Share image (must work from the first tap on an iPhone)
// ---------------------------------------------------------------------------

function fakeFile() { return { name: 'post.jpg', type: 'image/jpeg' }; }
const canNav = { share: () => Promise.resolve(), canShare: () => true };
const cannotNav = { share: () => Promise.resolve(), canShare: () => false };

test('shareState: pending reads preparing; fetched and shareable reads share; failed or not shareable reads download', () => {
  assert.equal(I.shareState({ pending: true, file: null }, canNav), 'preparing');
  assert.equal(I.shareState({ pending: false, file: fakeFile() }, canNav), 'share');
  assert.equal(I.shareState({ pending: false, failed: true, file: null }, canNav), 'download');
  assert.equal(I.shareState({ pending: false, file: fakeFile() }, cannotNav), 'download');
  assert.equal(I.shareState({ pending: false, file: fakeFile() }, {}), 'download');
  assert.equal(I.shareState({ pending: false, file: fakeFile() }, { share() {}, canShare() { throw new Error('nope'); } }), 'download');
  assert.equal(I.shareState({ pending: false, file: fakeFile() }, null), 'download');
});

test('kitShare calls nav.share exactly once with the row file before returning', () => {
  const file = fakeFile();
  const calls = [];
  const nav = { share: (data) => { calls.push(data); return 'the-promise'; } };
  const out = I.kitShare({ file }, nav);
  assert.equal(calls.length, 1);
  assert.deepEqual(calls[0], { files: [file] });
  assert.equal(calls[0].files[0], file);
  assert.equal(out, 'the-promise');
});

test('kitShare holds no await and no fetch: the tap goes straight to navigator.share', () => {
  const src = I.kitShare.toString();
  assert.equal(src.indexOf('await'), -1);
  assert.equal(src.indexOf('fetch('), -1);
  assert.equal(src.indexOf('.then('), -1);
});

// ---------------------------------------------------------------------------
// Unsaved work and caption counters
// ---------------------------------------------------------------------------

test('dirty compares the saved and current fields, whatever their key order', () => {
  const saved = { Title: 'A', Caption: 'x', ChannelIds: [7, 8], Details: { outlet: 'Gazette', contact: '' } };
  assert.equal(I.dirty(saved, { ChannelIds: [7, 8], Caption: 'x', Details: { contact: '', outlet: 'Gazette' }, Title: 'A' }), false);
  assert.equal(I.dirty(saved, { Title: 'A', Caption: 'x ', ChannelIds: [7, 8], Details: { outlet: 'Gazette', contact: '' } }), true);
  assert.equal(I.dirty(saved, { Title: 'A', Caption: 'x', ChannelIds: [8, 7], Details: { outlet: 'Gazette', contact: '' } }), true);
  assert.equal(I.dirty(null, saved), true);
  assert.equal(I.dirty(null, null), false);
});

test('counterText: count against the limit and the fold; just the count where there is no practical limit', () => {
  const caption = 'a'.repeat(143);
  assert.equal(I.counterText(caption, 'instagram'), 'Instagram 143 / 2,200 · first 125 show');
  assert.equal(I.counterText(caption, 'x'), 'X 143 / 280');
  assert.equal(I.counterText(caption, 'facebook_page'), 'Facebook page 143');
  assert.equal(I.counterText(caption, 'no_such_platform'), '');
});

test('counterPlatforms: the distinct platforms of the chosen channels, in the order given', () => {
  const all = chans.concat([{ ChannelId: 10, Name: 'Second Insta', Platform: 'instagram' }]);
  assert.deepEqual(I.counterPlatforms([10, 8, 7], all), ['instagram', 'discord']);
  assert.deepEqual(I.counterPlatforms([], all), []);
  assert.deepEqual(I.counterPlatforms([99], all), []);
});
