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

test('replaceUrl opens the studio on the replaced asset\'s own size, not the item\'s first size', () => {
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5&size=ig_square', 9, 'story'), '/i.php?Route=Imp/studio/p1&plan=5&size=story&replace=9');
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5&size=ig_square&replace=3&event=4', 9, 'landscape'), '/i.php?Route=Imp/studio/p1&plan=5&event=4&size=landscape&replace=9');
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5', 9, 'ig_portrait'), '/i.php?Route=Imp/studio/p1&plan=5&size=ig_portrait&replace=9');
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5&size=ig_square', 9, null), '/i.php?Route=Imp/studio/p1&plan=5&size=ig_square&replace=9');
  assert.equal(I.replaceUrl('/i.php?Route=Imp/studio/p1&plan=5&size=ig_square', 0, 'story'), '/i.php?Route=Imp/studio/p1&plan=5&size=ig_square');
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
  assert.equal(I.counterText(caption, 'instagram'), 'Instagram: 143 of 2,200 characters (people see the first 125, then “more”)');
  assert.equal(I.counterText(caption, 'x'), 'X: 143 of 280 characters');
  assert.equal(I.counterText(caption, 'facebook_page'), 'Facebook page: 143 characters');
  assert.equal(I.counterText(caption, 'no_such_platform'), '');
});

test('counterPlatforms: the distinct platforms of the chosen channels, in the order given', () => {
  const all = chans.concat([{ ChannelId: 10, Name: 'Second Insta', Platform: 'instagram' }]);
  assert.deepEqual(I.counterPlatforms([10, 8, 7], all), ['instagram', 'discord']);
  assert.deepEqual(I.counterPlatforms([], all), []);
  assert.deepEqual(I.counterPlatforms([99], all), []);
});

// ===========================================================================
// Second wave (Task 85): per-channel captions, brand words, an image made
// elsewhere, repeats and history
// ===========================================================================

// ---------------------------------------------------------------------------
// Per-channel captions (PL-S10)
// ---------------------------------------------------------------------------

test('captionPlan: a channel with its own caption counts on its own; the rest count on the shared caption', () => {
  const all = chans.concat([{ ChannelId: 10, Name: 'Second Insta', Platform: 'instagram' }]);
  const plan = I.captionPlan('Shared words', [7, 8, 10], { 7: 'Just for Insta', 8: '   ' }, all);
  assert.deepEqual(plan.shared, ['discord', 'instagram']);   // 8 is blank, so shared; 10 too
  assert.deepEqual(plan.own, [{ channelId: 7, name: 'Park Instagram', platform: 'instagram', text: 'Just for Insta' }]);
  const none = I.captionPlan('x', [], {}, all);
  assert.deepEqual(none, { shared: [], own: [] });
});

test('channelCaptions sends blank for a box holding the shared caption, so it never freezes a copy', () => {
  assert.deepEqual(I.channelCaptions([7, 8], { 7: 'Come to park day', 8: 'Own words' }, 'Come to park day'), { 7: '', 8: 'Own words' });
  assert.deepEqual(I.channelCaptions([7], { 7: 'Line one\r\nLine two  ' }, 'Line one\nLine two'), { 7: '' });
  assert.deepEqual(I.channelCaptions([7], { 7: 'Own' }, ''), { 7: 'Own' });
});

test('channelCaptions sends one entry per chosen channel, blank when it uses the shared caption', () => {
  assert.deepEqual(I.channelCaptions([7, 8], { 7: 'Own', 8: '  ', 9: 'not chosen' }), { 7: 'Own', 8: '' });
  assert.deepEqual(I.channelCaptions([], { 7: 'x' }), {});
  assert.deepEqual(I.channelCaptions([7], null), { 7: '' });
});

// ---------------------------------------------------------------------------
// Brand words: "How we sound" and required hashtags (offered, never forced)
// ---------------------------------------------------------------------------

const brand = {
  words: {
    hashtags: [
      { tag: 'Amtgard', required: true, from: 'a' },
      { tag: 'MarshPark', required: true, from: 'p12' },
      { tag: 'Foam', required: false, from: 'p12' }
    ]
  },
  voice: {
    words: [{ text: 'friendly', from: 'p12' }, { text: 'welcoming', from: 'k7' }],
    notes: [{ text: 'Talk like a neighbour, not a herald.', internal: false, from: 'p12' }],
    rules: [
      { kind: 'do', text: 'Say when and where', internal: false, from: 'p12' },
      { kind: 'dont', text: 'Use in-jokes', internal: true, from: 'k7' }
    ]
  }
};

test('voiceStrip reads the brand voice into words, notes, dos and donts', () => {
  const v = I.voiceStrip(brand);
  assert.deepEqual(v.words, ['friendly', 'welcoming']);
  assert.deepEqual(v.notes, ['Talk like a neighbour, not a herald.']);
  assert.deepEqual(v.dos, ['Say when and where']);
  assert.deepEqual(v.donts, ['Use in-jokes']);
  assert.equal(v.any, true);
});

test('voiceStrip: a missing or partial brand gives empty lists', () => {
  for (const b of [null, undefined, {}, { voice: null }, { voice: { words: 'x' } }]) {
    const v = I.voiceStrip(b);
    assert.deepEqual([v.words, v.notes, v.dos, v.donts, v.any], [[], [], [], [], false]);
  }
});

test('tagOffer offers the required hashtags the text lacks, and never the optional ones', () => {
  assert.deepEqual(I.tagOffer(brand, 'Come fight! #amtgard'), { tags: ['MarshPark'], line: '#MarshPark' });
  assert.deepEqual(I.tagOffer(brand, 'Hi'), { tags: ['Amtgard', 'MarshPark'], line: '#Amtgard #MarshPark' });
  assert.deepEqual(I.tagOffer(brand, '#Amtgard #MarshPark'), { tags: [], line: '' });
  assert.deepEqual(I.tagOffer(null, 'Hi'), { tags: [], line: '' });
  assert.deepEqual(I.tagOffer({ words: { hashtags: [{ tag: 'Foam', required: false }] } }, ''), { tags: [], line: '' });
});

test('appendLine puts the offer on its own line and leaves an empty caption as just the line', () => {
  assert.equal(I.appendLine('Come fight', '#Amtgard'), 'Come fight\n#Amtgard');
  assert.equal(I.appendLine('Come fight\n', '#Amtgard'), 'Come fight\n#Amtgard');
  assert.equal(I.appendLine('', '#Amtgard'), '#Amtgard');
  assert.equal(I.appendLine('Same', ''), 'Same');
});

// ---------------------------------------------------------------------------
// Attach an image made elsewhere (PL-S11)
// ---------------------------------------------------------------------------

test('elsewhereMissing lists what is still needed: the file and both ticks', () => {
  assert.deepEqual(I.elsewhereMissing({ file: false, noMinors: false, consent: false }), [
    { key: 'file', text: 'Choose the image file.' },
    { key: 'noMinors', text: 'Tick “No one in this image is under 18”.' },
    { key: 'consent', text: 'Tick “Everyone recognizable agreed to be shown”.' }
  ]);
  assert.deepEqual(I.elsewhereMissing({ file: true, noMinors: true, consent: false }).map(m => m.key), ['consent']);
  assert.deepEqual(I.elsewhereMissing({ file: true, noMinors: true, consent: true }), []);
});

test('elsewhereFields is the attach form: origin upload, kind image, no library photos and both ticks', () => {
  assert.deepEqual(I.elsewhereFields(501, { sizeKey: 'ig_square', altText: ' Banner at the park ', noMinors: true, consent: true }), {
    item_id: '501', kind: 'image', origin: 'upload', size_key: 'ig_square', alt_text: 'Banner at the park',
    photo_ids: '[]', attest_no_minors: '1', attest_consent: '1'
  });
  const off = I.elsewhereFields(501, { sizeKey: 'bogus', altText: '', noMinors: false, consent: true });
  assert.equal(off.attest_no_minors, '0');
  assert.equal(off.size_key, '');
});

// ---------------------------------------------------------------------------
// Repeat… (PL-S3); the rule keys are ImpPlanSeries::occurrences'
// ---------------------------------------------------------------------------

test('ruleText reads like a person wrote it', () => {
  assert.equal(I.ruleText({ Rule: 'monthly_weekday', WeekOfMonth: 2, Weekday: 6 }), 'Every 2nd Saturday');
  assert.equal(I.ruleText({ Rule: 'every_n_weeks', IntervalWeeks: 3, Weekday: 4 }), 'Every 3 weeks on Thursday');
});

test('ruleText covers every rule, the last week of the month and a bad rule', () => {
  assert.equal(I.ruleText({ Rule: 'weekly', Weekday: 2 }), 'Every Tuesday');
  assert.equal(I.ruleText({ Rule: 'every_n_weeks', IntervalWeeks: 1, Weekday: 4 }), 'Every Thursday');
  assert.equal(I.ruleText({ Rule: 'every_n_weeks', IntervalWeeks: 2, Weekday: 7 }), 'Every 2 weeks on Sunday');
  assert.equal(I.ruleText({ Rule: 'monthly_weekday', WeekOfMonth: 1, Weekday: 1 }), 'Every 1st Monday');
  assert.equal(I.ruleText({ Rule: 'monthly_weekday', WeekOfMonth: 3, Weekday: 3 }), 'Every 3rd Wednesday');
  assert.equal(I.ruleText({ Rule: 'monthly_weekday', WeekOfMonth: 5, Weekday: 6 }), 'Every last Saturday');
  assert.equal(I.ruleText({ Rule: 'monthly_day', MonthDay: 1 }), 'Every month on the 1st');
  assert.equal(I.ruleText({ Rule: 'monthly_day', MonthDay: 22 }), 'Every month on the 22nd');
  assert.equal(I.ruleText({ Rule: 'monthly_day', MonthDay: 13 }), 'Every month on the 13th');
  assert.equal(I.ruleText({ Rule: 'weekly', Weekday: 6, Until: '2027-03-13' }), 'Every Saturday until Sat, Mar 13');
  assert.equal(I.ruleText({ Rule: 'weekly', Weekday: 9 }), '');
  assert.equal(I.ruleText({ Rule: 'hourly' }), '');
  assert.equal(I.ruleText(null), '');
});

test('repeatDefaults: the weekday and week of the month of the item date', () => {
  assert.deepEqual(I.repeatDefaults('2026-12-12'), { Weekday: 6, WeekOfMonth: 2 });   // a Saturday
  assert.deepEqual(I.repeatDefaults('2026-12-31'), { Weekday: 4, WeekOfMonth: 5 });
  assert.deepEqual(I.repeatDefaults('nope'), { Weekday: 0, WeekOfMonth: 0 });
});

test('repeatPreview: the next dates after the item, as people read them', () => {
  assert.deepEqual(I.repeatPreview({ Rule: 'weekly', Weekday: 6 }, '2026-12-12', 3), ['Sat, Dec 19', 'Sat, Dec 26', 'Sat, Jan 2']);
  assert.deepEqual(I.repeatPreview({ Rule: 'every_n_weeks', IntervalWeeks: 2, Weekday: 6 }, '2026-12-12', 2), ['Sat, Dec 26', 'Sat, Jan 9']);
  assert.deepEqual(I.repeatPreview({ Rule: 'monthly_weekday', WeekOfMonth: 2, Weekday: 6 }, '2026-12-12', 2), ['Sat, Jan 9', 'Sat, Feb 13']);
  assert.deepEqual(I.repeatPreview({ Rule: 'weekly', Weekday: 6, Until: '2026-12-20' }, '2026-12-12', 3), ['Sat, Dec 19']);
  assert.deepEqual(I.repeatPreview({ Rule: 'weekly', Weekday: 6 }, 'bad', 3), []);
});

test('repeatRule builds the seriescreate rule from the form, with Until only when set', () => {
  assert.deepEqual(I.repeatRule({ rule: 'weekly', weekday: '6', interval: '3', week: '2', until: '' }), { Rule: 'weekly', Weekday: 6 });
  assert.deepEqual(I.repeatRule({ rule: 'every_n_weeks', weekday: '4', interval: '3', week: '2', until: '2027-03-01' }),
    { Rule: 'every_n_weeks', Weekday: 4, IntervalWeeks: 3, Until: '2027-03-01' });
  assert.deepEqual(I.repeatRule({ rule: 'monthly_weekday', weekday: '6', interval: '3', week: '5', until: '' }),
    { Rule: 'monthly_weekday', Weekday: 6, WeekOfMonth: 5 });
});

// ---------------------------------------------------------------------------
// History (PL-S14)
// ---------------------------------------------------------------------------

const people = [{ MundaneId: 41, Persona: 'Lady Fen' }, { MundaneId: 42, Persona: 'Sir Reed' }];

test('historyText says what happened in plain words', () => {
  const t = (Action, Detail) => I.historyText({ Action, Detail: Detail || {} }, people);
  assert.equal(t('create'), 'Created this item');
  assert.equal(t('create', { duplicate_of: 9 }), 'Made this item as a copy');
  assert.equal(t('update', { fields: ['Caption'] }), 'Changed the caption');
  assert.equal(t('update', { fields: ['Caption', 'Channels', 'Private'] }), 'Changed the caption, the channels and who can see it');
  assert.equal(t('status', { from: 'draft', to: 'ready', via: 'item' }), 'Moved it from Draft to Ready');
  assert.equal(t('status', { from: 'ready', to: 'posted', via: 'kit' }), 'Moved it from Ready to Posted, from Post now');
  assert.equal(t('channel_posted', { channel: 'Park Instagram' }), 'Marked it posted on Park Instagram');
  assert.equal(t('channel_skipped', { channel: 'Park Discord' }), 'Skipped Park Discord');
  assert.equal(t('channel_reset', { channel: 'Park Discord' }), 'Opened Park Discord again');
  assert.equal(t('assign', { from: 0, to: 42 }), 'Assigned it to Sir Reed');
  assert.equal(t('assign', { from: 42, to: 0 }), 'Unassigned Sir Reed');
  assert.equal(t('assign', { from: 0, to: 77 }), 'Changed who it’s assigned to');
  assert.equal(t('move', { from: '2026-12-12 19:00', to: '2026-12-13' }), 'Moved it from Sat, Dec 12 · 7:00 PM to Sun, Dec 13');
  assert.equal(t('attach', { kind: 'image', size_key: 'ig_portrait' }), 'Attached an image (Portrait)');
  assert.equal(t('attach', { kind: 'image', size_key: 'story', replaced: 5 }), 'Replaced an image (Story)');
  assert.equal(t('attach', { kind: 'pdf', size_key: '' }), 'Attached a PDF');
  assert.equal(t('attach', { kind: 'design' }), 'Linked a design');
  assert.equal(t('asset_remove'), 'Removed an attachment');
  assert.equal(t('takedown_reset', { from: 'ready', to: 'draft' }), 'Back to Draft: a photo in its image was taken down');
  assert.equal(t('ok'), 'Gave it the OK');
  assert.equal(t('sent_back', { note: 'Fix the date' }), 'Sent it back: “Fix the date”');
  assert.equal(t('shift', { days: 3 }), 'Shifted it 3 days later with its event');
  assert.equal(t('shift', { days: -1 }), 'Shifted it 1 day earlier with its event');
  assert.equal(t('adopt'), 'Added it from an ask to share');
  assert.equal(t('series_create', { rule: 'weekly' }), 'Made it repeat');
  assert.equal(t('series_stop'), 'Stopped the repeat');
  assert.equal(t('something_new'), 'Something new');
});

test('historyWhen shows a UTC log time in the given zone', () => {
  assert.equal(I.historyWhen('2026-12-02 18:05:00', 'UTC'), 'Wed, Dec 2 · 6:05 PM');
  assert.equal(I.historyWhen('2026-12-02 18:05:00', 'America/Chicago'), 'Wed, Dec 2 · 12:05 PM');
  assert.equal(I.historyWhen('garbage', 'UTC'), '');
});

// ---------------------------------------------------------------------------
// Sending to a connected channel
// ---------------------------------------------------------------------------

test('Send is offered only for a pending row on a connected channel', () => {
  const ch = over => I.kitRows({ Caption: 'x', Status: 'ready', Channels: [{ ChannelId: 7, Name: 'Park Discord', State: 'pending', Connection: 'discord', ...over }] }, chans)[0];
  assert.equal(I.sendLabel(ch({})), 'Send to Discord');
  assert.equal(I.sendLabel(ch({ Connection: 'webhook' })), 'Send to Zapier or Make');
  assert.equal(I.sendLabel(ch({ Connection: '' })), '');
  assert.equal(I.sendLabel(ch({ Connection: 'constructor' })), '');
  assert.equal(I.sendLabel(ch({ State: 'posted' })), '');
  assert.equal(I.sendLabel(I.kitRows({ Caption: 'x', Status: 'ready', Channels: [] }, chans)[0]), '');
});

test('sendNote tells a person what is left to check', () => {
  const row = (State, state) => ({ name: 'Park Discord', state: state || 'pending', lastSend: State ? { State, By: 'Sir Bob' } : null });
  assert.equal(I.sendNote(row('')), '');
  assert.equal(I.sendNote(row('failed')), '');
  assert.match(I.sendNote(row('sent')), /^Sent by Sir Bob\. Check that it went out/);
  assert.match(I.sendNote(row('unknown')), /may have gone out/);
  assert.equal(I.sendNote(row('sent', 'posted')), '');
});
