'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { buildModel, pickDynamicItems, slotValue } = require('../lib/entities');
const { resolveItem } = require('../lib/match');
const baseModel = () => ({
  interactionModel: {
    languageModel: { invocationName: 'ストクル', types: [{ name: 'ITEM_NAME', values: [{ name: { value: '例' } }] }] },
  },
});
const valuesOf = (model) => model.interactionModel.languageModel.types[0].values;

test('dynamic items are capped at 100, in stock and recently changed first', () => {
  const items = Array.from({ length: 150 }, (_, i) => ({
    id: i + 1,
    name: `品目${i + 1}`,
    stock: i < 30 ? 0 : 1,
    updated_at: new Date(Date.UTC(2026, 0, 1) + i * 1000).toISOString(),
  }));
  const picked = pickDynamicItems(items);

  assert.equal(picked.length, 100);
  assert.equal(picked[0].id, 150);
  assert.ok(picked.every((item) => item.stock > 0));
  assert.equal(items[0].id, 1); // 渡した配列は並べ替えない
});

test('items sharing a name are not offered as dynamic entities', () => {
  const picked = pickDynamicItems([
    { id: 1, name: '乳液', stock: 1 },
    { id: 2, name: '乳液 ', stock: 1 },
    { id: 3, name: 'マウス', stock: 0 },
  ]);
  assert.deepEqual(picked.map((item) => item.id), [3]);
});

test('model gets every item with its id, without the sample values', () => {
  const base = baseModel();
  const items = Array.from({ length: 191 }, (_, i) => ({ id: i + 1, name: `品目${i + 1}` }));
  const values = valuesOf(buildModel(base, items));

  assert.equal(values.length, 191);
  assert.deepEqual(values[190], { id: '191', name: { value: '品目191' } });
  assert.equal(valuesOf(base)[0].name.value, '例');
});

test('model values drop symbols, and shared names have no id', () => {
  const values = valuesOf(
    buildModel(baseModel(), [
      { id: 1, name: 'ボールペン（黒）' },
      { id: 2, name: '乳液' },
      { id: 3, name: '乳液' },
      { id: 4, name: '＊' },
    ])
  );
  assert.deepEqual(values, [{ id: '1', name: { value: 'ボールペン 黒' } }, { name: { value: '乳液' } }]);
});

test('model without the slot type or without items is rejected', () => {
  assert.throws(() => buildModel({ interactionModel: { languageModel: { types: [] } } }, [{ id: 1, name: 'マウス' }]));
  assert.throws(() => buildModel(baseModel(), []));
});

test('slotValue keeps letters, digits and long vowels', () => {
  assert.equal(slotValue('シャンプー　Ａ&B•3.5'), 'シャンプー A B 3.5');
});

test('model matches are used only when the name does not match, and need confirmation', () => {
  const items = [{ id: 1, name: 'マウス' }, { id: 2, name: '鉛筆' }];
  assert.equal(resolveItem(items, 'マウス', null, [items[1]]).item.id, 1);
  assert.deepEqual(resolveItem(items, 'えんぴつ', null, [items[1]]), { kind: 'partial', item: items[1] });
  assert.equal(resolveItem(items, 'えんぴつ', null, items).kind, 'ambiguous');
  assert.equal(resolveItem(items, 'えんぴつ').kind, 'none');
});
