// 品目の振り分け (カテゴリ・グループ・保管場所) を、登録済みの品目から推定する (AI は使わない)。
// app/web/src/lib/organize.ts と app/mobile/src/organize.ts は同一内容を保つこと。
//
// 手がかりは 2 つ。
// - メーカー: JAN コードの先頭 (EAN-13 は 7 桁、EAN-8 は 6 桁) が同じなら、同じメーカーの品目とみなす
// - 名前: 表記をそろえたうえで、2 文字ずつの組の重なり (Dice 係数) で似かたを測る

import type { Category, Item, ItemGroup } from "./api";
import type { ItemDraft, PlacementKey } from "./inventory";

// --- 似かた ------------------------------------------------------------------

/** これ以上なら「名前が似ている」とみなす */
export const NAME_SIMILAR = 0.5;
/** グループに入れる・新しいグループを作る提案に使う、より強い似かた */
const NAME_GROUP = 0.6;

const PUNCTUATION = /[\s・、。,.\-_/\\()（）「」『』【】[\]{}<>＜＞#＃!！?？:：;；'"“”‘’~〜*＊+＋&＆|｜]/g;

/** 比べるための表記: 全角半角 (NFKC)・大文字小文字・カタカナ / ひらがなをそろえ、空白と記号を除く */
export function normalizeName(name: string): string {
  return profile(name).key;
}

type NameProfile = { key: string; grams: Map<string, number>; size: number };

// 整理の提案では品目どうしを総当たりで比べるので、名前ごとに表記と 2 文字の組を覚えておく
const profiles = new Map<string, NameProfile>();

function profile(name: string): NameProfile {
  const cached = profiles.get(name);
  if (cached) return cached;
  const nfkc = typeof name.normalize === "function" ? name.normalize("NFKC") : name;
  const key = nfkc
    .toLowerCase()
    .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60))
    .replace(PUNCTUATION, "");
  const grams = new Map<string, number>();
  const list = key.length < 2 ? (key ? [key] : []) : [];
  for (let i = 0; i < key.length - 1; i++) list.push(key.slice(i, i + 2));
  for (const g of list) grams.set(g, (grams.get(g) ?? 0) + 1);
  const result = { key, grams, size: list.length };
  if (profiles.size > 5000) profiles.clear();
  profiles.set(name, result);
  return result;
}

/** 名前の似かた (0〜1)。2 文字ずつの組の重なり (Dice 係数)。同じ表記なら 1 */
export function nameSimilarity(a: string, b: string): number {
  const x = profile(a);
  const y = profile(b);
  if (!x.key || !y.key) return 0;
  if (x.key === y.key) return 1;
  let overlap = 0;
  for (const [g, n] of x.grams) overlap += Math.min(n, y.grams.get(g) ?? 0);
  return (2 * overlap) / (x.size + y.size);
}

/**
 * JAN コードのメーカーの部分が同じか。EAN-13 は先頭 7 桁、EAN-8 は先頭 6 桁 (国 2 桁 + メーカー) を比べる。
 * 2 で始まるコードは店舗ごとのコードなので比べない
 */
export function sameMaker(a: string | null | undefined, b: string | null | undefined): boolean {
  if (!a || !b || a.length !== b.length || !/^\d+$/.test(a) || !/^\d+$/.test(b)) return false;
  if (a.startsWith("2")) return false;
  if (a.length === 13) return a.slice(0, 7) === b.slice(0, 7);
  if (a.length === 8) return a.slice(0, 6) === b.slice(0, 6);
  return false;
}

// --- 新しい品目の振り分け (物品追加) -----------------------------------------

type Evidence = { item: Item; maker: boolean; similarity: number };

/** 推定の結果。reason は画面に出す理由 (例: 同じメーカーの「〇〇」) */
export type PlacementHint = { id: number; score: number; reason: string };
export type Placement = {
  category: PlacementHint | null;
  group: PlacementHint | null;
  storage: PlacementHint | null;
};

/** 名前の手がかりに使うマスタ。品目の名前がカテゴリ名・グループ名を含むかを見る */
export type Masters = { categories: Category[]; groups: ItemGroup[] };

function collectEvidence(
  items: Item[],
  target: { name: string; barcode: string | null },
  excludeId?: number,
): Evidence[] {
  const out: Evidence[] = [];
  for (const item of items) {
    if (item.id === excludeId) continue;
    const maker = sameMaker(target.barcode, item.barcode);
    const similarity = target.name.trim() ? nameSimilarity(target.name, item.name) : 0;
    if (maker || similarity >= NAME_SIMILAR) out.push({ item, maker, similarity });
  }
  return out;
}

function describe(e: Evidence): string {
  const similar = e.similarity >= NAME_SIMILAR;
  const prefix = e.maker && similar ? "同じメーカーで名前も似ている" : e.maker ? "同じメーカーの" : "名前が似ている";
  return `${prefix}「${e.item.name}」`;
}

/** 名前がマスタの名前 (2 文字以上) を含むか。含むもののうち、いちばん長い名前のもの */
function containedMaster(name: string, masters: { id: number; name: string }[]): { id: number; name: string } | null {
  const target = normalizeName(name);
  let best: { id: number; name: string } | null = null;
  for (const m of masters) {
    const key = normalizeName(m.name);
    if (key.length >= 2 && target.includes(key) && (!best || key.length > normalizeName(best.name).length)) best = m;
  }
  return best;
}

/**
 * 根拠ごとの重みを id ごとに足し、いちばん重い id を選ぶ。2 番目と同点なら選ばない。
 * named は名前がマスタ名を含むときの手がかり (重み 2)
 */
function vote(
  evidence: Evidence[],
  idOf: (item: Item) => number | null | undefined,
  weightOf: (e: Evidence) => number,
  threshold: number,
  named: { id: number; reason: string } | null = null,
): PlacementHint | null {
  const totals = new Map<number, { score: number; reasons: { w: number; text: string }[] }>();
  const add = (id: number, w: number, text: string) => {
    const t = totals.get(id) ?? { score: 0, reasons: [] };
    t.score += w;
    t.reasons.push({ w, text });
    totals.set(id, t);
  };
  if (named) add(named.id, 2, named.reason);
  for (const e of evidence) {
    const id = idOf(e.item);
    const w = weightOf(e);
    if (id != null && w > 0) add(id, w, describe(e));
  }
  const ranked = [...totals.entries()].sort((a, b) => b[1].score - a[1].score);
  if (ranked.length === 0) return null;
  const [id, best] = ranked[0];
  if (best.score < threshold || (ranked[1] && ranked[1][1].score === best.score)) return null;
  const top = best.reasons.sort((a, b) => b.w - a.w).slice(0, 2);
  return { id, score: best.score, reason: top.map((r) => r.text).join("・") };
}

const placementWeight = (e: Evidence) => (e.maker ? 1 : 0) + (e.similarity >= NAME_SIMILAR ? e.similarity * 2 : 0);
// 名前が似ていることを必須にする重み (グループは「同じ用途の物」のまとまりなので、メーカーだけでは決めない)
const nameWeight = (e: Evidence) => (e.similarity >= NAME_SIMILAR ? e.similarity * 2 + (e.maker ? 0.5 : 0) : 0);

/** 名前とバーコードから、登録済みの品目とマスタの名前をもとに、カテゴリ・グループ・保管場所を推定する */
export function suggestPlacement(
  items: Item[],
  masters: Masters,
  target: { name: string; barcode: string | null },
  excludeId?: number,
): Placement {
  const evidence = collectEvidence(items, target, excludeId);
  const category = containedMaster(target.name, masters.categories);
  const group = containedMaster(target.name, masters.groups);
  return {
    category: vote(evidence, (it) => it.category_id, placementWeight, 1, category && {
      id: category.id,
      reason: `カテゴリ名「${category.name}」を含む`,
    }),
    group: vote(evidence, (it) => it.group_id, nameWeight, 1.2, group && {
      id: group.id,
      reason: `グループ名「${group.name}」を含む`,
    }),
    storage: vote(evidence, (it) => it.storage_location_id, placementWeight, 1),
  };
}

const PLACEMENT_KEYS: PlacementKey[] = ["categoryId", "groupId", "storageLocationId"];

/**
 * 物品追加の入力に、推定したカテゴリ・グループ・保管場所を入れる。
 * 自分で選んだ欄は変えない。推定がなくなった欄は、自動で選ぶ前の値に戻す
 */
export function placeDraft(draft: ItemDraft, items: Item[], masters: Masters): ItemDraft {
  const placement = suggestPlacement(items, masters, { name: draft.name, barcode: draft.barcode });
  const hints: Record<PlacementKey, PlacementHint | null> = {
    categoryId: placement.category,
    groupId: placement.group,
    storageLocationId: placement.storage,
  };
  const next: ItemDraft = { ...draft, auto: { ...draft.auto } };
  for (const key of PLACEMENT_KEYS) {
    if (draft.manual[key]) continue;
    const hint = hints[key];
    const before = next.auto[key];
    if (hint) {
      next[key] = hint.id;
      next.auto[key] = { reason: hint.reason, previous: before ? before.previous : draft[key] };
    } else if (before) {
      next[key] = before.previous;
      delete next.auto[key];
    }
  }
  return next;
}

/** 物品追加の入力の変更。選んだ欄は「自分で選んだ」にし、名前・バーコードが変わったら推定し直す */
export function updateDraft(
  draft: ItemDraft,
  patch: Partial<ItemDraft>,
  items: Item[],
  masters: Masters,
): ItemDraft {
  const next: ItemDraft = { ...draft, ...patch, manual: { ...draft.manual }, auto: { ...draft.auto } };
  for (const key of PLACEMENT_KEYS) {
    if (!(key in patch)) continue;
    next.manual[key] = true;
    delete next.auto[key];
  }
  return "name" in patch || "barcode" in patch ? placeDraft(next, items, masters) : next;
}

// --- 整理の提案 (登録済みの品目) ---------------------------------------------

/** 1 件の変更。groupId が "new" なら、提案の newGroupName で作ったグループに入れる */
export type OrganizeChange = { itemId: number; categoryId?: number; groupId?: number | "new" };

export type OrganizeSuggestion = {
  key: string;
  title: string;
  reason: string;
  /** 画面に出す変更の内容 (品目ごと) */
  lines: string[];
  newGroupName?: string;
  changes: OrganizeChange[];
};

// 内容量・入り数 (500ml、1.5L、12個、8ロール入り など)。大文字の M・G はメーカー名などに使うので単位にしない
const QUANTITY = /\d+(?:[.,]\d+)*\s*(?:(?:[mM][lL]|[kK]g|mg|cc|cm|mm|[gmlL])(?![a-zA-Z])|個|本|枚|袋|箱|缶|巻|錠|包|組|ロール|パック|セット)(?:入り|入)?/g;

/** 2 つ以上の名前に共通する、いちばん長い部分 (数量と前後の空白・記号を除いて 2 文字以上) */
export function commonName(names: string[]): string | null {
  const norm = names.map((n) =>
    (typeof n.normalize === "function" ? n.normalize("NFKC") : n).replace(QUANTITY, " ").replace(/\s+/g, " "),
  );
  const [first, ...rest] = norm;
  for (let len = first.length; len >= 2; len--) {
    for (let i = 0; i + len <= first.length; i++) {
      const sub = first.slice(i, i + len);
      if (!rest.every((n) => n.includes(sub))) continue;
      const trimmed = sub.replace(/^[\s\d・、,.\-_/()（）]+|[\s\d・、,.\-_/()（）x×]+$/g, "");
      if (trimmed.length >= 2) return trimmed;
    }
  }
  return null;
}

/** 多い方の値。同数でいちばんが決まらなければ null */
function majority(ids: number[]): number | null {
  const counts = new Map<number, number>();
  for (const id of ids) counts.set(id, (counts.get(id) ?? 0) + 1);
  const ranked = [...counts.entries()].sort((a, b) => b[1] - a[1]);
  if (ranked.length === 0 || (ranked[1] && ranked[1][1] === ranked[0][1])) return null;
  return ranked[0][0];
}

/**
 * 登録済みの品目を見て、整理の提案を作る。1 つの品目は 1 つの提案にだけ入れる。
 * 1. グループの中でカテゴリが分かれている → 多い方のカテゴリにそろえる
 * 2. グループに入っていない品目の名前が、あるグループの品目と似ている → そのグループに入れる
 * 3. グループに入っていない品目どうしの名前が似ている → 共通の名前で新しいグループを作ってまとめる
 * 4. 同じメーカー・似た名前の品目の多くと、カテゴリが違う → そのカテゴリに移す
 */
export function organizeSuggestions(
  items: Item[],
  categories: Category[],
  groups: ItemGroup[],
): OrganizeSuggestion[] {
  const categoryName = new Map(categories.map((c) => [c.id, c.name]));
  const catLabel = (id: number) => `「${categoryName.get(id) ?? "?"}」`;
  const used = new Set<number>();
  const out: OrganizeSuggestion[] = [];

  // 1. グループの中のカテゴリをそろえる
  const members = new Map<number, Item[]>();
  for (const it of items) {
    if (it.group_id == null) continue;
    members.set(it.group_id, [...(members.get(it.group_id) ?? []), it]);
  }
  for (const group of groups) {
    const list = members.get(group.id) ?? [];
    const target = majority(list.map((it) => it.category_id));
    if (target == null) continue;
    const moving = list.filter((it) => it.category_id !== target);
    if (moving.length === 0) continue;
    moving.forEach((it) => used.add(it.id));
    out.push({
      key: `group-category-${group.id}`,
      title: `グループ「${group.name}」のカテゴリをそろえる`,
      reason: `グループの ${list.length} 件のうち ${list.length - moving.length} 件が${catLabel(target)}です`,
      lines: moving.map((it) => `${it.name}：${catLabel(it.category_id)} → ${catLabel(target)}`),
      changes: moving.map((it) => ({ itemId: it.id, categoryId: target })),
    });
  }

  // 2. グループの名前を含む品目、またはグループの品目と名前もグループ名も似ている品目を、そのグループに入れる
  const ungrouped = items.filter((it) => it.group_id == null && !used.has(it.id));
  const joins = new Map<number, { item: Item; why: string }[]>();
  for (const it of ungrouped) {
    const named = containedMaster(it.name, groups);
    let pick: { groupId: number; why: string } | null = named
      ? { groupId: named.id, why: `グループ名「${named.name}」を含む` }
      : null;
    if (!pick) {
      let best = 0;
      for (const group of groups) {
        if (nameSimilarity(it.name, group.name) < NAME_SIMILAR) continue;
        for (const m of members.get(group.id) ?? []) {
          const sim = nameSimilarity(it.name, m.name);
          if (sim >= NAME_GROUP && sim > best) {
            best = sim;
            pick = { groupId: group.id, why: `「${m.name}」と似ている` };
          }
        }
      }
    }
    if (pick) joins.set(pick.groupId, [...(joins.get(pick.groupId) ?? []), { item: it, why: pick.why }]);
  }
  for (const group of groups) {
    const list = joins.get(group.id);
    if (!list) continue;
    const target = majority((members.get(group.id) ?? []).map((it) => it.category_id));
    list.forEach(({ item }) => used.add(item.id));
    out.push({
      key: `join-group-${group.id}`,
      title: `グループ「${group.name}」に入れる`,
      reason: "グループの名前や品目と、名前が似ています",
      lines: list.map(({ item, why }) => {
        const move = target != null && item.category_id !== target ? `（カテゴリも${catLabel(target)}へ）` : "";
        return `${item.name}（${why}）${move}`;
      }),
      changes: list.map(({ item }) => ({
        itemId: item.id,
        groupId: group.id,
        ...(target != null && item.category_id !== target ? { categoryId: target } : {}),
      })),
    });
  }

  // 3. グループのない品目どうしで、新しいグループを作る
  const rest = ungrouped.filter((it) => !used.has(it.id));
  const parent = new Map(rest.map((it) => [it.id, it.id]));
  const find = (id: number): number => {
    const p = parent.get(id)!;
    if (p === id) return id;
    const root = find(p);
    parent.set(id, root);
    return root;
  };
  for (let i = 0; i < rest.length; i++) {
    for (let j = i + 1; j < rest.length; j++) {
      if (nameSimilarity(rest[i].name, rest[j].name) >= NAME_GROUP) parent.set(find(rest[i].id), find(rest[j].id));
    }
  }
  const clusters = new Map<number, Item[]>();
  for (const it of rest) clusters.set(find(it.id), [...(clusters.get(find(it.id)) ?? []), it]);
  const groupNames = new Set(groups.map((g) => normalizeName(g.name)));
  for (const list of clusters.values()) {
    if (list.length < 2) continue;
    const name = commonName(list.map((it) => it.name));
    if (!name || groupNames.has(normalizeName(name))) continue;
    const target = majority(list.map((it) => it.category_id));
    list.forEach((it) => used.add(it.id));
    out.push({
      key: `new-group-${list.map((it) => it.id).join("-")}`,
      title: `新しいグループ「${name}」にまとめる`,
      reason: "グループに入っていない品目どうしで、名前が似ています",
      lines: list.map((it) => {
        const move = target != null && it.category_id !== target ? `（カテゴリも${catLabel(target)}へ）` : "";
        return `${it.name}${move}`;
      }),
      newGroupName: name,
      changes: list.map((it) => ({
        itemId: it.id,
        groupId: "new" as const,
        ...(target != null && it.category_id !== target ? { categoryId: target } : {}),
      })),
    });
  }

  // 4. 名前の似た品目の多くとカテゴリが違う品目。1〜3 を当てはめたあとの状態で比べ、メーカーだけでは決めない。
  //    グループに入っている品目は、グループの多い方のカテゴリと同じなら動かさない
  const planned = new Map<number, number>();
  for (const sug of out) for (const c of sug.changes) if (c.categoryId != null) planned.set(c.itemId, c.categoryId);
  const after = items.map((it) => (planned.has(it.id) ? { ...it, category_id: planned.get(it.id)! } : it));
  for (const it of after) {
    if (used.has(it.id)) continue;
    const evidence = collectEvidence(after, { name: it.name, barcode: it.barcode ?? null }, it.id);
    const hint = vote(evidence, (x) => x.category_id, nameWeight, 2);
    if (!hint || hint.id === it.category_id) continue;
    if (it.group_id != null && majority((members.get(it.group_id) ?? []).map((m) => planned.get(m.id) ?? m.category_id)) === it.category_id) continue;
    out.push({
      key: `category-${it.id}`,
      title: `「${it.name}」のカテゴリを移す`,
      reason: hint.reason,
      lines: [`${it.name}：${catLabel(it.category_id)} → ${catLabel(hint.id)}`],
      changes: [{ itemId: it.id, categoryId: hint.id }],
    });
  }

  return out;
}

/** 提案を当てはめるのに使う API (Web とモバイルの api.ts の一部) */
export type OrganizeApi = {
  createItemGroup: (name: string) => Promise<ItemGroup>;
  setItemCategory: (id: number, categoryId: number) => Promise<unknown>;
  setItemGroup: (id: number, groupId: number | null) => Promise<unknown>;
};

/** 提案を順に当てはめる。新しいグループは先に作り、その id で品目を入れる */
export async function applyOrganize(api: OrganizeApi, suggestions: OrganizeSuggestion[]): Promise<void> {
  for (const suggestion of suggestions) {
    const created = suggestion.newGroupName ? await api.createItemGroup(suggestion.newGroupName) : null;
    for (const change of suggestion.changes) {
      if (change.categoryId != null) await api.setItemCategory(change.itemId, change.categoryId);
      if (change.groupId === "new") {
        if (created) await api.setItemGroup(change.itemId, created.id);
      } else if (change.groupId != null) {
        await api.setItemGroup(change.itemId, change.groupId);
      }
    }
  }
}
