<?php

namespace Zipavlin\Redline\Providers\Auth;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Rules\UniqueUserEmailRule;

/**
 * Controls how users are admitted to Redline.
 */
abstract class AuthProvider
{
    public function canRegister(): bool
    {
        return true;
    }

    /**
     * All registration validation rules, base fields included.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Uniqueness is checked against the bound User model (not a DB-bound
            // `unique:` Rule) so it works under both Database and File storage.
            'email' => ['required', 'email', 'max:255', new UniqueUserEmailRule],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['sometimes', 'string', 'in:reporter,developer,admin'],
        ];
    }

    /**
     * Validate registration credentials; returns an errors array, empty when valid.
     */
    public function validate(array $data): array
    {
        $validator = Validator::make($data, $this->rules());

        return $validator->fails() ? $validator->errors()->toArray() : [];
    }

    /**
     * Create a new user record once validate() passes.
     * Implementations must hash the password before storing.
     *
     * @throws \RuntimeException on failure
     */
    abstract public function register(array $data): User;

    /**
     * Run post-registration side effects, such as notification emails.
     */
    public function afterRegister(User $user): void {}

    public function requiresApproval(): bool
    {
        return false;
    }

    public function requiresEmailVerification(): bool
    {
        return false;
    }

    /**
     * Message shown when registration lands in a pending state.
     */
    public function pendingMessage(): string
    {
        return 'Account created - pending approval or email verification.';
    }

    public function canLogin(): bool
    {
        return true;
    }

    /**
     * How the widget obtains a redline session from this provider.
     * 'credentials' - the widget renders a login form and POSTs email/password.
     * 'session'     - the host application session is the credential; the widget
     *                 POSTs an empty body to /auth/login (see LaravelAuthProvider).
     */
    public function loginMode(): string
    {
        return 'credentials';
    }

    /**
     * Verify login credentials and return user data or an error descriptor.
     *
     * An authentication denial reports `code => 403` - the envelope renders
     * as HTTP 403 with the `error: unauthenticated` marker added by the
     * login endpoint (contract v3: a browser fetch never receives a 401).
     *
     * Returns one of:
     *   ['user' => [...]]                                → success
     *   ['status' => 'pending', 'message' => '...', 'code' => 202]  → pending
     *   ['error' => '...', 'code' => 403]               → wrong password
     *   ['error' => '...', 'code' => 422]               → malformed credentials
     */
    public function login(array $data): array
    {
        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return ['error' => $validator->errors()->first(), 'code' => 422];
        }

        $user = app(User::class)->whereEmail($data['email'] ?? '')->first();

        // Uniform response for "no such account" and "wrong password" so login
        // cannot be used to enumerate registered emails. A dummy hash check keeps
        // the timing of the not-found path comparable to the verification path.
        if (! $user) {
            Hash::check($data['password'] ?? '', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');

            return ['error' => 'Invalid credentials.', 'code' => 403];
        }

        if (! Hash::check($data['password'] ?? '', $user->password ?? '')) {
            return ['error' => 'Invalid credentials.', 'code' => 403];
        }

        if ($user->status === 'pending') {
            return ['status' => 'pending', 'message' => 'Account not yet approved.', 'code' => 202];
        }

        return ['user' => $user];
    }

    /**
     * Resolve the role a self-registering user receives.
     *
     * No public registration can mint an admin; admins come from the console
     * (`redline:user`) or the dashboard unless REDLINE_AUTH_ALLOW_SELF_ADMIN is set.
     */
    protected function resolveRole(Role $role): Role
    {
        if (config('redline.auth.allow_self_admin', false)) {
            if (
                in_array($role, [Role::DEVELOPER, Role::ADMIN], true)
                && ! app(User::class)->where('role', Role::ADMIN)->exists()
            ) {
                return Role::ADMIN;
            }

            return $role;
        }

        return $role === Role::ADMIN ? Role::REPORTER : $role;
    }

    /**
     * Handle token-based verification (e.g. email click).
     * Returns ['user' => [...]] on success, ['error' => '...'] on failure.
     */
    public function verify(array $data): array
    {
        return [];
    }

    /**
     * Run post-verification side effects, such as welcome emails.
     */
    public function afterVerify(User $user): void {}

    /**
     * Provider-specific extra fields the widget should render
     * beyond the base set (name, email, password).
     *
     * Each descriptor: ['name', 'type', 'label', 'placeholder', 'when' => [...]]
     * type: 'text' | 'password' | 'email' | 'hidden'
     * when: ['field' => 'role', 'in' => ['developer', 'admin']] - conditional display
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * Whether the widget shows the role radio buttons.
     */
    public function canSelectRole(): bool
    {
        return true;
    }
}
