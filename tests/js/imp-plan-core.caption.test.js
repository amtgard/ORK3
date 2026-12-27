const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-plan-core.js');

const LINK_HINT = "Links aren't clickable in Instagram captions — say 'link in bio'.";
const tags = n => Array.from({ length: n }, (_, i) => '#tag' + i).join(' ');

test('captionCount: graphemes, X counts a link as 23, Instagram folds at 125', () => {
  assert.equal(P.captionCount('👨‍👩‍👧 hi', 'x').count, 4);
  assert.equal(P.captionCount('see https://example.org/a/very/long/path', 'x').count, 4 + 23);
  assert.equal(P.captionCount('x'.repeat(200), 'instagram').foldAt, 125);
});

test('captionCount: the full result per platform', () => {
  assert.deepEqual(P.captionCount('Park day! #Amtgard https://amtgard.com', 'instagram'),
    { count: 38, limit: 2200, over: false, foldAt: 125, hashtags: 1, hashtagsOver: false, hasUrl: true });
  assert.deepEqual(P.captionCount('', 'x'),
    { count: 0, limit: 280, over: false, foldAt: 0, hashtags: 0, hashtagsOver: false, hasUrl: false });
  // Only X shortens links.
  assert.equal(P.captionCount('https://example.org/a/very/long/path', 'bluesky').count, 36);
  // Two links on X.
  assert.equal(P.captionCount('a http://x.co/1 b https://y.co/2', 'x').count, 5 + 46);
  // Combining marks and flags are one each.
  assert.equal(P.captionCount('é🇺🇸', 'threads').count, 2);
});

test('captionCount: over the limit, no-limit platforms and unknown platforms', () => {
  assert.equal(P.captionCount('a'.repeat(280), 'x').over, false);
  assert.equal(P.captionCount('a'.repeat(281), 'x').over, true);
  assert.equal(P.captionCount('a'.repeat(301), 'bluesky').over, true);
  const fb = P.captionCount('a'.repeat(90000), 'facebook_page');
  assert.equal(fb.limit, 0);  assert.equal(fb.over, false);
  const unk = P.captionCount('hello', 'myspace');
  assert.deepEqual(unk, { count: 5, limit: 0, over: false, foldAt: 0, hashtags: 0, hashtagsOver: false, hasUrl: false });
});

test('captionCount: hashtags use letters, numbers and underscores in any script; Instagram allows 30', () => {
  assert.equal(P.captionCount('#Amtgard #Ünïcode_1 #１２ # #', 'instagram').hashtags, 3);
  assert.equal(P.captionCount(tags(30), 'instagram').hashtagsOver, false);
  const over = P.captionCount(tags(31), 'instagram');
  assert.equal(over.hashtags, 31);  assert.equal(over.hashtagsOver, true);
  assert.equal(P.captionCount(tags(31), 'x').hashtagsOver, false);      // X has no hashtag cap
});

test('captionWarnings: the Instagram link hint only with a URL', () => {
  assert.deepEqual(P.captionWarnings('Join us https://amtgard.com', ['instagram', 'discord']),
    [{ platform: 'instagram', kind: 'link', text: LINK_HINT }]);
  assert.deepEqual(P.captionWarnings('Join us, link in bio', ['instagram']), []);
  assert.deepEqual(P.captionWarnings('Join us https://amtgard.com', ['facebook_page', 'x']), []);
});

test('captionWarnings: over and hashtag warnings, per platform in the given order, each platform once', () => {
  const text = 'a'.repeat(2240) + ' ' + tags(31);
  const w = P.captionWarnings(text, ['x', 'instagram', 'x', 'myspace', 'discord']);
  const count = P.captionCount(text, 'instagram').count;
  assert.deepEqual(w, [
    { platform: 'x', kind: 'over', text: 'X: ' + count.toLocaleString('en-US') + ' / 280 characters — ' + (count - 280).toLocaleString('en-US') + ' over.' },
    { platform: 'instagram', kind: 'over', text: 'Instagram: ' + count.toLocaleString('en-US') + ' / 2,200 characters — ' + (count - 2200) + ' over.' },
    { platform: 'instagram', kind: 'hashtags', text: 'Instagram: 31 hashtags — the limit is 30.' },
    { platform: 'discord', kind: 'over', text: 'Discord: ' + count.toLocaleString('en-US') + ' / 2,000 characters — ' + (count - 2000) + ' over.' }
  ]);
  assert.deepEqual(P.captionWarnings('short', []), []);
  assert.deepEqual(P.captionWarnings('short', null), []);
});

test('insertAt: replaces the selection and puts the caret after the insert', () => {
  assert.deepEqual(P.insertAt('Hello world', 6, 11, 'there'), { text: 'Hello there', caret: 11 });
  assert.deepEqual(P.insertAt('Hello', 5, 5, ' #Amtgard'), { text: 'Hello #Amtgard', caret: 14 });
  assert.deepEqual(P.insertAt('abc', 0, 0, 'X'), { text: 'Xabc', caret: 1 });
  assert.deepEqual(P.insertAt('abc', 2, 1, 'X'), { text: 'aXc', caret: 2 });        // a backwards selection
  assert.deepEqual(P.insertAt('abc', 10, 99, 'd'), { text: 'abcd', caret: 4 });     // clamped
  assert.deepEqual(P.insertAt('abc', -3, NaN, 'Z'), { text: 'Zabc', caret: 1 });
  assert.deepEqual(P.insertAt(null, 0, 0, null), { text: '', caret: 0 });
});

test('insertChoices order: event facts, group, required hashtags, suggested, campaign', () => {
  const facts = { Name: 'Midreign', DateLabel: 'Saturday, March 7', Place: 'Ambient Forest', Price: '$12.00',
    Url: 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/5/9', GroupName: 'Barony of Ambient Forest' };
  const brand = { scope: { fullName: 'Barony of Ambient Forest', shortName: 'Ambient Forest' },
    words: { hashtags: [{ tag: 'AmbientForest', required: false, from: 'p1' }, { tag: 'Amtgard', required: true, from: 'a' }] } };
  const campaign = { Name: 'Winter', Hashtags: ['WinterWar', 'amtgard'] };
  assert.deepEqual(P.insertChoices(facts, brand, campaign), [
    { label: 'Event name', value: 'Midreign' },
    { label: 'Event date', value: 'Saturday, March 7' },
    { label: 'Place', value: 'Ambient Forest' },
    { label: 'Price', value: '$12.00' },
    { label: 'Event page link', value: facts.Url },
    { label: 'Group name', value: 'Barony of Ambient Forest' },
    { label: 'Short name', value: 'Ambient Forest' },
    { label: '#Amtgard (required)', value: '#Amtgard' },
    { label: '#AmbientForest', value: '#AmbientForest' },
    { label: '#WinterWar (campaign)', value: '#WinterWar' }
  ]);
});

test('insertChoices: empty facts are skipped; the group name comes from the brand without facts; nothing at all is []', () => {
  const brand = { scope: { fullName: 'Kingdom of the Celestial Kingdom', shortName: 'Kingdom of the Celestial Kingdom' }, words: { hashtags: [] } };
  assert.deepEqual(P.insertChoices({ Name: 'Feast', DateLabel: '', Place: '', Price: '', Url: '', GroupName: '' }, brand, null), [
    { label: 'Event name', value: 'Feast' },
    { label: 'Group name', value: 'Kingdom of the Celestial Kingdom' }
  ]);
  assert.deepEqual(P.insertChoices(null, null, { Hashtags: ['#Spring'] }), [{ label: '#Spring (campaign)', value: '#Spring' }]);
  assert.deepEqual(P.insertChoices(null, null, null), []);
});

test('hashtagLine: one #, no blanks, no case-insensitive repeats', () => {
  assert.equal(P.hashtagLine(['Amtgard', '#AmbientForest', ' ', 'amtgard', { tag: 'Winter' }, '##Two']), '#Amtgard #AmbientForest #Winter #Two');
  assert.equal(P.hashtagLine([]), '');
  assert.equal(P.hashtagLine(null), '');
});
