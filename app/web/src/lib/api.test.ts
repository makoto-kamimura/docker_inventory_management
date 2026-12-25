import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, getToken, setToken, setUnauthorizedHandler } from "./api";

const fetchMock = vi.fn<typeof fetch>();
const json = (status: number, body: unknown = {}) => new Response(JSON.stringify(body), { status });
const authOf = (n: number) => new Headers(fetchMock.mock.calls[n][1]?.headers).get("Authorization");

beforeEach(() => vi.stubGlobal("fetch", fetchMock));
afterEach(() => {
  setUnauthorizedHandler(null);
  fetchMock.mockReset();
  vi.unstubAllGlobals();
  localStorage.clear();
});

describe("api", () => {
  it("ログインすると、トークンを端末に残して次の要求に付ける", async () => {
    fetchMock.mockResolvedValueOnce(json(200, { token: "t1", user: { id: 1, name: "花子" } })).mockResolvedValueOnce(json(200, { id: 1 }));
    await expect(api.login("a@example.com", "pw")).resolves.toMatchObject({ name: "花子" });
    expect(getToken()).toBe("t1");
    await api.me();
    expect(authOf(0)).toBeNull();
    expect(authOf(1)).toBe("Bearer t1");
  });

  it("401 ならトークンを消して、ログイン画面に戻す", async () => {
    setToken("old");
    const onUnauthorized = vi.fn();
    setUnauthorizedHandler(onUnauthorized);
    fetchMock.mockResolvedValue(json(401));
    await expect(api.me()).rejects.toThrow("認証が切れました");
    expect(getToken()).toBeNull();
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it("エラーは、項目ごとの理由 → 全体の理由 → 状態の順に選ぶ", async () => {
    fetchMock.mockResolvedValueOnce(json(422, { message: "全体", errors: { name: ["名前は必須です"] } }));
    await expect(api.me()).rejects.toThrow("名前は必須です");
    fetchMock.mockResolvedValueOnce(json(409, { message: "重複しています" }));
    await expect(api.me()).rejects.toThrow("重複しています");
    fetchMock.mockResolvedValueOnce(new Response("<html>", { status: 502, statusText: "Bad Gateway" }));
    await expect(api.me()).rejects.toThrow("502 Bad Gateway");
  });

  it("SSO を使えるか聞けないときは、使えないものとして扱う", async () => {
    fetchMock.mockRejectedValue(new TypeError("offline"));
    await expect(api.ssoProviders()).resolves.toEqual({ sso: false, sso_name: null });
  });
});
