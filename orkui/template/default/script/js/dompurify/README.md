# DOMPurify 3.5.1 (vendored)

Battle game library pages load `purify.min.js` from here instead of a CDN, so the formatted rules text is cleaned with no third-party request.

- Source: npm package `dompurify@3.5.1` (`npm pack dompurify@3.5.1`), file `dist/purify.min.js`, unmodified.
- Package tarball sha256: `a13c474a366d6541480de303d81602ee7c5c2f1f4f343e8ccb0cc004a4e9e7ca`
- npm `dist.integrity`: `sha512-9fRTM0QJhaSDzR2y4Ym59AW3J3wvNIsQrFQmDilCsExEA/Daks2t5UXh75tE38PB7v8S2/3+JP1UT89Zo9YvEg==`
- `purify.min.js` sha256: `a13be6d8a4a810f42894a3112b219d642e403146100afee22d923a0ae9476d64` (31,296 bytes)
- Subresource integrity used by the templates: `sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV`
- Licence: dual Apache-2.0 / MPL-2.0 (`LICENSE`, `LICENSE-MPL`).

To upgrade: pack the new version, check the hashes against npm, replace the files, update the numbers here, and update the `integrity` attributes in `BattleGame_edit.tpl` and `BattleGame_game.tpl` (tests/js/battlegame-dompurify-vendored.test.js pins them).
