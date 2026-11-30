'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

// Test the actual browser module functions rather than a second copy of their
// logic. The editor module is bundled as one IIFE; extract only the world
// starter's pure form-state functions, with DOM nodes represented as inputs.
const source = fs.readFileSync(
  path.join(__dirname, '../../public/visual-studio.js'), 'utf8'
);
const start = source.indexOf('  let chosenWorld=null,chosenLevel=null,selectedRevision=null;');
const end = source.indexOf('  const selectWorldImage=', start);
assert.ok(start !== -1 && end > start, 'World editor functions must remain testable');
const logic = source.slice(start, end);

function setup(levels = [], docs = []) {
  const elements = new Map();
  const E = id => {
    if (!elements.has(id)) elements.set(id, {
      value: '', checked: false, textContent: '', readOnly: false,
      disabled: false, href: '',
    });
    return elements.get(id);
  };
  const editor = new Function('E', 'levels', 'docs', logic + `
    return {
      open(world) { chosenWorld=world; hydrateWorldStarter(); setWorldWorkflow(); },
      type(id, value) { E(id).value=value; starterEdited(); },
      editWorld() { worldEdited(); },
      editArt() { artEdited(); },
      refresh() { setWorldWorkflow(); },
    };`)(E, levels, docs);
  return { E, editor };
}

test('Arabic and English stage names survive every input and readiness update', () => {
  const { E, editor } = setup();
  editor.open({ id: 'snow_land', position: 2, published: false });
  assert.equal(E('starter-level-code').value, '2-1');
  assert.equal(E('starter-level-id').value, 'level_001_snow_land');
  for (const letter of ['ب', 'بد', 'بدا', 'بداية', 'بداية الثلج']) {
    editor.type('starter-level-ar', letter);
    assert.equal(E('starter-level-ar').value, letter);
  }
  for (const word of ['S', 'Snow', 'Snow World', 'Snow World Stage']) {
    editor.type('starter-level-en', word);
    assert.equal(E('starter-level-en').value, word);
  }
  editor.editWorld();
  editor.editArt();
  editor.refresh();
  assert.equal(E('starter-level-ar').value, 'بداية الثلج');
  assert.equal(E('starter-level-en').value, 'Snow World Stage');
  assert.equal(E('world-launch-button').disabled, true);
  assert.equal(E('world-launch-qa').checked, false);
});

test('editing a saved first stage keeps identity locked but preserves typed titles', () => {
  const { E, editor } = setup([{
    id: 'level_001_snow_land', world_id: 'snow_land', position: 1,
    display_code: '2-1', previous_level_id: null,
    title: { ar: 'أول مرحلة', en: 'First Stage' }, published: false,
  }]);
  editor.open({ id: 'snow_land', position: 2, published: false });
  assert.equal(E('starter-level-id').readOnly, true);
  assert.equal(E('starter-level-code').readOnly, true);
  editor.type('starter-level-ar', 'مرحلة الثلوج');
  editor.type('starter-level-en', 'Snowfall');
  assert.equal(E('starter-level-ar').value, 'مرحلة الثلوج');
  assert.equal(E('starter-level-en').value, 'Snowfall');
  assert.equal(E('starter-level-id').value, 'level_001_snow_land');
});

test('changing worlds rehydrates saved names and does not leak drafts to another world', () => {
  const { E, editor } = setup([{
    id: 'level_001_green_valley', world_id: 'green_valley', position: 1,
    display_code: '1-1', previous_level_id: null,
    title: { ar: 'بداية الوادي', en: 'Valley Start' },
  }]);
  editor.open({ id: 'snow_land', position: 2, published: false });
  editor.type('starter-level-ar', 'بداية الثلج');
  editor.open({ id: 'green_valley', position: 1, published: true });
  assert.equal(E('starter-level-ar').value, 'بداية الوادي');
  assert.equal(E('starter-level-en').value, 'Valley Start');
  editor.open({ id: 'snow_land', position: 2, published: false });
  assert.equal(E('starter-level-ar').value, '');
  assert.equal(E('starter-level-en').value, '');
});
