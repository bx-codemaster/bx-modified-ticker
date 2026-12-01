const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'src', 'admin', 'includes', 'extra', 'javascript', 'bx_modified_ticker.php'), 'utf8');
const start = source.indexOf('saveButton.onclick = async () => {');
const end = source.indexOf('\n};\n\naddEventListener', start);
assert(start >= 0 && end > start);
const saveHandler = source.slice(start, end + 3);

function setup(items, fetch) {
  const messages = [];
  const tickerState = { items };
  const saveButton = { dataset: {}, textContent: 'Save' };
  const context = {
    tickerState, saveButton, fetch, URLSearchParams, location: { href: '/admin' },
    I18n: { bx_txt_saved: 'Saved', bx_txt_save_error: 'Error', bx_txt_too_many_items: 'Too many' },
    buildPayload: () => ({ bx_ticker_items: tickerState.items }),
    updateJsonPreview: () => {},
    showToast: (message, error) => messages.push({ message, error })
  };
  vm.runInNewContext(saveHandler, context);
  return { tickerState, saveButton, messages };
}

test('returned IDs follow saved objects despite reordering and deletion during save', async () => {
  const existing = { id: 10 };
  const added = { id: null };
  let resolveResponse;
  const requests = [];
  const ui = setup([existing, added], (url, options) => {
    requests.push(JSON.parse(new URLSearchParams(options.body).get('bx_ticker_payload')));
    return new Promise(resolve => { resolveResponse = resolve; });
  });

  const saving = ui.saveButton.onclick();
  ui.tickerState.items.reverse();
  ui.tickerState.items.splice(1, 1);
  ui.tickerState.items.push({ id: null });
  resolveResponse({ ok: true, json: async () => ({ success: true, item_ids: [10, 21] }) });
  await saving;
  assert.equal(added.id, 21);
  assert.equal(existing.id, 10);
  assert.equal(ui.messages[0].message, 'Saved');

  const savingAgain = ui.saveButton.onclick();
  assert.deepEqual(requests[1].bx_ticker_items.map(item => item.id), [21, null]);
  resolveResponse({ ok: true, json: async () => ({ success: true, item_ids: [21, 22] }) });
  await savingAgain;
  assert.equal(ui.tickerState.items[1].id, 22);
});

test('invalid responses and more than 100 messages show an error', async () => {
  let calls = 0;
  const ui = setup([{ id: null }], async () => {
    calls++;
    return { ok: true, json: async () => ({ success: true, item_ids: [] }) };
  });
  await ui.saveButton.onclick();
  assert.equal(ui.tickerState.items[0].id, null);
  assert.equal(ui.messages[0].message, 'Error');
  ui.tickerState.items = Array.from({ length: 101 }, () => ({ id: null }));
  await ui.saveButton.onclick();
  assert.equal(calls, 1);
  assert.equal(ui.messages[1].message, 'Too many');
});
