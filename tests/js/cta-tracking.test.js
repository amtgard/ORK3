const test = require('node:test');
const assert = require('node:assert');
const { ctaEvent } = require('../../orkui/template/default/frontdoor/js/cta-tracking.js');

const link = (attrs, extra = {}) => ({
    getAttribute: (n) => (n in attrs ? attrs[n] : null),
    textContent: extra.text || '',
    href: extra.href || '',
});

test('names the block, the button and where it goes', () => {
    assert.deepStrictEqual(
        ctaEvent(link({ 'data-cta': 'hero' }, { text: '\n   Find a   Park \n', href: 'https://www.amtgard.com/join' })),
        { event: 'cta_click', cta_block: 'hero', cta_label: 'Find a Park', cta_url: 'https://www.amtgard.com/join' }
    );
});

test('an explicit label wins over the visible text (cards, linked images)', () => {
    const e = ctaEvent(link({ 'data-cta': 'card', 'data-cta-label': 'Start a Chapter' }, { text: 'Start a Chapter Pick a name, apply…' }));
    assert.strictEqual(e.cta_label, 'Start a Chapter');
});

test('never reports an email address or phone number', () => {
    const mail = ctaEvent(link({ 'data-cta': 'cta_band' }, { text: 'sera@example.org', href: 'mailto:sera@example.org?subject=hi' }));
    assert.strictEqual(mail.cta_url, 'mailto:');
    assert.strictEqual(mail.cta_label, '(email)');
    const tel = ctaEvent(link({ 'data-cta': 'cta_band' }, { text: 'Call us', href: 'tel:+15551234567' }));
    assert.strictEqual(tel.cta_url, 'tel:');
    assert.strictEqual(tel.cta_label, 'Call us');
});

test('keeps values short and ignores unmarked links', () => {
    assert.strictEqual(ctaEvent(link({ 'data-cta': 'hero' }, { text: 'x'.repeat(300) })).cta_label.length, 100);
    assert.strictEqual(ctaEvent(link({}, { text: 'Plain link' })), null);
});
