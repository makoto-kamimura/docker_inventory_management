import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, getToken, restoreToken, setToken, setUnauthorizedHandler } from "./api";

const h = vi.hoisted(() => ({ store: new Map<string, string>(), os: "ios", broken: false }));
vi.mock("react-native", () => ({ Platform: { get OS() { return h.os; } } }));
vi.mock("expo-secure-store", () => ({
  getItemAsync: async (k: string) => h.store.get(k) ?? null,
  setItemAsync: async (k: string, v: string) => {
    if (h.broken) throw new Error("保存できません");
    h.store.set(k, v);
  },
  deleteItemAsync: async (k: string) => void h.store.delete(k),
}));

const fetchMock = vi.fn<typeof fetch>();
const json = (status: number, body: unknown = {}) => new Response(JSON.stringify(body), { status });
const KEY = "inventory_auth_token";

beforeEach(async () => {
  h.store.clear();
  h.os = "ios";
  h.broken = false;
  await restoreToken();
  vi.stubGlobal("fetch", fetchMock);
});
afterEach(() => {
  setUnauthorizedHandler(null);
  fetchMock.mockReset();
  vi.unstubAllGlobals();
});

describe("トークンの保持", () => {
  it("ログインすると端末に残し、起動し直しても使える", async () => {
    fetchMock.mockResolvedValue(json(200, { token: "t1", user: { id: 1 } }));
    await api.login("a@example.com", "pw");
    await vi.waitFor(() => expect(h.store.get(KEY)).toBe("t1"));
    await expect(restoreToken()).resolves.toBe("t1");
  });

  it("端末に残せなくても、ログインはできる", async () => {
    h.broken = true;
    fetchMock.mockResolvedValue(json(200, { token: "t1", user: { id: 1, name: "花子" } }));
    await expect(api.login("a@example.com", "pw")).resolves.toMatchObject({ name: "花子" });
    expect(getToken()).toBe("t1");
  });

  it("401 ならトークンを消して、ログイン画面に戻す", async () => {
    setToken("old");
    const onUnauthorized = vi.fn();
    setUnauthorizedHandler(onUnauthorized);
    fetchMock.mockResolvedValue(json(401));
    await expect(api.me()).rejects.toThrow("認証が切れました");
    expect(new Headers(fetchMock.mock.calls[0][1]?.headers).get("Authorization")).toBe("Bearer old");
    expect(getToken()).toBeNull();
    await vi.waitFor(() => expect(h.store.has(KEY)).toBe(false));
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it("ブラウザで動かすときは localStorage を使う", async () => {
    h.os = "web";
    const items = new Map([[KEY, "web"]]);
    vi.stubGlobal("localStorage", { getItem: (k: string) => items.get(k) ?? null });
    await expect(restoreToken()).resolves.toBe("web");
  });
});
