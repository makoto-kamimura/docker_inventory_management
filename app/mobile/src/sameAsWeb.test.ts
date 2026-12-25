import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const read = (path: string) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), "utf8");
/** 最初の export から後ろ (先頭の説明と、トークンの保存先の読み込みは違ってよい) */
const types = (source: string) => source.slice(source.indexOf("export type User"), source.indexOf("// --- 認証トークンの保持"));

// 表示の規則は Web とモバイルに同じ内容で置く決まり。片方だけ直したときに気づけるようにする。
// 計算そのもののテストは app/web/src/lib/ にある
describe("Web と同じ内容", () => {
  it.each(["inventory.ts", "organize.ts"])("%s", (name) => {
    expect(read(`./${name}`)).toBe(read(`../../web/src/lib/${name}`));
  });

  it("api.ts の型", () => {
    expect(types(read("./api.ts")).length).toBeGreaterThan(1000);
    expect(types(read("./api.ts"))).toBe(types(read("../../web/src/lib/api.ts")));
  });
});
