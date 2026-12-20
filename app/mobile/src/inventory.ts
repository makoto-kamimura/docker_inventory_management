// 在庫一覧・物品追加・分析の表示ロジック (UI 非依存)。
// app/web/src/lib/inventory.ts と app/mobile/src/inventory.ts は同一内容を保つこと。
// Web / モバイルで仕様がずれないよう、画面の振る舞いに関わる判定はここに集約する。

import type {
  AnalyticsGroup,
  AnalyticsMetric,
  AnalyticsPeriod,
  AnalyticsSeries,
  Category,
  CreateItemInput,
  Item,
  McpAccess,
  McpPermission,
  StorageLocation,
} from "./api";

export type Option<T> = { value: T; label: string };

export function errorMessage(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

export function formatYen(value: number): string {
  return `¥${Math.round(value).toLocaleString("ja-JP")}`;
}

export function formatChange(change: number): string {
  return change > 0 ? `+${change}` : String(change);
}

// --- 画面の見出しと説明 ------------------------------------------------------

export type Screen = "scan" | "list" | "item" | "category" | "group" | "storage" | "analytics" | "account";

export const SCREEN_INTRO: Record<Screen, { title: string; description: string }> = {
  scan: {
    title: "スキャン",
    description: "バーコードを読み取って、入庫・払い出し・物品の追加をすばやく行えます。",
  },
  list: {
    title: "在庫一覧",
    description: "補充モードはカテゴリごと、棚卸しモードは保管場所ごとに在庫を並べます。見出しを押すと中身が開きます。",
  },
  item: {
    title: "物品追加",
    description: "新しい物品を登録します。スキャンから来た場合はバーコードが自動で入ります。",
  },
  category: {
    title: "カテゴリ",
    description: "「食品」「日用品」など、物品の大きな分類です。在庫一覧の補充モードでは、カテゴリごとに色分けして並べます。",
  },
  group: {
    title: "グループ",
    description: "銘柄違いなど、同じ用途の物品をまとめます。全部が在庫切れになったときだけ「在庫切れ」に出ます。",
  },
  storage: {
    title: "保管場所",
    description: "「キッチン上の棚」など、物品を置いている場所です。在庫一覧の棚卸しモードで、保管場所ごとに並べて確かめられます。",
  },
  account: {
    title: "アカウント",
    description: "ログイン中の利用者と、共通のアカウント（SSO）でのログイン・AI との連携の設定です。",
  },
  analytics: {
    title: "分析",
    description: "在庫数や補充にかかった金額の移り変わりを、日毎・月毎のグラフで確認できます。",
  },
};

// --- 色分け ------------------------------------------------------------------

/**
 * カテゴリの色。DB には持たず、id から決める。
 * しおりカレンダーの 12 色を、隣り合う id が似た色にならない順に並べている。
 */
export const CATEGORY_COLORS = [
  "#3b82f6",
  "#f97316",
  "#10b981",
  "#ec4899",
  "#eab308",
  "#8b5cf6",
  "#ef4444",
  "#06b6d4",
  "#22c55e",
  "#6366f1",
  "#78716c",
  "#6b7280",
];

export function categoryColor(id: number): string {
  return CATEGORY_COLORS[Math.abs(id) % CATEGORY_COLORS.length];
}

// --- 日付 --------------------------------------------------------------------

/** "YYYY-MM-DD" (時刻付きでも可) をローカルタイムの日付として解釈する */
export function parseLocalDate(value: string): Date {
  const [y, m, d] = value.slice(0, 10).split("-").map(Number);
  return new Date(y, m - 1, d);
}

export function toLocalDateString(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${y}-${m}-${day}`;
}

export function startOfToday(): Date {
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  return today;
}

export function isExpired(expiresAt: string, today = startOfToday()): boolean {
  return parseLocalDate(expiresAt) < today;
}

// --- 在庫一覧 ----------------------------------------------------------------

export type ListFilter = "all" | "out_of_stock" | "expires_soon";
/** 在庫一覧の並べ方。category＝補充モード (カテゴリごと)、storage＝棚卸しモード (保管場所ごと) */
export type GroupBy = "category" | "storage";

export const LIST_FILTER_OPTIONS: Option<ListFilter>[] = [
  { value: "all", label: "すべて" },
  { value: "out_of_stock", label: "在庫切れ" },
  { value: "expires_soon", label: "期限 1ヶ月以内" },
];

export const GROUP_BY_OPTIONS: Option<GroupBy>[] = [
  { value: "category", label: "補充モード" },
  { value: "storage", label: "棚卸しモード" },
];

export const EMPTY_LIST_MESSAGE: Record<ListFilter, { title: string; description: string }> = {
  all: {
    title: "まだ物品がありません",
    description: "スキャンするか、物品追加タブから最初の物品を登録してください。",
  },
  out_of_stock: {
    title: "在庫切れの物品はありません",
    description: "在庫が 0 になった物品があると、ここに表示されます。",
  },
  expires_soon: {
    title: "期限が近い物品はありません",
    description: "期限が 1ヶ月以内 (期限切れを含む) の物品があると、ここに表示されます。",
  },
};

const EXPIRES_SOON_DAYS = 30;

function expiresSoonLimit(today: Date): Date {
  const limit = new Date(today);
  limit.setDate(today.getDate() + EXPIRES_SOON_DAYS);
  return limit;
}

/** 品目の状態。一覧のバッジの色分けに使う */
export type StockStatus = "out" | "expired" | "soon" | "ok";

export const STOCK_STATUS_LABEL: Record<Exclude<StockStatus, "ok">, string> = {
  out: "在庫切れ",
  expired: "期限切れ",
  soon: "期限間近",
};

/** 期限 (YYYY-MM-DD) の状態。期限切れ / 30 日以内 / それより先 */
export function expiryStatus(expiresAt: string, today = startOfToday()): "expired" | "soon" | "ok" {
  const date = parseLocalDate(expiresAt);
  if (date < today) return "expired";
  return date <= expiresSoonLimit(today) ? "soon" : "ok";
}

export function stockStatus(item: Item, today = startOfToday()): StockStatus {
  if (item.stock <= 0) return "out";
  if (item.nearest_expires_at == null) return "ok";
  return expiryStatus(item.nearest_expires_at, today);
}

/**
 * 一覧フィルタ。
 * - 在庫切れ: グループに属する品目は、グループ内の全品目が在庫0のときだけ表示する
 * - 期限 1ヶ月以内: 在庫の最も近い期限が 30 日以内 (期限切れを含む)
 */
export function filterItems(
  items: Item[],
  filter: ListFilter,
  today = startOfToday(),
): Item[] {
  if (filter === "out_of_stock") {
    const groupsInStock = new Set(
      items.filter((it) => it.group_id != null && it.stock > 0).map((it) => it.group_id),
    );
    return items.filter((it) =>
      it.group_id != null ? !groupsInStock.has(it.group_id) : it.stock <= 0,
    );
  }
  if (filter === "expires_soon") {
    const limit = expiresSoonLimit(today);
    return items.filter(
      (it) => it.nearest_expires_at != null && parseLocalDate(it.nearest_expires_at) <= limit,
    );
  }
  return items;
}

/**
 * 保管場所の説明を、空白 (全角の空白・改行を含む) で区切った段に分ける。
 * 「倉庫A 棚2 上段」→ ["倉庫A", "棚2", "上段"]。画面では段ごとに囲んで出す。
 */
export function locationSegments(description: string): string[] {
  const segments = description.split(/\s+/).filter(Boolean);
  return segments.length > 0 ? segments : [description];
}

/** 段を「›」でつないだ 1 行の表記。選択肢や確認の文など、文字だけで出すところに使う */
export function formatLocation(description: string): string {
  return locationSegments(description).join(" › ");
}

/**
 * color は補充モード (カテゴリごと) のときのカテゴリ色 (棚卸しモード・未設定は null)。
 * location は棚卸しモードの保管場所のセクション (title が保管場所の説明) のとき true
 */
export type ItemSection = {
  key: string;
  title: string;
  color: string | null;
  location: boolean;
  items: Item[];
};

/**
 * セクションの中の並び。棚卸しモードはカテゴリ → グループ、補充モードはグループの順にし、
 * 同じグループの中は API の順 (品目名順) のままにする。グループのない品目はグループのあとに置く。
 */
function sortSectionItems(items: Item[], groupBy: GroupBy, categories: Category[]): Item[] {
  const categoryRank = new Map(categories.map((c, i) => [c.id, i]));
  const rankOfCategory = (it: Item) => categoryRank.get(it.category_id) ?? categories.length;
  const compareGroup = (a: Item, b: Item) => {
    if (a.group_id === b.group_id) return 0;
    if (a.group_id == null) return 1;
    if (b.group_id == null) return -1;
    const byName = (a.group?.name ?? "").localeCompare(b.group?.name ?? "", "ja");
    return byName !== 0 ? byName : a.group_id - b.group_id;
  };
  return [...items].sort(
    (a, b) =>
      (groupBy === "storage" ? rankOfCategory(a) - rankOfCategory(b) : 0) || compareGroup(a, b),
  );
}

/**
 * 一覧を、補充モードならカテゴリ、棚卸しモードなら保管場所のセクションに分ける。
 * フィルタ中は該当品目のないセクションを省き、未設定の品目は末尾にまとめる。
 * セクションの中は sortSectionItems の順に並べる。
 */
export function buildSections(
  items: Item[],
  filter: ListFilter,
  groupBy: GroupBy,
  categories: Category[],
  storageLocations: StorageLocation[],
): ItemSection[] {
  const groups =
    groupBy === "category"
      ? categories.map((c) => ({ id: c.id, title: c.name }))
      : storageLocations.map((sl) => ({ id: sl.id, title: sl.description }));
  const groupIdOf = (it: Item) =>
    groupBy === "category" ? it.category_id : it.storage_location_id;

  const buckets = new Map<number, Item[]>(groups.map((g) => [g.id, []]));
  const orphan: Item[] = [];
  for (const it of filterItems(items, filter)) {
    const id = groupIdOf(it);
    const bucket = id != null ? buckets.get(id) : undefined;
    if (bucket) bucket.push(it);
    else orphan.push(it);
  }

  const sections = groups
    .map((g) => ({
      key: `${groupBy}-${g.id}`,
      title: g.title,
      color: groupBy === "category" ? categoryColor(g.id) : null,
      location: groupBy === "storage",
      items: sortSectionItems(buckets.get(g.id) ?? [], groupBy, categories),
    }))
    .filter((s) => filter === "all" || s.items.length > 0);
  if (orphan.length > 0) {
    sections.push({
      key: `${groupBy}-none`,
      title: groupBy === "category" ? "(カテゴリ未設定)" : "(保管場所未設定)",
      color: null,
      location: false,
      items: sortSectionItems(orphan, groupBy, categories),
    });
  }
  return sections;
}

/** 平均単価。未入力または 0 以下なら null (DECIMAL は文字列で返る) */
export function averageAmount(item: Item): number | null {
  if (item.avg_amount == null) return null;
  const value = Number(item.avg_amount);
  return value > 0 ? value : null;
}

// --- 物品追加 ----------------------------------------------------------------

/** 名前・バーコードから自動で選ぶ欄 (organize.ts の placeDraft) */
export type PlacementKey = "categoryId" | "groupId" | "storageLocationId";

export type ItemDraft = {
  name: string;
  categoryId: number | null;
  stock: string;
  groupId: number | null;
  storageLocationId: number | null;
  amount: string;
  expiresAt: string;
  // バーコードスキャンで未登録だったときに引き継ぐ
  barcode: string | null;
  // 利用者が自分で選んだ欄。名前やバーコードが変わっても、自動では変えない
  manual: Record<PlacementKey, boolean>;
  // 自動で選んだ欄の理由と、選ぶ前の値 (推定がなくなったら戻す)
  auto: Partial<Record<PlacementKey, { reason: string; previous: number | null }>>;
};

/** 空の入力。カテゴリは連続登録しやすいよう引き継ぐ */
export function emptyDraft(categoryId: number | null = null): ItemDraft {
  return {
    name: "",
    categoryId,
    stock: "0",
    groupId: null,
    storageLocationId: null,
    amount: "",
    expiresAt: "",
    barcode: null,
    manual: { categoryId: false, groupId: false, storageLocationId: false },
    auto: {},
  };
}

/** 未登録バーコードから物品追加へ進むときの入力 (在庫 1 から開始) */
export function draftFromBarcode(barcode: string, categoryId: number | null): ItemDraft {
  return { ...emptyDraft(categoryId), stock: "1", barcode };
}

export function draftStock(draft: ItemDraft): number {
  return Math.max(0, Math.floor(Number(draft.stock) || 0));
}

export function canSubmitDraft(draft: ItemDraft): boolean {
  return draft.name.trim() !== "" && draft.categoryId != null;
}

/** 単価・期限は初期在庫がある場合のみ送る */
export function draftToInput(draft: ItemDraft): CreateItemInput | null {
  if (!canSubmitDraft(draft) || draft.categoryId == null) return null;
  const stock = draftStock(draft);
  const expiresAt = draft.expiresAt.trim();
  return {
    name: draft.name.trim(),
    category_id: draft.categoryId,
    stock,
    barcode: draft.barcode,
    group_id: draft.groupId,
    storage_location_id: draft.storageLocationId,
    amount: stock > 0 ? parseAmount(draft.amount) : null,
    expires_at: stock > 0 && expiresAt !== "" ? expiresAt : null,
  };
}

/** 金額入力 (任意)。空なら null、数値でなければ NaN */
export function parseAmount(text: string): number | null {
  const trimmed = text.trim();
  return trimmed === "" ? null : Math.floor(Number(trimmed));
}

export function isValidAmount(amount: number | null): boolean {
  return amount == null || (Number.isFinite(amount) && amount >= 0);
}

// --- 分析 --------------------------------------------------------------------

export const ANALYTICS_METRIC_OPTIONS: Option<AnalyticsMetric>[] = [
  { value: "stock", label: "在庫数" },
  { value: "amount", label: "金額" },
];

export const ANALYTICS_PERIOD_OPTIONS: Option<AnalyticsPeriod>[] = [
  { value: "daily", label: "日毎" },
  { value: "monthly", label: "月毎" },
];

export const ANALYTICS_GROUP_OPTIONS: Option<AnalyticsGroup>[] = [
  { value: "total", label: "総合計" },
  { value: "category", label: "カテゴリ別" },
];

export const ANALYTICS_TITLE: Record<AnalyticsMetric, string> = {
  stock: "在庫数の推移",
  amount: "補充金額の推移",
};

export const ANALYTICS_DESCRIPTION: Record<AnalyticsMetric, string> = {
  stock: "各日 (各月) の終わり時点の在庫の合計です。",
  amount: "在庫切れからの補充や物品追加のときに入力した金額の合計です。",
};

export const SERIES_COLORS = [
  "#2563eb",
  "#16a34a",
  "#dc2626",
  "#d97706",
  "#9333ea",
  "#0891b2",
  "#db2777",
  "#65a30d",
  "#475569",
  "#ea580c",
];

export function seriesColor(index: number): string {
  return SERIES_COLORS[index % SERIES_COLORS.length];
}

export function formatMetricValue(value: number, metric: AnalyticsMetric): string {
  return metric === "amount" ? formatYen(value) : String(value);
}

/** daily: "YYYY-MM-DD" → "M/D"、monthly: "YYYY-MM" → "YY/M" */
export function formatBucketLabel(label: string, period: AnalyticsPeriod): string {
  const parts = label.split("-");
  if (period === "daily") {
    return parts.length === 3 ? `${Number(parts[1])}/${Number(parts[2])}` : label;
  }
  return parts.length === 2 ? `${parts[0].slice(2)}/${Number(parts[1])}` : label;
}

export type ChartScale = { min: number; max: number; ticks: number[] };

/** Y 軸の範囲と目盛り。値がすべて 0 以上なら下限を負にしない */
export function chartScale(series: AnalyticsSeries[], tickCount = 5): ChartScale {
  const values = series.flatMap((s) => s.values);
  let min = 0;
  let max = 1;
  if (values.length > 0) {
    const lo = Math.min(...values);
    const hi = Math.max(...values);
    if (lo === hi) {
      min = lo - 1;
      max = hi + 1;
    } else {
      const pad = (hi - lo) * 0.1;
      min = Math.floor(lo - pad);
      max = Math.ceil(hi + pad);
    }
    if (lo >= 0) min = Math.max(0, min);
  }
  const step = (max - min) / tickCount;
  const ticks = Array.from(
    new Set(Array.from({ length: tickCount + 1 }, (_, i) => Math.round(min + step * i) || 0)),
  );
  return { min, max, ticks };
}

// --- AI との連携 (MCP。README の 6.1 節・11.9 節) ----------------------------------------

export const MCP_DESCRIPTION =
  "AI アシスタント（Claude など）から、あなたの権限で ストクル を使えるようにします。AI の提供元に、ツールの結果（品目の名前・在庫・期限・履歴）が送られます。";

export const MCP_ACCESS_OPTIONS: Option<McpAccess>[] = [
  { value: "off", label: "オフ" },
  { value: "read", label: "読むだけ" },
  { value: "read_write", label: "読み書き" },
];

export const MCP_ACCESS_HINT: Record<McpAccess, string> = {
  off: "AI からは何もできません。",
  read: "品目や在庫・履歴を尋ねられます。在庫の増減や品目の追加はできません。",
  read_write: "尋ねるほか、話しかけて払い出し・補充・品目の追加ができます。削除はできません。",
};

export const MCP_PERMISSION_OPTIONS: Option<McpPermission>[] = [
  { value: "read", label: "読むだけ" },
  { value: "read_write", label: "読み書き" },
];

export const MCP_PERMISSION_LABEL: Record<McpPermission, string> = { read: "読むだけ", read_write: "読み書き" };

export const MCP_EXPIRES_OPTIONS: Option<number>[] = [
  { value: 30, label: "30 日" },
  { value: 90, label: "90 日" },
  { value: 365, label: "365 日" },
];

/** トークンの名前に使える長さ */
export const MCP_TOKEN_NAME_MAX = 50;

/** 作ったトークンで MCP クライアントにつなぐ例 */
export function mcpConnectExamples(endpoint: string, serverName: string, token: string): { label: string; text: string }[] {
  return [
    {
      label: "Claude Code",
      text: `claude mcp add --transport http ${serverName} ${endpoint} --header "Authorization: Bearer ${token}"`,
    },
    {
      label: "claude.ai のカスタムコネクタ",
      text: `URL: ${endpoint}\nリクエストヘッダー: Authorization: Bearer ${token}`,
    },
    { label: "n8n（MCP Client Tool）", text: `Endpoint: ${endpoint}\n認証: Bearer（${token}）` },
  ];
}

/** 履歴の更新者の横に付ける、操作の経路の印 */
export function historySourceLabel(source: string | null | undefined): string {
  if (source === "alexa") return "（Alexa）";
  if (source === "mcp") return "（AI）";
  return "";
}
