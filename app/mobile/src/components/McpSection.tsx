import { useCallback, useEffect, useState } from "react";
import { Alert, Share, Text, TextInput, View } from "react-native";
import { api, type McpPermission, type McpSettings, type McpToken } from "../api";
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
} from "../inventory";
import { styles } from "../styles";
import { ChipSelect, PrimaryButton, SmallButton } from "./ui";

function formatDate(iso: string | null): string {
  return iso ? new Date(iso).toLocaleString("ja-JP") : "—";
}

/** アカウントの「AI との連携」(MCP。README の 6.1 節・11.9 節)。MCP が無効な環境では何も出さない */
export function McpSection() {
  const [settings, setSettings] = useState<McpSettings | null>(null);
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState("");
  const [permission, setPermission] = useState<McpPermission>("read_write");
  const [days, setDays] = useState(90);
  const [issued, setIssued] = useState<(McpToken & { token: string }) | null>(null);

  const load = useCallback(async () => {
    try {
      setSettings(await api.mcpSettings());
    } catch (e) {
      Alert.alert("読み込めませんでした", errorMessage(e));
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const run = async (fn: () => Promise<unknown>) => {
    setBusy(true);
    try {
      await fn();
      await load();
    } catch (e) {
      Alert.alert("できませんでした", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  if (!settings?.enabled) return null;

  return (
    <View style={[styles.card, { gap: 8 }]}>
      <Text style={styles.h2}>AI との連携</Text>
      {!settings.available ? (
        <Text style={styles.muted}>デモ用のアカウントでは使えません。</Text>
      ) : (
        <>
          <Text style={styles.hint}>{MCP_DESCRIPTION}</Text>

          <Text style={styles.label}>AI からの利用</Text>
          <ChipSelect
            options={MCP_ACCESS_OPTIONS}
            value={settings.access}
            onChange={(access) => {
              if (!busy) void run(() => api.mcpSetAccess(access));
            }}
          />
          <Text style={styles.hint}>{MCP_ACCESS_HINT[settings.access]}</Text>

          <Text style={styles.label}>AI 連携トークン</Text>
          {settings.tokens.length === 0 ? (
            <Text style={styles.muted}>まだありません。</Text>
          ) : (
            settings.tokens.map((t) => (
              <View key={t.id} style={{ gap: 4 }}>
                <Text style={styles.label}>
                  {t.name}（{MCP_PERMISSION_LABEL[t.permission]}）{t.expired ? "（期限切れ）" : ""}
                </Text>
                <Text style={styles.hint}>
                  作成 {formatDate(t.created_at)} / 最後に使った日 {formatDate(t.last_used_at)} / 期限 {formatDate(t.expires_at)}
                </Text>
                <SmallButton
                  label="取り消す"
                  danger
                  disabled={busy}
                  onPress={() =>
                    Alert.alert(`「${t.name}」を取り消しますか？`, "このトークンを使っている AI はつながらなくなります。", [
                      { text: "キャンセル", style: "cancel" },
                      { text: "取り消す", style: "destructive", onPress: () => void run(() => api.mcpRevokeToken(t.id)) },
                    ])
                  }
                />
              </View>
            ))
          )}

          <Text style={styles.label}>トークンを作る</Text>
          <TextInput
            value={name}
            onChangeText={setName}
            maxLength={MCP_TOKEN_NAME_MAX}
            placeholder="名前（例: Claude Code（自宅の PC））"
            style={styles.input}
          />
          <ChipSelect options={MCP_PERMISSION_OPTIONS} value={permission} onChange={setPermission} />
          <ChipSelect options={MCP_EXPIRES_OPTIONS} value={days} onChange={setDays} />
          <PrimaryButton
            label="トークンを作る"
            disabled={busy || name.trim() === ""}
            onPress={() =>
              void run(async () => {
                setIssued(await api.mcpCreateToken(name.trim(), permission, days));
                setName("");
              })
            }
          />

          {issued && (
            <View style={{ gap: 6 }}>
              <Text style={styles.label}>
                「{issued.name}」を作りました。このトークンは今しか表示しません。共有するか選んでコピーして、AI アシスタントに設定してください。
              </Text>
              {mcpConnectExamples(settings.endpoint, settings.server_name, issued.token).map((ex) => (
                <View key={ex.label} style={{ gap: 4 }}>
                  <Text style={styles.hint}>{ex.label}</Text>
                  <Text selectable style={[styles.input, styles.monoInput]}>
                    {ex.text}
                  </Text>
                  <SmallButton label="共有・コピー" onPress={() => void Share.share({ message: ex.text })} />
                </View>
              ))}
              <SmallButton label="閉じる" onPress={() => setIssued(null)} />
            </View>
          )}

          {settings.oauth && (
            <Text style={styles.hint}>
              SSO のアカウントで接続することもできます。AI アシスタントに URL {settings.endpoint}{" "}
              だけを入れると、認証サーバーのログイン画面が開きます（SSO のアカウントとの連携が必要です）。
            </Text>
          )}

          <Text style={styles.label}>最近の AI からの操作</Text>
          {settings.calls.length === 0 ? (
            <Text style={styles.muted}>まだありません。</Text>
          ) : (
            settings.calls.slice(0, 20).map((c) => (
              <Text key={c.id} style={styles.hint}>
                {formatDate(c.created_at)}　{c.title}・{c.ok ? "成功" : "失敗"}
              </Text>
            ))
          )}
        </>
      )}
    </View>
  );
}
