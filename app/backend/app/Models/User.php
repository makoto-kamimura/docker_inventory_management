<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'tenant_id',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'sso_only' => 'boolean',
        ];
    }

    /** AI からの利用の設定 (README の 10 章) */
    public const MCP_ACCESS = ['off', 'read', 'read_write'];

    /** デモ用のテナントの利用者か (公開しているパスワードで誰でも入れるので、AI からの利用をオンにできない) */
    public function isDemo(): bool
    {
        return $this->tenant?->name === 'demo';
    }

    public function mcpAccess(): string
    {
        return in_array($this->mcp_access, self::MCP_ACCESS, true) ? $this->mcp_access : 'off';
    }

    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    /**
     * 新しい API トークンを発行し、平文を返す (平文は DB に保存しない)。
     * $loginMethod はログインした方法 (pwd / sso)。「SSO だけ」の判定に使う。
     */
    public function issueApiToken(?string $name = null, string $loginMethod = 'pwd'): string
    {
        $plain = Str::random(64);

        $this->apiTokens()->create([
            'name' => $name,
            'token' => ApiToken::hash($plain),
            'login_method' => $loginMethod === 'sso' ? 'sso' : 'pwd',
        ]);

        return $plain;
    }
}
