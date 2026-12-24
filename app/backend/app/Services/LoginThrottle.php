<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * パスワードでのログインの失敗の回数の制限。
 *
 * 失敗だけを数える。利用者がいないメールアドレスも、いるときと同じように数えて同じ応答を返す。
 */
class LoginThrottle
{
    public const WINDOW_SECONDS = 900;

    /** 同じ接続元から同じアカウントへの失敗。こちらを先に止め、1 か所の打ち間違いでほかの場所のログインを止めない */
    public const PER_SOURCE = 10;

    /** 接続元を問わない、同じアカウントへの失敗の合計 */
    public const PER_ACCOUNT = 30;

    private readonly string $accountKey;

    private readonly string $sourceKey;

    public function __construct(?User $user, string $email, ?string $ip)
    {
        // メールアドレスの書き方の違いで別々に数えないよう、利用者がいれば ID で数える
        $account = $user !== null
            ? 'user:'.$user->getKey()
            : 'email:'.hash('sha256', mb_strtolower(trim($email)));
        $this->accountKey = 'login:'.$account;
        $this->sourceKey = 'login:'.$account.':'.$ip;
    }

    /** 止めているなら、あと何秒待つか。止めていなければ null */
    public function retryAfter(): ?int
    {
        $waits = [];
        foreach ([[$this->sourceKey, self::PER_SOURCE], [$this->accountKey, self::PER_ACCOUNT]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $waits[] = max(1, RateLimiter::availableIn($key));
            }
        }

        return $waits === [] ? null : max($waits);
    }

    public function fail(): void
    {
        RateLimiter::hit($this->sourceKey, self::WINDOW_SECONDS);
        RateLimiter::hit($this->accountKey, self::WINDOW_SECONDS);
    }

    /** ログインできたら、その接続元の分だけ数え直す */
    public function succeed(): void
    {
        RateLimiter::clear($this->sourceKey);
    }
}
