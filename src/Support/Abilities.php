<?php

namespace Zipavlin\Redline\Support;

use InvalidArgumentException;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

/**
 * The single authority for who may do what: a declarative role -> resource ->
 * action -> scope map, with the rules that cannot be a cell (admission, status
 * targets, per-surface email visibility, self-removal, last admin, system
 * view, auto-acknowledge) as named predicates beside it. Every consumer asks
 * this class or the User::can facade; nothing re-derives a rule.
 */
final class Abilities
{
    private const ALL = 'all';

    private const OWN = 'own';

    /**
     * The report write actions the coarse Operation::UPDATE rolls up.
     */
    private const REPORT_UPDATES = [
        'set_status',
        'move_pin',
        'assign_members',
        'assign_priority',
        'assign_due_at',
        'attach_media',
    ];

    /**
     * role -> resource -> action -> scope: `all` is every row, `own` is the
     * caller's own row (the author), `none` denies. Every action is listed for
     * every role, so the inventory is closed and an unlisted pair is a bug.
     * The guest column mirrors the reporter's: the shared anonymous submitter
     * is stopped by isGuestSubmission(), and a guest-role account outside
     * guest mode is an ordinary non-developer identity - today's behaviour,
     * kept intact.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private const MAP = [
        'guest' => [
            'report' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
                'set_status' => 'own', 'move_pin' => 'own', 'assign_members' => 'own',
                'assign_priority' => 'own', 'assign_due_at' => 'own', 'attach_media' => 'own',
            ],
            'comment' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
            ],
            'user' => ['list' => 'all', 'view' => 'none', 'manage' => 'none'],
            'self' => ['edit_profile' => 'all'],
        ],
        'reporter' => [
            'report' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
                'set_status' => 'own', 'move_pin' => 'own', 'assign_members' => 'own',
                'assign_priority' => 'own', 'assign_due_at' => 'own', 'attach_media' => 'own',
            ],
            'comment' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
            ],
            'user' => ['list' => 'all', 'view' => 'none', 'manage' => 'none'],
            'self' => ['edit_profile' => 'all'],
        ],
        'developer' => [
            'report' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
                'set_status' => 'all', 'move_pin' => 'all', 'assign_members' => 'all',
                'assign_priority' => 'all', 'assign_due_at' => 'all', 'attach_media' => 'all',
            ],
            'comment' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'own',
            ],
            'user' => ['list' => 'all', 'view' => 'none', 'manage' => 'none'],
            'self' => ['edit_profile' => 'all'],
        ],
        'admin' => [
            'report' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'all',
                'set_status' => 'all', 'move_pin' => 'all', 'assign_members' => 'all',
                'assign_priority' => 'all', 'assign_due_at' => 'all', 'attach_media' => 'all',
            ],
            'comment' => [
                'list' => 'all', 'view' => 'all', 'create' => 'all',
                'edit_body' => 'own', 'delete' => 'all',
            ],
            'user' => ['list' => 'all', 'view' => 'all', 'manage' => 'all'],
            'self' => ['edit_profile' => 'all'],
        ],
    ];

    /**
     * The declared map, for pinning the closed inventory.
     *
     * @return array<string, array<string, array<string, string>>>
     */
    public static function inventory(): array
    {
        return self::MAP;
    }

    /**
     * One ability decision for an existing resource row.
     */
    public static function allows(?User $user, string $resource, string $action, ?string $authorId = null): bool
    {
        if (self::isGuestSubmission($user)) {
            // The shared submitter files a report and nothing else.
            return $resource === 'report' && $action === 'create';
        }

        if ($user === null || ! self::isApproved($user)) {
            return false;
        }

        return match (self::scopeFor($user->role, $resource, $action)) {
            self::ALL => true,
            self::OWN => $authorId !== null && $authorId === $user->id,
            default => false,
        };
    }

    /**
     * The Operation::UPDATE rollup: allowing any of the report write actions
     * allows the coarse update.
     *
     * shortcut: the six cells share one scope today; a future divergence has
     * to revisit this rollup instead of silently widening or narrowing it.
     */
    public static function allowsUpdate(?User $user, ?string $authorId = null): bool
    {
        foreach (self::REPORT_UPDATES as $action) {
            if (self::allows($user, 'report', $action, $authorId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The shared anonymous submitter: the guest role while guest reporting is
     * enabled. It may only file a report, whatever surface is asking.
     */
    public static function isGuestSubmission(?User $user): bool
    {
        return $user !== null
            && $user->role === Role::GUEST
            && (bool) config('redline.auth.guest', false);
    }

    /**
     * A row without a status counts as approved, like the model's own accessor.
     */
    public static function isApproved(?User $user): bool
    {
        return $user !== null && ($user->status ?? 'approved') === 'approved';
    }

    public static function isPending(?User $user): bool
    {
        return $user !== null && ($user->status ?? 'approved') === 'pending';
    }

    /**
     * The guest role fact, whatever guest mode is doing. Distinct from
     * isGuestSubmission(), which is the shared anonymous submitter and only
     * exists while guest reporting is enabled.
     */
    public static function isGuest(?User $user): bool
    {
        return $user !== null && $user->role === Role::GUEST;
    }

    /**
     * A member candidate: approved and not the shared guest identity.
     */
    public static function isEligibleMember(?User $user): bool
    {
        return $user !== null && self::isApproved($user) && $user->role !== Role::GUEST;
    }

    /**
     * Developer or admin. A role fact only - approval is separate admission.
     */
    public static function isDeveloper(?User $user): bool
    {
        return $user !== null && in_array($user->role, [Role::DEVELOPER, Role::ADMIN], true);
    }

    /**
     * The admin role fact only.
     */
    public static function isAdmin(?User $user): bool
    {
        return $user !== null && $user->role === Role::ADMIN;
    }

    /**
     * The statuses this caller may pick from, before the lifecycle chain
     * narrows them further.
     *
     * @return Status[]
     */
    public static function statusTargets(User $user): array
    {
        return self::isDeveloper($user)
            ? [Status::NOTICED, Status::PROGRESS, Status::RESOLVED]
            : [Status::PROGRESS, Status::DONE];
    }

    /**
     * HTTP show acknowledges a new report for a developer viewer.
     */
    public static function shouldAutoAcknowledge(User $user, Report $report): bool
    {
        return self::isDeveloper($user) && $report->status === Status::NEW->value;
    }

    /**
     * The grammar's user email include/filter/search: developer+.
     */
    public static function canViewUserEmail(?User $user): bool
    {
        return self::isDeveloper($user);
    }

    /**
     * MCP report_get's author email: developer+.
     */
    public static function canViewMcpAuthorEmail(?User $user): bool
    {
        return self::isDeveloper($user);
    }

    /**
     * MCP user_list's email column: developer+.
     */
    public static function canViewMcpUserListEmail(?User $user): bool
    {
        return self::isDeveloper($user);
    }

    /**
     * An eligible caller removing exactly themselves from a report's members.
     *
     * @param  array<int, string>  $userIds
     */
    public static function isSelfRemoval(User $user, array $userIds): bool
    {
        return $userIds === [$user->id] && self::isEligibleMember($user);
    }

    /**
     * The target is an admin and no other admin remains.
     */
    public static function isLastAdmin(User $user): bool
    {
        return $user->role === Role::ADMIN
            && app(User::class)->where('role', Role::ADMIN->value)->where('id', '!=', $user->id)->doesntExist();
    }

    /**
     * The single system-data gate every surface asks.
     */
    public static function canViewSystem(?User $user): bool
    {
        return self::isDeveloper($user);
    }

    private static function scopeFor(Role $role, string $resource, string $action): string
    {
        return self::MAP[$role->value][$resource][$action]
            ?? throw new InvalidArgumentException("Unknown ability cell {$role->value}/{$resource}/{$action}.");
    }
}
