import { describe, expect, it } from "vitest";
import type { Category, Item } from "./api";
import {
  averageAmount, buildSections, canSubmitDraft, chartScale, draftFromBarcode, draftToInput, emptyDraft, expiryStatus, filterItems,
  formatBucketLabel, formatLocation, isValidAmount, parseAmount, stockStatus,
} from "./inventory";

const today = new Date(2026, 11, 25);
let nextId = 1;
const item = (over: Partial<Item> = {}): Item => ({ id: nextId++, name: "品目", category_id: 1, stock: 1, ...over });
const names = (items: Item[]) => items.map((i) => i.name);

describe("在庫と期限の状態", () => {
  it("期限は、当日までは使える。30 日後までを「期限間近」にする", () => {
    expect(expiryStatus("2026-12-24", today)).toBe("expired");
    expect(expiryStatus("2026-12-25", today)).toBe("soon");
    expect(expiryStatus("2027-01-24", today)).toBe("soon");
    expect(expiryStatus("2027-01-25", today)).toBe("ok");
  });

  it("在庫が 0 なら、期限より「在庫切れ」を優先する", () => {
    expect(stockStatus(item({ stock: 0, nearest_expires_at: "2026-01-01" }), today)).toBe("out");
    expect(stockStatus(item({ nearest_expires_at: null }), today)).toBe("ok");
  });
});

describe("filterItems", () => {
  it("在庫切れ: グループの品目は、全部が 0 のときだけ出す", () => {
    const items = [
      item({ name: "単品", stock: 0 }),
      item({ name: "残りあり A", stock: 0, group_id: 1 }), item({ name: "残りあり B", stock: 2, group_id: 1 }),
      item({ name: "全部なし A", stock: 0, group_id: 2 }), item({ name: "全部なし B", stock: 0, group_id: 2 }),
    ];
    expect(names(filterItems(items, "out_of_stock", today))).toEqual(["単品", "全部なし A", "全部なし B"]);
  });

  it("期限 1 ヶ月以内: 期限切れも含め、期限のないものは出さない", () => {
    const items = [
      item({ name: "切れ", nearest_expires_at: "2026-12-01" }), item({ name: "近い", nearest_expires_at: "2027-01-10" }),
      item({ name: "先", nearest_expires_at: "2027-06-01" }), item({ name: "なし" }),
    ];
    expect(names(filterItems(items, "expires_soon", today))).toEqual(["切れ", "近い"]);
  });
});

describe("buildSections", () => {
  const categories: Category[] = [{ id: 1, name: "食品" }, { id: 2, name: "日用品" }];
  const storage = [{ id: 10, description: "台所 棚" }];

  it("補充モード: 空のカテゴリも出し、未設定は末尾にまとめる", () => {
    const s = buildSections([item({ category_id: 1 }), item({ category_id: 99 })], "all", "category", categories, storage);
    expect(s.map((x) => [x.title, x.items.length])).toEqual([["食品", 1], ["日用品", 0], ["(カテゴリ未設定)", 1]]);
  });

  it("絞り込み中は、該当のないセクションを省く", () => {
    const s = buildSections([item({ category_id: 2, stock: 0 })], "out_of_stock", "category", categories, storage);
    expect(s.map((x) => x.title)).toEqual(["日用品"]);
  });

  it("棚卸しモード: カテゴリ → グループの順に並べ、グループなしは後ろに置く", () => {
    const s = buildSections([
      item({ name: "洗剤", category_id: 2, storage_location_id: 10 }),
      item({ name: "米", category_id: 1, storage_location_id: 10 }),
      item({ name: "麦茶", category_id: 1, storage_location_id: 10, group_id: 5, group: { id: 5, name: "お茶" } }),
    ], "all", "storage", categories, storage);
    expect(s).toHaveLength(1);
    expect(s[0].location).toBe(true);
    expect(names(s[0].items)).toEqual(["麦茶", "米", "洗剤"]);
  });
});

describe("物品追加の入力", () => {
  it("名前とカテゴリがそろうまで登録できない", () => {
    expect(canSubmitDraft({ ...emptyDraft(1), name: "  " })).toBe(false);
    expect(draftToInput({ ...emptyDraft(null), name: "米" })).toBeNull();
  });

  it("単価と期限は、初期の在庫があるときだけ送る", () => {
    const draft = { ...draftFromBarcode("4901234567894", 1), name: " 米 ", amount: "1200", expiresAt: "2027-01-01" };
    expect(draftToInput(draft)).toMatchObject({ name: "米", stock: 1, barcode: "4901234567894", amount: 1200, expires_at: "2027-01-01" });
    expect(draftToInput({ ...draft, stock: "0" })).toMatchObject({ stock: 0, amount: null, expires_at: null });
  });

  it("金額は、空なら未入力、数でなければ不正", () => {
    expect(parseAmount(" ")).toBeNull();
    expect(isValidAmount(parseAmount(""))).toBe(true);
    expect(isValidAmount(parseAmount("abc"))).toBe(false);
    expect(isValidAmount(parseAmount("-1"))).toBe(false);
  });
});

describe("表示", () => {
  it("平均単価は、文字列で届いても数にする。0 以下は出さない", () => {
    expect(averageAmount(item({ avg_amount: "128.5" }))).toBe(128.5);
    expect(averageAmount(item({ avg_amount: 0 }))).toBeNull();
    expect(averageAmount(item())).toBeNull();
  });

  it("保管場所は、空白 (全角も) で段に分けて出す", () => {
    expect(formatLocation("倉庫A　棚2 上段")).toBe("倉庫A › 棚2 › 上段");
  });

  it("グラフの軸: 値が 0 以上なら負の目盛りを出さない", () => {
    expect(chartScale([{ name: "a", values: [0, 100] }]).min).toBe(0);
    expect(chartScale([{ name: "a", values: [0, 0] }]).min).toBe(0);
    expect(chartScale([])).toMatchObject({ min: 0, max: 1 });
    expect(formatBucketLabel("2026-12-05", "daily")).toBe("12/5");
    expect(formatBucketLabel("2026-12", "monthly")).toBe("26/12");
  });
});
