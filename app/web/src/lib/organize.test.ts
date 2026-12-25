import { describe, expect, it, vi } from "vitest";
import type { Item } from "./api";
import { emptyDraft } from "./inventory";
import { applyOrganize, commonName, nameSimilarity, organizeSuggestions, sameMaker, suggestPlacement, updateDraft } from "./organize";

let nextId = 1;
const item = (over: Partial<Item> = {}): Item => ({ id: nextId++, name: "品目", category_id: 1, stock: 1, ...over });
const categories = [{ id: 1, name: "食品" }, { id: 2, name: "日用品" }];
const none = { categories: [], groups: [] };

describe("似かた", () => {
  it("全角半角・カタカナ・記号の違いは、同じ名前とみなす", () => {
    expect(nameSimilarity("ティッシュ・ペーパー", "てぃっしゅぺーぱー")).toBe(1);
    expect(nameSimilarity("ＡＢＣ", "abc")).toBe(1);
    expect(nameSimilarity("牛乳", "洗剤")).toBe(0);
    expect(nameSimilarity("", "洗剤")).toBe(0);
  });

  it("メーカーは JAN コードの先頭で比べ、店舗ごとのコードは比べない", () => {
    expect(sameMaker("4901234567894", "4901234000009")).toBe(true);
    expect(sameMaker("4901234567894", "4909999000009")).toBe(false);
    expect(sameMaker("2001234567894", "2001234000009")).toBe(false);
    expect(sameMaker("4901234567894", null)).toBe(false);
  });
});

describe("物品追加の振り分け", () => {
  const items = [item({ name: "緑茶 500ml", category_id: 1, group_id: 7, storage_location_id: 3 })];

  it("似た名前の品目から推定し、理由を付ける", () => {
    const p = suggestPlacement(items, none, { name: "緑茶 600ml", barcode: null });
    expect(p).toMatchObject({ category: { id: 1 }, group: { id: 7 }, storage: { id: 3 } });
    expect(p.category?.reason).toContain("緑茶 500ml");
  });

  it("メーカーが同じだけでは、グループを決めない", () => {
    const made = [item({ name: "洗剤", barcode: "4901234000009", category_id: 2, group_id: 8 })];
    const p = suggestPlacement(made, none, { name: "歯みがき", barcode: "4901234567894" });
    expect(p.category?.id).toBe(2);
    expect(p.group).toBeNull();
  });

  it("候補が同点なら選ばない", () => {
    const tie = [item({ name: "緑茶", category_id: 1 }), item({ name: "緑茶", category_id: 2 })];
    expect(suggestPlacement(tie, none, { name: "緑茶", barcode: null }).category).toBeNull();
  });

  it("自分で選んだ欄は変えない。推定がなくなった欄は元に戻す", () => {
    let draft = updateDraft(emptyDraft(2), { storageLocationId: 9 }, items, none);
    draft = updateDraft(draft, { name: "緑茶 600ml" }, items, none);
    expect(draft).toMatchObject({ categoryId: 1, groupId: 7, storageLocationId: 9 });
    draft = updateDraft(draft, { name: "電池" }, items, none);
    expect(draft).toMatchObject({ categoryId: 2, groupId: null, storageLocationId: 9, auto: {} });
  });
});

describe("整理の提案", () => {
  it("グループの中でカテゴリが分かれていたら、多い方にそろえる", () => {
    const list = [
      item({ name: "A", category_id: 1, group_id: 7 }), item({ name: "B", category_id: 1, group_id: 7 }),
      item({ name: "C", category_id: 2, group_id: 7 }),
    ];
    const [s] = organizeSuggestions(list, categories, [{ id: 7, name: "お茶" }]);
    expect(s.key).toBe("group-category-7");
    expect(s.changes).toEqual([{ itemId: list[2].id, categoryId: 1 }]);
  });

  it("似た名前の品目に、新しいグループを提案する。1 つの品目は 1 つの提案にだけ入れる", () => {
    const list = [item({ name: "トイレットペーパー 12個" }), item({ name: "トイレットペーパー 18個" })];
    const s = organizeSuggestions(list, categories, []);
    expect(s).toHaveLength(1);
    expect(s[0]).toMatchObject({ newGroupName: "トイレットペーパー", changes: [{ groupId: "new" }, { groupId: "new" }] });
  });

  it("共通の名前から、前後の空白と数を除く", () => {
    expect(commonName(["トイレットペーパー 12個", "トイレットペーパー 18個"])).toBe("トイレットペーパー");
    expect(commonName(["米", "麦"])).toBeNull();
  });

  it("内容量だけが違う品目は、単位ではなく品名をグループ名にする", () => {
    const list = [item({ name: "緑茶 500ml" }), item({ name: "緑茶 600ml" })];
    const [s] = organizeSuggestions(list, categories, []);
    expect(s).toMatchObject({ title: "新しいグループ「緑茶」にまとめる", newGroupName: "緑茶" });
  });

  it("共通の名前から、単位の付いた数量を除く", () => {
    expect(commonName(["緑茶500ml", "緑茶600ml"])).toBe("緑茶");
    expect(commonName(["緑茶 １．５Ｌ", "緑茶 2.5L"])).toBe("緑茶");
    expect(commonName(["米 5kg", "米 10kg"])).toBeNull();
    expect(commonName(["ラップ 30cm×20m", "ラップ 22cm×50m"])).toBe("ラップ");
    expect(commonName(["トイレットペーパー 12ロール入り", "トイレットペーパー 18ロール入り"])).toBe("トイレットペーパー");
    expect(commonName(["マスク 3M 大", "マスク 3M 小"])).toBe("マスク 3M");
  });

  it("新しいグループを先に作り、その番号で品目を入れる", async () => {
    const api = {
      createItemGroup: vi.fn(async (name: string) => ({ id: 50, name })),
      setItemCategory: vi.fn(async () => {}),
      setItemGroup: vi.fn(async () => {}),
    };
    await applyOrganize(api, [{
      key: "k", title: "", reason: "", lines: [], newGroupName: "緑茶",
      changes: [{ itemId: 1, groupId: "new", categoryId: 2 }, { itemId: 2, groupId: 7 }],
    }]);
    expect(api.createItemGroup).toHaveBeenCalledWith("緑茶");
    expect(api.setItemCategory.mock.calls).toEqual([[1, 2]]);
    expect(api.setItemGroup.mock.calls).toEqual([[1, 50], [2, 7]]);
  });
});
