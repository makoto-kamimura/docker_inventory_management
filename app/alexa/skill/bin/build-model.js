'use strict';

// 登録済みの品名をすべて入れた対話モデルを作る。
//   node bin/build-model.js < interaction-model/ja-JP.json > ja-JP.local.json
// 品目は API (API_BASE_URL / API_TOKEN) から読む。出力には実際の品名が入るので、git に入れない

const { createApi } = require('../lib/api');
const { buildModel, ITEM_SLOT_TYPE } = require('../lib/entities');

async function main() {
  let text = '';
  for await (const chunk of process.stdin.setEncoding('utf8')) text += chunk;

  const api = createApi({ baseURL: process.env.API_BASE_URL, token: process.env.API_TOKEN, timeout: 30000 });
  const items = await api.listItems();
  const model = buildModel(JSON.parse(text), items);
  const { values } = model.interactionModel.languageModel.types.find((t) => t.name === ITEM_SLOT_TYPE);

  process.stdout.write(`${JSON.stringify(model, null, 2)}\n`);
  console.error(`${items.length} items -> ${values.length} slot values`);
}

main().catch((err) => {
  // axios のエラーは要求のヘッダー (トークン) を含むので、そのまま出さない
  console.error('failed:', err.response?.status ?? err.message);
  process.exitCode = 1;
});
