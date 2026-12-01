const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', 'src');
const script = fs.readFileSync(path.join(root, 'admin', 'includes', 'extra', 'javascript', 'bx_modified_ticker.php'), 'utf8');

test('empty preview escapes the translated message', () => {
  const escapeStart = script.indexOf('const escapeHtml =');
  const escapeEnd = script.indexOf('\n\nconst getLocalizedText', escapeStart);
  const renderStart = script.indexOf('function render() {');
  const renderEnd = script.indexOf('\n\n// Wird sowohl', renderStart);
  assert(escapeStart >= 0 && escapeEnd > escapeStart && renderStart >= 0 && renderEnd > renderStart);

  const tickerElement = {};
  const context = {
    tickerElement,
    tickerState: { lang: 'de', label: { de: 'Live' }, items: [] },
    I18n: { bx_txt_no_active_message: '<img src=x onerror="alert(1)"> & Test' },
    getLocalizedText: translations => translations.de || '',
    applyTickerStyles: () => {},
    updateJsonPreview: () => {}
  };
  vm.runInNewContext(script.slice(escapeStart, escapeEnd) + '\n' + script.slice(renderStart, renderEnd) + '\nrender();', context);
  assert(tickerElement.innerHTML.includes('<li>&lt;img src=x onerror=&quot;alert(1)&quot;&gt; &amp; Test</li>'));
  assert(!tickerElement.innerHTML.includes('<img'));
});

test('preview and storefront pause only when enabled and hovered or focused', () => {
  const files = [
    path.join(root, 'admin', 'includes', 'extra', 'css', 'bx_modified_ticker.php'),
    path.join(root, 'includes', 'extra', 'header', 'header_head', 'bx_modified_ticker.php')
  ];
  for (const file of files) {
    const css = fs.readFileSync(file, 'utf8');
    assert.match(css, /\.bx-ticker\.pause:hover \.bx-ticker-group,\s*\.bx-ticker\.pause:focus-within \.bx-ticker-group\s*\{\s*animation-play-state:\s*paused;/);
  }
});
