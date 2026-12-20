// API クライアント。app/web/src/lib/api.ts とは「認証トークンの保持」部分以外を同一に保つこと。

import { KEYS, getItem, setItem } from "./storage";

const BASE_URL =
  process.env.EXPO_PUBLIC_API_BASE_URL ?? "http://localhost:8000";

export type User = {
  id: number;
  name: string;
  email: string;
  tenant: string;
};

export type Category = {
  id: number;
  name: string;
  created_at?: string;
  updated_at?: string;
};

export type ItemGroup = {
  id: number;
  name: string;
  items_count?: number;
  created_at?: string;
  updated_at?: string;
};

export type StorageLocation = {
  id: number;
  description: string;
  created_at?: string;
  updated_at?: string;
};

export type Item = {
  id: number;
  name: string;
  category_id: number;
  group_id?: number | null;
  storage_location_id?: number | null;
  stock: number;
  barcode?: string | null;
  // 過去に単価入力のある履歴の平均金額 (円)。一度も入力がなければ null。
  // MySQL の DECIMAL は文字列で返るため number | string の両方を許容する。
  avg_amount?: number | string | null;
  nearest_expires_at?: string | null;
  created_at?: string;
  updated_at?: string;
  category?: Category;
  group?: ItemGroup | null;
  storage_location?: StorageLocation | null;
};

export type CreateItemInput = {
  name: string;
  category_id: number;
  stock: number;
  barcode?: string | null;
  group_id?: number | null;
  storage_location_id?: number | null;
  amount?: number | null;
  expires_at?: string | null;
};

export type ItemHistory = {
  id: number;
  item_id: number;
  user_id?: number | null;
  change: number;
  amount?: number | null;
  expires_at?: string | null;
  changed_at: string;
  created_at?: string;
  updated_at?: string;
  user?: { id: number; name: string } | null;
  /** 操作の経路。Alexa からの増減なら "alexa"、AI (MCP) からなら "mcp"、Web / モバイルは null */
  source?: string | null;
};

export type Inventory = {
  items: Item[];
  categories: Category[];
  storageLocations: StorageLocation[];
  itemGroups: ItemGroup[];
};

export type AnalyticsPeriod = "daily" | "monthly";
export type AnalyticsGroup = "total" | "category";
export type AnalyticsMetric = "stock" | "amount";

export type AnalyticsQuery = {
  period: AnalyticsPeriod;
  group: AnalyticsGroup;
  metric: AnalyticsMetric;
};

export type AnalyticsSeries = {
  name: string;
  values: number[];
};

export type AnalyticsTimeseries = {
  labels: string[]; // daily: "YYYY-MM-DD", monthly: "YYYY-MM"
  series: AnalyticsSeries[];
};

export type SsoIdentities = {
  sso_enabled: boolean;
  sso_name: string | null;
  can_link: boolean;
  identities: { provider: string; email: string | null; created_at: string; last_login_at: string | null }[];
  sso_only: boolean;
  login_method: "pwd" | "sso";
};

// --- AI との連携 (MCP。README の 6.1 節・11.9 節) ---
export type McpAccess = "off" | "read" | "read_write";
export type McpPermission = "read" | "read_write";

export type McpToken = {
  id: number;
  name: string;
  permission: McpPermission;
  created_at: string;
  last_used_at: string | null;
  expires_at: string;
  expired: boolean;
};

export type McpCall = {
  id: number;
  created_at: string;
  tool: string;
  title: string;
  ok: boolean;
  error_code: string | null;
};

export type McpSettings =
  | { enabled: false }
  | {
      enabled: true;
      /** デモ用のアカウントでは false */
      available: boolean;
      access: McpAccess;
      endpoint: string;
      server_name: string;
      /** 認証サーバーのアカウントでの接続 (OAuth) を受け付けるか */
      oauth: boolean;
      tokens: McpToken[];
      calls: McpCall[];
    };

// --- 認証トークンの保持 (SecureStore。起動時に restoreToken で読み込む) ------

let authToken: string | null = null;

export function getToken(): string | null {
  return authToken;
}

// 保存済みトークンをメモリに読み込む (起動時に1回呼ぶ)
export async function restoreToken(): Promise<string | null> {
  authToken = await getItem(KEYS.token);
  return authToken;
}

// 保存の失敗でログイン操作自体は失敗させない (次回起動時に再ログインになるだけ)
function persistToken(token: string | null): void {
  setItem(KEYS.token, token).catch(() => {});
}

export function setToken(token: string): void {
  authToken = token;
  persistToken(token);
}

function clearToken(): void {
  authToken = null;
  persistToken(null);
}

// --- 以下 Web / モバイル共通 -------------------------------------------------

// 401 を受けたときに UI 側へ通知してログイン画面へ戻すためのハンドラ
let onUnauthorized: (() => void) | null = null;
export function setUnauthorizedHandler(handler: (() => void) | null): void {
  onUnauthorized = handler;
}

// 401 のみ共通処理し、それ以外のステータスの扱いは呼び出し側に委ねる
async function send(path: string, init?: RequestInit): Promise<Response> {
  const token = getToken();
  const res = await fetch(`${BASE_URL}${path}`, {
    ...init,
    headers: {
      Accept: "application/json",
      ...(init?.body ? { "Content-Type": "application/json" } : {}),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...init?.headers,
    },
  });

  if (res.status === 401) {
    clearToken();
    onUnauthorized?.();
    throw new Error("認証が切れました。再度ログインしてください。");
  }
  return res;
}

async function errorFrom(res: Response): Promise<Error> {
  let message = `${res.status} ${res.statusText}`;
  try {
    const data = (await res.json()) as {
      message?: string;
      error?: string;
      errors?: Record<string, string[]>;
    };
    message =
      (data.errors && Object.values(data.errors)[0]?.[0]) ??
      data.message ??
      data.error ??
      message;
  } catch {
    // ignore parse error
  }
  return new Error(message);
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const res = await send(path, init);
  if (!res.ok) throw await errorFrom(res);
  if (res.status === 204) return undefined as T;
  return (await res.json()) as T;
}

function withBody(method: string, body: unknown): RequestInit {
  return { method, body: JSON.stringify(body) };
}

export const api = {
  // --- 認証 ---
  login: async (email: string, password: string): Promise<User> => {
    const data = await request<{ token: string; user: User }>(
      "/api/login",
      withBody("POST", { email, password }),
    );
    setToken(data.token);
    return data.user;
  },

  me: () => request<User>("/api/me"),

  // --- SSO (共通の認証サーバー) ---
  ssoProviders: async (): Promise<{ sso: boolean; sso_name: string | null }> => {
    try {
      const res = await fetch(`${BASE_URL}/api/auth/providers`, { headers: { Accept: "application/json" } });
      return res.ok ? await res.json() : { sso: false, sso_name: null };
    } catch {
      return { sso: false, sso_name: null };
    }
  },
  ssoIdentities: () => request<SsoIdentities>("/api/me/identities"),
  ssoIntent: () => request<{ intent: string }>("/api/me/identities/sso/intent", withBody("POST", {})),
  ssoUnlink: () => request<{ unlinked: boolean }>("/api/me/identities/sso", { method: "DELETE" }),
  ssoSetOnly: (enabled: boolean) => request<{ sso_only: boolean }>("/api/me/sso-only", withBody("PUT", { enabled })),

  // --- AI との連携 (MCP) ---
  mcpSettings: () => request<McpSettings>("/api/me/mcp"),
  mcpSetAccess: (access: McpAccess) => request<{ access: McpAccess }>("/api/me/mcp-access", withBody("PUT", { access })),
  // 平文のトークンは、この応答で 1 回だけ返る
  mcpCreateToken: (name: string, permission: McpPermission, expiresInDays: number) =>
    request<McpToken & { token: string }>(
      "/api/me/mcp-tokens",
      withBody("POST", { name, permission, expires_in_days: expiresInDays }),
    ),
  mcpRevokeToken: (id: number) => request<{ revoked: boolean }>(`/api/me/mcp-tokens/${id}`, { method: "DELETE" }),

  logout: async (): Promise<void> => {
    try {
      await request<void>("/api/logout", { method: "POST" });
    } finally {
      clearToken();
    }
  },

  // 一覧画面で使うマスタと物品をまとめて取得する
  loadInventory: async (): Promise<Inventory> => {
    const [items, categories, storageLocations, itemGroups] = await Promise.all([
      api.listItems(),
      api.listCategories(),
      api.listStorageLocations(),
      api.listItemGroups(),
    ]);
    return { items, categories, storageLocations, itemGroups };
  },

  // --- カテゴリ ---
  listCategories: () => request<Category[]>("/api/categories"),

  createCategory: (name: string) =>
    request<Category>("/api/categories", withBody("POST", { name })),

  updateCategory: (id: number, name: string) =>
    request<Category>(`/api/categories/${id}`, withBody("PUT", { name })),

  deleteCategory: (id: number) =>
    request<void>(`/api/categories/${id}`, { method: "DELETE" }),

  // --- 保管場所 ---
  listStorageLocations: () =>
    request<StorageLocation[]>("/api/storage-locations"),

  createStorageLocation: (description: string) =>
    request<StorageLocation>(
      "/api/storage-locations",
      withBody("POST", { description }),
    ),

  updateStorageLocation: (id: number, description: string) =>
    request<StorageLocation>(
      `/api/storage-locations/${id}`,
      withBody("PUT", { description }),
    ),

  deleteStorageLocation: (id: number) =>
    request<void>(`/api/storage-locations/${id}`, { method: "DELETE" }),

  // --- グループ ---
  listItemGroups: () => request<ItemGroup[]>("/api/item-groups"),

  createItemGroup: (name: string) =>
    request<ItemGroup>("/api/item-groups", withBody("POST", { name })),

  updateItemGroup: (id: number, name: string) =>
    request<ItemGroup>(`/api/item-groups/${id}`, withBody("PUT", { name })),

  deleteItemGroup: (id: number) =>
    request<void>(`/api/item-groups/${id}`, { method: "DELETE" }),

  // --- 物品 ---
  listItems: () => request<Item[]>("/api/items"),

  createItem: (input: CreateItemInput) =>
    request<Item>("/api/items", withBody("POST", input)),

  decrementItem: (id: number) =>
    request<Item>(`/api/items/${id}/decrement`, { method: "PUT" }),

  // amount / expiresAt は在庫0からの補充時のみ渡す (任意)
  incrementItem: (id: number, amount?: number | null, expiresAt?: string | null) => {
    const body: Record<string, unknown> = {};
    if (amount != null) body.amount = amount;
    if (expiresAt != null) body.expires_at = expiresAt;
    return request<Item>(
      `/api/items/${id}/increment`,
      Object.keys(body).length > 0 ? withBody("PUT", body) : { method: "PUT" },
    );
  },

  setItemName: (id: number, name: string) =>
    request<Item>(`/api/items/${id}/name`, withBody("PUT", { name })),

  setItemBarcode: (id: number, barcode: string | null) =>
    request<Item>(`/api/items/${id}/barcode`, withBody("PUT", { barcode })),

  setItemCategory: (id: number, category_id: number) =>
    request<Item>(`/api/items/${id}/category`, withBody("PUT", { category_id })),

  setItemGroup: (id: number, group_id: number | null) =>
    request<Item>(`/api/items/${id}/group`, withBody("PUT", { group_id })),

  setItemStorageLocation: (id: number, storage_location_id: number | null) =>
    request<Item>(
      `/api/items/${id}/storage-location`,
      withBody("PUT", { storage_location_id }),
    ),

  deleteItem: (id: number) =>
    request<void>(`/api/items/${id}`, { method: "DELETE" }),

  listHistories: (id: number) =>
    request<ItemHistory[]>(`/api/items/${id}/histories`),

  // --- 分析 ---
  listAnalyticsTimeseries: ({ period, group, metric }: AnalyticsQuery) =>
    request<AnalyticsTimeseries>(
      `/api/analytics/timeseries?period=${period}&group=${group}&metric=${metric}`,
    ),
};

export const apiBaseUrl = BASE_URL;
