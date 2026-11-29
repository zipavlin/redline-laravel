<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Zipavlin\Redline\Enums\QueryCapability;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Mail\RegistrationApprovedMail;
use Zipavlin\Redline\Mail\UserInvitationMail;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\RedlineServiceProvider;
use Zipavlin\Redline\Rules\UniqueUserEmailRule;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\CallerResolver;

/**
 * User management: grammar-driven reads plus the admin-only account lifecycle.
 */
class UserActions extends Action
{
    /**
     * Grammar-driven user list, open to any authenticated non-guest caller;
     * PII stays behind include[] and the grammar's per-role gates.
     */
    public function list(Request $request): array
    {
        if (! Abilities::allows($this->requestUser($request), 'user', 'list')) {
            throw new ForbiddenAction;
        }

        return User::resourceQuery($request)
            ->use(QueryCapability::FILTER, QueryCapability::INCLUDE, QueryCapability::SORT, QueryCapability::PAGINATE)
            ->parse()
            ->list();
    }

    /**
     * Tab counts (all/active/pending) honour search + role filters but NOT
     * the status filter, so tabs don't jump as you switch them.
     */
    public function aggregate(Request $request): array
    {
        $this->assertAdmin($request, 'view');

        return User::resourceQuery($request)
            ->use(QueryCapability::FILTER, QueryCapability::AGGREGATE)
            ->parse()
            ->aggregate();
    }

    /**
     * A single user shaped by include[]; stats and last_active_at are show-only includes.
     */
    public function show(Request $request, $user): array
    {
        $this->assertAdmin($request, 'view');

        $model = app(User::class)->findOrFail($user);

        return User::resourceQuery($request)->use(QueryCapability::INCLUDE)->parse()->hydrate($model);
    }

    /**
     * Creates a user; the password is optional only when a mailer is configured,
     * in which case a set-password invitation is emailed instead.
     */
    public function store(Request $request): array
    {
        $this->assertAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', new UniqueUserEmailRule],
            'role' => ['required', Rule::in([Role::REPORTER->value, Role::DEVELOPER->value, Role::ADMIN->value])],
            'password' => RedlineServiceProvider::mailConfigured()
                ? ['nullable', 'string', 'min:8']
                : ['required', 'string', 'min:8'],
        ]);

        $password = $validated['password'] ?? null;

        $user = app(User::class)->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => Role::from($validated['role']),
            'password' => $password ? Hash::make($password) : null,
            'status' => 'approved',
        ]);

        $this->audit($request, 'user.store', $user->id);

        $invitation = $password ? ['sent' => false, 'error' => null] : $this->sendInvitation($user);

        return [
            ...$this->row($user->loadCount(['reports', 'comments'])),
            'invitation_sent' => $invitation['sent'],
            'invitation_error' => $invitation['error'],
        ];
    }

    /**
     * Updates a user; moving back to pending revokes access, approving a pending
     * registration notifies the user.
     */
    public function update(Request $request, $user): array
    {
        $this->assertAdmin($request);

        $model = app(User::class)->findOrFail($user);
        $wasPending = $model->status === 'pending';

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', new UniqueUserEmailRule($model->id)],
            'role' => ['sometimes', Rule::in([Role::REPORTER->value, Role::DEVELOPER->value, Role::ADMIN->value])],
            'status' => ['sometimes', Rule::in(['approved', 'pending'])],
        ]);

        if (isset($validated['role'])) {
            $validated['role'] = Role::from($validated['role']);
        }

        // Never let the last admin be demoted or deactivated - otherwise the
        // instance can be locked out of all admin-only actions.
        $demotes = isset($validated['role']) && $validated['role'] !== Role::ADMIN;
        $deactivates = isset($validated['status']) && $validated['status'] !== 'approved';
        if (($demotes || $deactivates) && Abilities::isLastAdmin($model)) {
            abort(422, 'Cannot demote or deactivate the last remaining admin.');
        }

        $model->update($validated);

        // Moving a user back to pending revokes their access - invalidate any JWT
        // already issued for them, or that token keeps working until it expires.
        if (! $wasPending && ($validated['status'] ?? null) === 'pending') {
            $model->bumpTokenVersion();
        }

        $this->audit($request, 'user.update', $model->id);

        // Notify the user the moment their pending registration is approved;
        // any other status change stays silent.
        if ($wasPending && ($validated['status'] ?? null) === 'approved') {
            $this->notifyApproved($model->fresh());
        }

        return $this->row($model->fresh()->loadCount(['reports', 'comments']));
    }

    /**
     * Deletes a user; the last admin can never be deleted.
     */
    public function destroy(Request $request, $user): void
    {
        $this->assertAdmin($request);

        $model = app(User::class)->findOrFail($user);

        if (Abilities::isLastAdmin($model)) {
            abort(422, 'Cannot delete the last remaining admin.');
        }

        $model->delete();

        $this->audit($request, 'user.delete', $model->id);
    }

    /**
     * Approves a pending registration and notifies the user when it was pending.
     */
    public function approve(Request $request, $user): array
    {
        $this->assertAdmin($request);

        $model = app(User::class)->findOrFail($user);
        $wasPending = $model->status === 'pending';
        $model->update(['status' => 'approved']);

        $this->audit($request, 'user.approve', $model->id);

        if ($wasPending) {
            $this->notifyApproved($model->fresh());
        }

        return $this->row($model->fresh()->loadCount(['reports', 'comments']));
    }

    /**
     * Sets a new password and invalidates the user's outstanding JWTs.
     */
    public function resetPassword(Request $request, $user): array
    {
        $this->assertAdmin($request);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8'],
        ]);

        $model = app(User::class)->findOrFail($user);
        $model->update(['password' => Hash::make($validated['password'])]);

        // Invalidate the user's outstanding JWTs after an admin resets their password.
        $model->bumpTokenVersion();

        $this->audit($request, 'user.reset-password', $model->id);

        return ['ok' => true];
    }

    /**
     * The user-management gate: both user cells are admin-only; a missing identity
     * is refused behind the middleware's own denial.
     */
    private function assertAdmin(Request $request, string $action = 'manage'): void
    {
        $user = CallerResolver::assert($request);

        if (! Abilities::allows($user, 'user', $action)) {
            throw new ForbiddenAction('Admin access required.');
        }
    }

    /**
     * The canonical index-row shape for a user.
     */
    private function row(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'status' => $user->status,
            'reports_count' => (int) ($user->reports_count ?? $user->reports()->count()),
            'comments_count' => (int) ($user->comments_count ?? $user->comments()->count()),
        ];
    }

    /**
     * Emails a signed "set your password" link at the dashboard reset page,
     * reusing the reset-password signed route so the SPA's flow works unchanged.
     *
     * @return array{sent: bool, error: 'mail_not_configured'|'send_failed'|null}
     */
    private function sendInvitation(User $user): array
    {
        if (! RedlineServiceProvider::mailConfigured()) {
            return ['sent' => false, 'error' => 'mail_not_configured'];
        }

        $signed = URL::temporarySignedRoute(
            'redline.auth.reset-password',
            now()->addHour(),
            ['email' => $user->email],
        );

        // The SPA re-POSTs the signed query to the reset endpoint, so the link
        // can point at the dashboard reset page carrying that same query.
        $query = parse_url($signed, PHP_URL_QUERY);
        $base = rtrim(app(StorageProvider::class)->dashboardUrl(), '/');

        $sent = RedlineServiceProvider::mail($user->email, new UserInvitationMail($user->name, $base.'/reset-password?'.$query));

        return ['sent' => $sent, 'error' => $sent ? null : 'send_failed'];
    }

    /**
     * Best-effort approval notice; the mail helper never throws.
     */
    private function notifyApproved(User $user): void
    {
        RedlineServiceProvider::mail($user->email, new RegistrationApprovedMail($user->name, app(StorageProvider::class)->dashboardUrl()));
    }

    private function audit(Request $request, string $action, string $targetId): void
    {
        logger()->info('redline.audit', [
            'action' => $action,
            'actor_id' => $request->user()?->id,
            'target_id' => $targetId,
            'ip' => $request->ip(),
        ]);
    }
}
