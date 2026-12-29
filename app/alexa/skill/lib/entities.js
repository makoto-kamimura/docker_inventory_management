'use strict';

// Alexa に渡す品名の候補を作る。
// - 動的エンティティ: 開いたときに応答で渡す。Alexa の上限が 100 件で、超えると 1 件も読み込まれない
// - 対話モデルの登録値 (ITEM_NAME): 全品目を入れておける。bin/build-model.js で作り、コンソールでビルドする

const { normalize } = require('./match');

/** 動的エンティティとして Alexa に渡す品名の上限 (Alexa の制限) */
const MAX_DYNAMIC_ENTITIES = 100;
const ITEM_SLOT_TYPE = 'ITEM_NAME';

/** 対話モデルの登録値にする形。記号は読み上げられず、モデルのビルドが通らないことがあるので、空白にする */
function slotValue(name) {
  return String(name ?? '')
    .normalize('NFKC')
    .replace(/[^\p{L}\p{N}\p{M}\s.'-]/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

/** 同じ名前の品目の数 */
function countBy(items, keyOf) {
  const counts = new Map();
  for (const item of items) {
    const key = keyOf(item);
    counts.set(key, (counts.get(key) ?? 0) + 1);
  }
  return counts;
}

/**
 * 動的エンティティにする品目を選ぶ。上限を超えるときは、払い出せるもの (在庫あり) と、最近動いたものを優先する。
 * 同じ名前の品目は ID で 1 つに決められてしまうので渡さず、品名で探したときの「複数ある」の案内に任せる
 */
function pickDynamicItems(items, max = MAX_DYNAMIC_ENTITIES) {
  const counts = countBy(items, (item) => normalize(item.name));
  const time = (item) => Date.parse(item.updated_at ?? '') || 0;
  return items
    .filter((item) => normalize(item.name) !== '' && counts.get(normalize(item.name)) === 1)
    .sort((a, b) => Number(b.stock > 0) - Number(a.stock > 0) || time(b) - time(a))
    .slice(0, max);
}

/**
 * 対話モデルの ITEM_NAME の登録値を、渡した品目に置き換えたものを返す (元のモデルは変えない)
 * @param {object} model ja-JP.json の中身
 * @param {Array<{id:number,name:string}>} items
 */
function buildModel(model, items) {
  const result = structuredClone(model);
  const type = result.interactionModel?.languageModel?.types?.find((t) => t.name === ITEM_SLOT_TYPE);
  if (!type) {
    throw new Error(`${ITEM_SLOT_TYPE} is not defined in the interaction model`);
  }

  const keyOf = (item) => normalize(slotValue(item.name));
  const counts = countBy(items, keyOf);
  const seen = new Set();
  type.values = [];
  for (const item of items) {
    const key = keyOf(item);
    if (key === '' || seen.has(key)) continue;
    seen.add(key);
    const name = { value: slotValue(item.name) };
    // 同じ名前の品目が複数あるときは、ID を付けない (どれか 1 つに決めない)
    type.values.push(counts.get(key) === 1 ? { id: String(item.id), name } : { name });
  }
  if (type.values.length === 0) {
    throw new Error('no items to register');
  }
  return result;
}

module.exports = { MAX_DYNAMIC_ENTITIES, ITEM_SLOT_TYPE, slotValue, pickDynamicItems, buildModel };
