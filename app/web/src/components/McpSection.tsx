"use client";

import { useCallback, useEffect, useState } from "react";
import { Bot, Copy, TriangleAlert } from "lucide-react";
import { api, type McpAccess, type McpPermission, type McpSettings, type McpToken } from "@/lib/api";
import {
  MCP_ACCESS_HINT,
  MCP_ACCESS_OPTIONS,
  MCP_DESCRIPTION,
  MCP_EXPIRES_OPTIONS,
  MCP_PERMISSION_LABEL,
  MCP_PERMISSION_OPTIONS,
  MCP_TOKEN_NAME_MAX,
  errorMessage,
  mcpConnectExamples,
} from "@/lib/inventory";
import { cls } from "./ui";

function formatDate(iso: string | null): string {
  if (!iso) return "—";
  return new Date(iso).toLocaleString("ja-JP", { timeZone: "Asia/Tokyo", dateStyle: "medium", timeStyle: "short" });
}

/** アカウントの「AI との連携」(MCP。README の 6.1 節・11.9 節)。MCP が無効な環境では何も出さない */
export function McpSection() {
  const [settings, setSettings] = useState<McpSettings | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [name, setName] = useState("");
  const [permission, setPermission] = useState<McpPermission>("read_write");
  const [days, setDays] = useState(90);
  const [issued, setIssued] = useState<(McpToken & { token: string }) | null>(null);
  const [copied, setCopied] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setSettings(await api.mcpSettings());
    } catch (e) {
      setError(errorMessage(e));
    }
  }, []);

  useEffect(() => {
    let alive = true;
    api
      .mcpSettings()
      .then((s) => alive && setSettings(s))
      .catch((e) => alive && setError(errorMessage(e)));
    return () => {
      alive = false;
    };
  }, []);

  const run = async (fn: () => Promise<unknown>) => {
    setBusy(true);
    setError(null);
    try {
      await fn();
      await load();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const copy = async (text: string, key: string) => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(key);
    } catch {
      setError("コピーできませんでした。選んでコピーしてください。");
    }
  };

  if (!settings?.enabled) return null;

  return (
    <section className={`space-y-4 p-5 ${cls.card}`}>
      <h3 className="flex items-center gap-2 font-semibold">
        <Bot aria-hidden className="h-4 w-4 text-primary" />
        AI との連携
      </h3>
      {!settings.available ? (
        <p className="text-sm text-zinc-500">デモ用のアカウントでは使えません。</p>
      ) : (
        <>
          <p className="text-sm text-zinc-500">{MCP_DESCRIPTION}</p>
          {error && (
            <div className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
              <TriangleAlert aria-hidden className="mt-0.5 h-4 w-4 shrink-0" />
              {error}
            </div>
          )}

          <fieldset className="space-y-2">
            <legend className={cls.label}>AI からの利用</legend>
            <div className="flex flex-wrap gap-2">
              {MCP_ACCESS_OPTIONS.map((o) => (
                <button
                  key={o.value}
                  disabled={busy}
                  aria-pressed={settings.access === o.value}
                  onClick={() => void run(() => api.mcpSetAccess(o.value as McpAccess))}
                  className={settings.access === o.value ? cls.primaryButton : cls.secondaryButton}
                >
                  {o.label}
                </button>
              ))}
            </div>
            <p className="text-xs text-zinc-500">{MCP_ACCESS_HINT[settings.access]}</p>
          </fieldset>

          <div className="space-y-2 border-t border-zinc-200 pt-3 dark:border-zinc-800">
            <h4 className={cls.label}>AI 連携トークン</h4>
            {settings.tokens.length === 0 ? (
              <p className="text-sm text-zinc-500">まだありません。</p>
            ) : (
              <ul className="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                {settings.tokens.map((t) => (
                  <li key={t.id} className="flex items-center justify-between gap-3 py-2">
                    <span>
                      <strong>{t.name}</strong>（{MCP_PERMISSION_LABEL[t.permission]}）
                      <span className="block text-xs text-zinc-500">
                        作成 {formatDate(t.created_at)} / 最後に使った日 {formatDate(t.last_used_at)} / 期限 {formatDate(t.expires_at)}
                        {t.expired && "（期限切れ）"}
                      </span>
                    </span>
                    <button
                      disabled={busy}
                      onClick={() => {
                        if (window.confirm(`「${t.name}」を取り消しますか？ このトークンを使っている AI はつながらなくなります。`)) {
                          void run(() => api.mcpRevokeToken(t.id));
                        }
                      }}
                      className={cls.dangerOutlineButton}
                    >
                      取り消す
                    </button>
                  </li>
                ))}
              </ul>
            )}

            <form
              className="grid gap-2 sm:grid-cols-[1fr_auto_auto_auto] sm:items-end"
              onSubmit={(e) => {
                e.preventDefault();
                void run(async () => {
                  setIssued(await api.mcpCreateToken(name.trim(), permission, days));
                  setCopied(null);
                  setName("");
                });
              }}
            >
              <label className="space-y-1">
                <span className={cls.label}>名前</span>
                <input
                  value={name}
                  maxLength={MCP_TOKEN_NAME_MAX}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="例: Claude Code（自宅の PC）"
                  className={cls.input}
                />
              </label>
              <label className="space-y-1">
                <span className={cls.label}>権限</span>
                <select value={permission} onChange={(e) => setPermission(e.target.value as McpPermission)} className={cls.input}>
                  {MCP_PERMISSION_OPTIONS.map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </select>
              </label>
              <label className="space-y-1">
                <span className={cls.label}>期限</span>
                <select value={days} onChange={(e) => setDays(Number(e.target.value))} className={cls.input}>
                  {MCP_EXPIRES_OPTIONS.map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </select>
              </label>
              <button type="submit" disabled={busy || name.trim() === ""} className={cls.primaryButton}>
                トークンを作る
              </button>
            </form>

            {issued && (
              <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-900 dark:bg-amber-950/40">
                <p className="font-medium">
                  「{issued.name}」を作りました。このトークンは今しか表示しません。コピーして、AI アシスタントに設定してください。
                </p>
                {mcpConnectExamples(settings.endpoint, settings.server_name, issued.token).map((ex) => (
                  <div key={ex.label} className="space-y-1">
                    <div className="flex items-center justify-between">
                      <span className="text-xs font-semibold">{ex.label}</span>
                      <button type="button" onClick={() => void copy(ex.text, ex.label)} className={cls.outlineButton}>
                        <Copy aria-hidden className="h-3.5 w-3.5" />
                        {copied === ex.label ? "コピーしました" : "コピー"}
                      </button>
                    </div>
                    <pre className="overflow-x-auto whitespace-pre-wrap break-all rounded bg-surface p-2 text-xs">{ex.text}</pre>
                  </div>
                ))}
                <button type="button" onClick={() => setIssued(null)} className={cls.secondaryButton}>
                  閉じる
                </button>
              </div>
            )}
          </div>

          {settings.oauth && (
            <p className="border-t border-zinc-200 pt-3 text-sm text-zinc-500 dark:border-zinc-800">
              SSO のアカウントで接続することもできます。AI アシスタントに URL <code className="break-all">{settings.endpoint}</code>{" "}
              だけを入れると、認証サーバーのログイン画面が開きます（上の「SSO のアカウントと連携」が必要です）。
            </p>
          )}

          <div className="space-y-2 border-t border-zinc-200 pt-3 dark:border-zinc-800">
            <h4 className={cls.label}>最近の AI からの操作</h4>
            {settings.calls.length === 0 ? (
              <p className="text-sm text-zinc-500">まだありません。</p>
            ) : (
              <ul className="max-h-64 divide-y divide-zinc-100 overflow-y-auto text-sm dark:divide-zinc-800">
                {settings.calls.map((c) => (
                  <li key={c.id} className="flex justify-between gap-3 py-1.5">
                    <span>{c.title}</span>
                    <span className="shrink-0 text-xs text-zinc-500">
                      {formatDate(c.created_at)}・{c.ok ? "成功" : "失敗"}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </>
      )}
    </section>
  );
}
