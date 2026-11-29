<?php

namespace Zipavlin\Redline\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A long-lived MCP API token (`rlm_` + 40 hex chars), issued per user by the
 * `redline:mcp` command. Only the sha-256 hash is stored, hence the `$hidden`
 * guard on `token_hash`.
 */
class Token extends Model
{
    use HasUuids;

    protected $connection = 'redline';

    protected $table = 'redline_tokens';

    public $timestamps = false;

    protected $fillable = [
        'name',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'security_epoch' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The only creation path for an API token: generates the plaintext (shown
     * once), stores the hash and the roster hint via forceFill - a hash must never
     * be mass-assignable - stamps created_at (timestamps stay off), and snapshots
     * the owner's password_epoch so a later password change invalidates the token.
     */
    public static function issue(User $user, string $name): string
    {
        $plaintext = self::generatePlaintext();

        $user->tokens()->forceCreate([
            'token_hash' => self::hash($plaintext),
            'token_hint' => self::hint($plaintext),
            'name' => $name,
            'security_epoch' => (int) ($user->password_epoch ?? 0),
            'created_at' => now(),
        ]);

        return $plaintext;
    }

    /**
     * The roster's identification hint: the plaintext's last 4 chars, never a
     * credential.
     */
    public static function hint(string $plaintext): string
    {
        return substr($plaintext, -4);
    }

    /**
     * The lookup key on the read path. Unsalted is deliberate: the token is
     * high-entropy random bytes, so a password-style slow hash buys nothing.
     */
    public static function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    public static function generatePlaintext(): string
    {
        return 'rlm_'.bin2hex(random_bytes(20));
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
