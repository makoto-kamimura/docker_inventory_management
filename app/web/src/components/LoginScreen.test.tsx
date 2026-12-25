import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "@/lib/api";
import { LoginScreen } from "./LoginScreen";

beforeEach(() => {
  vi.spyOn(api, "ssoProviders").mockResolvedValue({ sso: false, sso_name: null });
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  window.history.replaceState(null, "", "/");
});

const button = () => screen.getByRole("button", { name: /^ログイン/ }) as HTMLButtonElement;
function fill(container: HTMLElement) {
  fireEvent.change(container.querySelector('input[type="email"]')!, { target: { value: " a@example.com " } });
  fireEvent.change(container.querySelector('input[type="password"]')!, { target: { value: "pw" } });
}

describe("LoginScreen", () => {
  it("入力がそろうまで押せない。成功したら利用者を渡す", async () => {
    const user = { id: 1, name: "花子", email: "a@example.com", tenant: "t" };
    const login = vi.spyOn(api, "login").mockResolvedValue(user);
    const onLoggedIn = vi.fn();
    const { container } = render(<LoginScreen onLoggedIn={onLoggedIn} />);
    expect(button().disabled).toBe(true);
    fill(container);
    fireEvent.click(button());
    await waitFor(() => expect(onLoggedIn).toHaveBeenCalledWith(user));
    expect(login).toHaveBeenCalledWith("a@example.com", "pw");
  });

  it("失敗したら理由を出し、もう一度押せる", async () => {
    vi.spyOn(api, "login").mockRejectedValue(new Error("メールアドレスかパスワードが違います"));
    const { container } = render(<LoginScreen onLoggedIn={vi.fn()} />);
    fill(container);
    fireEvent.click(button());
    await screen.findByText("メールアドレスかパスワードが違います");
    expect(button().disabled).toBe(false);
  });

  it("SSO は使えるときだけ出す。戻ってきたエラーを出し、URL からは消す", async () => {
    vi.mocked(api.ssoProviders).mockResolvedValue({ sso: true, sso_name: "共通アカウント" });
    window.history.replaceState(null, "", "/?sso_error=cancelled");
    const { container } = render(<LoginScreen onLoggedIn={vi.fn()} />);
    await screen.findByRole("button", { name: "共通アカウント でログイン" });
    expect(container.querySelector(".text-red-700")?.textContent).toBeTruthy();
    expect(window.location.search).toBe("");
  });
});
