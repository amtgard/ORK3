/*
 * ImpFonts: the IMP font registry and loader, shared by Image Studio and the
 * other IMP studios (Print Studio, Brand Guidelines).
 *
 * GROUPS and FONTS are the studio's face table; every face also carries
 *   brandable: true for faces that are not loaded from Google (a brand may
 *     only name faces the ORK hosts or the page already has);
 *   source: 'ork' for Black Chancery (the ORK's own file), else 'google'
 *     (the face's upstream is Google Fonts, whether self-hosted or not).
 * byKey(key) falls back to Open Sans. load(key) returns a Promise that never
 * rejects and writes STATE[key] ('loading' | 'ready' | 'failed'); state(key)
 * reads it. configure({fontsUrl}) sets the folder the woff2 files live in.
 * UMD: module.exports in node, root.ImpFonts in the browser; loading the
 * script twice keeps the first instance (and its load state).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(root);
    else if (!root.ImpFonts) root.ImpFonts = factory(root);
})(this, function (root) {
    'use strict';

    var G = typeof window !== 'undefined' ? window : (root || {});
    var doc = typeof document !== 'undefined' ? document : null;
    var fontsUrl = '';

    // The union of the Scrollery's hands and signature hands
    // (system/lib/ork3/data/scroll-recipes.php) and the player-profile name
    // fonts (Playernew_index.tpl), plus the page's Open Sans.
    //   family: the name a local face is registered under here ('Imp …', so it
    //     can't clash with another stylesheet's @font-face); for Google faces
    //     the Google family itself.
    //   file: a woff2 under style/fonts/ (same-origin FontFace); google: loaded
    //     from the Google Fonts stylesheet the player page uses; neither: the
    //     page's own face.
    //   scale: scripts have small x-heights, so their title starts larger.
    // Faces load lazily: the one in use, and every sample when the Font
    // section is opened.
    var FONT_GROUPS = [
        { key: 'plain', label: 'Plain' },
        { key: 'roman', label: 'Roman & book' },
        { key: 'black', label: 'Blackletter & pen' },
        { key: 'script', label: 'Script' },
        { key: 'display', label: 'Display' }
    ];
    // cscale: the credit's own size factor. The credit is set in the chosen
    // face, so faces that are hard to read small (blackletter, condensed,
    // fine scripts) raise its start and floor; checked by eye at the 10px
    // floor of the Instagram landscape size.
    function face(key, label, file, group, scale, cscale) {
        return { key: key, label: label, family: 'Imp ' + label, file: file, google: false, weight: '400', group: group, scale: scale || 1, creditScale: cscale || scale || 1 };
    }
    function gface(key, label, group, scale, cscale) {
        return { key: key, label: label, family: label, file: null, google: true, weight: '400', group: group, scale: scale || 1, creditScale: cscale || scale || 1 };
    }
    var FONTS = [
        { key: 'open-sans', label: 'Open Sans', family: 'Open Sans', file: null, google: false, weight: '700', group: 'plain', scale: 1 },
        face('cinzel', 'Cinzel', 'Cinzel-Regular.woff2', 'roman'),
        face('cinzel-decorative', 'Cinzel Decorative', 'CinzelDecorative-Regular.woff2', 'roman'),
        face('marcellus-sc', 'Marcellus SC', 'MarcellusSC-Regular.woff2', 'roman'),
        face('cormorant-unicase', 'Cormorant Unicase', 'CormorantUnicase-Regular.woff2', 'roman'),
        face('eb-garamond', 'EB Garamond', 'EBGaramond-Regular.woff2', 'roman', 1.1),
        face('im-fell', 'IM Fell English', 'IMFellEnglish-Regular.woff2', 'roman'),
        face('luxurious-roman', 'Luxurious Roman', 'LuxuriousRoman-Regular.woff2', 'roman', 1, 1.1),
        face('grenze', 'Grenze', 'Grenze-SemiBold.woff2', 'roman', 1, 1.1),
        gface('almendra', 'Almendra', 'roman'),
        face('grenze-gotisch', 'Grenze Gotisch', 'GrenzeGotisch-Regular.woff2', 'black', 1, 1.3),
        face('pirata-one', 'Pirata One', 'PirataOne-Regular.woff2', 'black', 1, 1.3),
        gface('unifraktur-maguntia', 'UnifrakturMaguntia', 'black', 1, 1.4),
        face('texturina', 'Texturina', 'Texturina-Regular.woff2', 'black', 1, 1.1),
        face('black-chancery', 'Black Chancery', 'BlackChancery.woff2', 'black', 1, 1.4),
        face('medieval-sharp', 'MedievalSharp', 'MedievalSharp-Regular.woff2', 'black', 1, 1.1),
        face('uncial-antiqua', 'Uncial Antiqua', 'UncialAntiqua-Regular.woff2', 'black', 1, 1.1),
        face('fondamento', 'Fondamento', 'Fondamento-Regular.woff2', 'black', 1, 1.1),
        face('eagle-lake', 'Eagle Lake', 'EagleLake-Regular.woff2', 'black', 1, 1.1),
        face('kings', 'Kings', 'Kings-Regular.woff2', 'black', 1, 1.3),
        face('new-rocker', 'New Rocker', 'NewRocker-Regular.woff2', 'black', 1, 1.2),
        face('great-vibes', 'Great Vibes', 'GreatVibes-Regular.woff2', 'script', 1.35, 1.6),
        face('pinyon-script', 'Pinyon Script', 'PinyonScript-Regular.woff2', 'script', 1.3, 1.6),
        face('alex-brush', 'Alex Brush', 'AlexBrush-Regular.woff2', 'script', 1.35, 1.6),
        face('allura', 'Allura', 'Allura-Regular.woff2', 'script', 1.4, 1.6),
        face('mrs-saint-delafield', 'Mrs Saint Delafield', 'MrsSaintDelafield-Regular.woff2', 'script', 1.45, 1.9),
        face('herr-von-muellerhoff', 'Herr Von Muellerhoff', 'HerrVonMuellerhoff-Regular.woff2', 'script', 1.5, 1.9),
        face('monsieur-la-doulaise', 'Monsieur La Doulaise', 'MonsieurLaDoulaise-Regular.woff2', 'script', 1.45, 1.9),
        face('cedarville-cursive', 'Cedarville Cursive', 'CedarvilleCursive-Regular.woff2', 'script', 1.2, 1.4),
        face('metamorphous', 'Metamorphous', 'Metamorphous-Regular.woff2', 'display'),
        face('amarante', 'Amarante', 'Amarante-Regular.woff2', 'display'),
        face('berkshire-swash', 'Berkshire Swash', 'BerkshireSwash-Regular.woff2', 'display'),
        face('macondo', 'Macondo', 'Macondo-Regular.woff2', 'display'),
        face('emilys-candy', 'Emilys Candy', 'EmilysCandy-Regular.woff2', 'display', 1, 1.1),
        face('mystery-quest', 'Mystery Quest', 'MysteryQuest-Regular.woff2', 'display', 1, 1.2),
        face('rye', 'Rye', 'Rye-Regular.woff2', 'display', 1, 1.1),
        face('creepster', 'Creepster', 'Creepster-Regular.woff2', 'display', 1, 1.3)
    ];
    // The credit is set in the chosen face too (the user's call), a little
    // heavier in Open Sans. Its size follows the face's scale, so a script or
    // blackletter credit never sits at a floor too small to read.
    function creditWeight(f) { return f.key === 'open-sans' ? '600' : f.weight; }
    // The same Google Fonts stylesheet the player profile uses for these two.
    var GOOGLE_CSS = 'https://fonts.googleapis.com/css2?family=UnifrakturMaguntia&family=Almendra&display=swap';

    FONTS.forEach(function (f) {
        f.brandable = !f.google;
        f.source = f.key === 'black-chancery' ? 'ork' : 'google';
    });

    function fontByKey(k) {
        for (var i = 0; i < FONTS.length; i++) if (FONTS[i].key === k) return FONTS[i];
        return FONTS[0];
    }

    // ---- loading ----

    var fontState = {};   // key -> 'loading' | 'ready' | 'failed'
    var fontWaiters = {};

    function fontCss(f, px, weight) {
        return (weight || f.weight) + ' ' + px + 'px "' + f.family + '", "Open Sans", Helvetica, Arial, sans-serif';
    }

    var googleCss = null;
    function googleStylesheet() {
        if (googleCss) return googleCss;
        googleCss = new Promise(function (resolve) {
            var link = doc.createElement('link');
            link.rel = 'stylesheet';
            link.href = GOOGLE_CSS;
            link.onload = resolve;
            link.onerror = resolve;   // the face then fails to load and falls back to Open Sans
            doc.head.appendChild(link);
        });
        return googleCss;
    }

    function loadFont(key) {
        var f = fontByKey(key);
        if (fontState[key] === 'ready' || fontState[key] === 'failed') return Promise.resolve();
        if (fontWaiters[key]) return fontWaiters[key];
        fontState[key] = 'loading';
        var fonts = doc && doc.fonts;
        var p;
        try {
            if (f.file && G.FontFace && fonts) {
                var ff = new G.FontFace(f.family, 'url("' + fontsUrl + f.file + '") format("woff2")', { weight: f.weight, style: 'normal' });
                fonts.add(ff);
                p = ff.load().then(function () { return fonts.load(fontCss(f, 40)); });
            } else if (f.google && fonts && fonts.load) {
                p = googleStylesheet().then(function () { return fonts.load(fontCss(f, 40)); }).then(function (list) {
                    if (!list || !list.length) throw new Error('font');
                });
            } else if (fonts && fonts.load) {
                p = fonts.load(fontCss(f, 40));
            } else {
                p = Promise.resolve();
            }
        } catch (e) {
            p = Promise.reject(e);
        }
        fontWaiters[key] = p.then(function () { fontState[key] = 'ready'; }, function () { fontState[key] = 'failed'; });
        return fontWaiters[key];
    }

    function configure(o) {
        if (o && typeof o.fontsUrl === 'string') fontsUrl = o.fontsUrl;
    }

    return {
        GROUPS: FONT_GROUPS,
        FONTS: FONTS,
        STATE: fontState,
        byKey: fontByKey,
        css: fontCss,
        creditWeight: creditWeight,
        configure: configure,
        load: loadFont,
        state: function (key) { return fontState[key]; }
    };
});
