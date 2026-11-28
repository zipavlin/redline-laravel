<?php

use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Abilities;

function abilityTestUser(string $role = 'reporter', string $status = 'approved', array $overrides = []): User
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create(array_merge([
        'name' => "Ability User {$counter}",
        'email' => "ability-user{$counter}@example.com",
        'role' => $role,
        'status' => $status,
    ], $overrides));
}

/*
 * The identities the facade must answer for, and the operations each one may
 * run on anything (`all`), on any existing row (`rows`), or only on its own
 * rows (`own`). The matrix is the behaviour that existed before the map,
 * written out independently of it.
 */
dataset('identities', [
    'approved reporter' => ['reporter', 'approved', false, [
        'all' => [Operation::CREATE, Operation::VIEW, Operation::LIST],
        'own' => [Operation::EDIT, Operation::DELETE, Operation::UPDATE],
    ]],
    'approved developer' => ['developer', 'approved', false, [
        'all' => [Operation::CREATE, Operation::VIEW, Operation::LIST, Operation::UPDATE],
        'own' => [Operation::EDIT, Operation::DELETE],
    ]],
    'approved admin' => ['admin', 'approved', false, [
        'all' => [Operation::CREATE, Operation::VIEW, Operation::LIST, Operation::UPDATE],
        'rows' => [Operation::DELETE],
        'own' => [Operation::EDIT],
    ]],
    'pending reporter' => ['reporter', 'pending', false, ['all' => [], 'own' => []]],
    'pending developer' => ['developer', 'pending', false, ['all' => [], 'own' => []]],
    'pending admin' => ['admin', 'pending', false, ['all' => [], 'own' => []]],
    'approved guest submitting' => ['guest', 'approved', true, [
        'all' => [Operation::CREATE],
        'own' => [],
    ]],
    'pending guest submitting' => ['guest', 'pending', true, [
        'all' => [Operation::CREATE],
        'own' => [],
    ]],
    'approved guest outside guest mode' => ['guest', 'approved', false, [
        'all' => [Operation::CREATE, Operation::VIEW, Operation::LIST],
        'own' => [Operation::EDIT, Operation::DELETE, Operation::UPDATE],
    ]],
    'pending guest outside guest mode' => ['guest', 'pending', false, ['all' => [], 'own' => []]],
]);

it('answers every operation exactly as before', function (string $role, string $status, bool $guestMode, array $expected) {
    config(['redline.auth.guest' => $guestMode]);

    $caller = abilityTestUser($role, $status);
    $other = abilityTestUser('reporter');

    $shapes = [
        'no model' => [null, 'none'],
        'own report' => [(new Report)->forceFill(['author_id' => $caller->id]), 'own'],
        'another report' => [(new Report)->forceFill(['author_id' => $other->id]), 'other'],
        'own comment' => [(new Comment)->forceFill(['author_id' => $caller->id]), 'own'],
        'another comment' => [(new Comment)->forceFill(['author_id' => $other->id]), 'other'],
    ];

    foreach ($shapes as $label => [$model, $kind]) {
        foreach (Operation::cases() as $operation) {
            // A comment has no update rollup: the report write cells must never
            // judge it.
            $allowed = $model instanceof Comment && $operation === Operation::UPDATE
                ? false
                : in_array($operation, $expected['all'], true)
                    || ($kind !== 'none' && in_array($operation, $expected['rows'] ?? [], true))
                    || ($kind === 'own' && in_array($operation, $expected['own'], true));

            expect($caller->can($operation, $model))->toBe(
                $allowed,
                "{$role} {$status} guest-mode ".($guestMode ? 'on' : 'off').": {$operation->name} on {$label}",
            );
        }
    }
})->with('identities');

it('publishes exactly the closed cell inventory', function () {
    $byRoleAction = [];

    foreach (Abilities::inventory() as $role => $resources) {
        foreach ($resources as $resource => $actions) {
            foreach ($actions as $action => $scope) {
                $byRoleAction["{$resource}.{$action}"][$role] = $scope;
            }
        }
    }

    ksort($byRoleAction);

    $roles = ['guest', 'reporter', 'developer', 'admin'];
    $expected = [];

    foreach ([
        'report.list' => ['all', 'all', 'all', 'all'],
        'report.view' => ['all', 'all', 'all', 'all'],
        'report.create' => ['all', 'all', 'all', 'all'],
        'report.edit_body' => ['own', 'own', 'own', 'own'],
        'report.delete' => ['own', 'own', 'own', 'all'],
        'report.set_status' => ['own', 'own', 'all', 'all'],
        'report.move_pin' => ['own', 'own', 'all', 'all'],
        'report.assign_members' => ['own', 'own', 'all', 'all'],
        'report.assign_priority' => ['own', 'own', 'all', 'all'],
        'report.assign_due_at' => ['own', 'own', 'all', 'all'],
        'report.attach_media' => ['own', 'own', 'all', 'all'],
        'comment.list' => ['all', 'all', 'all', 'all'],
        'comment.view' => ['all', 'all', 'all', 'all'],
        'comment.create' => ['all', 'all', 'all', 'all'],
        'comment.edit_body' => ['own', 'own', 'own', 'own'],
        'comment.delete' => ['own', 'own', 'own', 'all'],
        'user.list' => ['all', 'all', 'all', 'all'],
        'user.view' => ['none', 'none', 'none', 'all'],
        'user.manage' => ['none', 'none', 'none', 'all'],
        'self.edit_profile' => ['all', 'all', 'all', 'all'],
    ] as $cell => $scopes) {
        $expected[$cell] = array_combine($roles, $scopes);
    }

    ksort($expected);

    expect($byRoleAction)->toBe($expected);
});

it('gives the wider status targets to developers and admins', function () {
    expect(Abilities::statusTargets(abilityTestUser('developer')))
        ->toBe([Status::NOTICED, Status::PROGRESS, Status::RESOLVED])
        ->and(Abilities::statusTargets(abilityTestUser('admin')))
        ->toBe([Status::NOTICED, Status::PROGRESS, Status::RESOLVED])
        ->and(Abilities::statusTargets(abilityTestUser('reporter')))
        ->toBe([Status::PROGRESS, Status::DONE]);
});

it('treats only an eligible caller removing exactly themselves as self-removal', function () {
    $reporter = abilityTestUser('reporter');
    $guest = abilityTestUser('guest');
    $pending = abilityTestUser('reporter', 'pending');

    expect(Abilities::isSelfRemoval($reporter, [$reporter->id]))->toBeTrue()
        ->and(Abilities::isSelfRemoval($reporter, [$reporter->id, $guest->id]))->toBeFalse()
        ->and(Abilities::isSelfRemoval($reporter, [$guest->id]))->toBeFalse()
        ->and(Abilities::isSelfRemoval($guest, [$guest->id]))->toBeFalse()
        ->and(Abilities::isSelfRemoval($pending, [$pending->id]))->toBeFalse();
});

it('names the last admin', function () {
    $first = abilityTestUser('admin');

    expect(Abilities::isLastAdmin($first))->toBeTrue();

    $second = abilityTestUser('admin');

    expect(Abilities::isLastAdmin($first))->toBeFalse()
        ->and(Abilities::isLastAdmin($second))->toBeFalse()
        ->and(Abilities::isLastAdmin(abilityTestUser('developer')))->toBeFalse();
});

it('keeps each surface email gate and the system gate on its own predicate', function () {
    $reporter = abilityTestUser('reporter');
    $developer = abilityTestUser('developer');
    $admin = abilityTestUser('admin');

    expect(Abilities::canViewUserEmail($reporter))->toBeFalse()
        ->and(Abilities::canViewUserEmail($developer))->toBeTrue()
        ->and(Abilities::canViewUserEmail($admin))->toBeTrue()
        ->and(Abilities::canViewMcpAuthorEmail($reporter))->toBeFalse()
        ->and(Abilities::canViewMcpAuthorEmail($developer))->toBeTrue()
        ->and(Abilities::canViewMcpUserListEmail($reporter))->toBeFalse()
        ->and(Abilities::canViewMcpUserListEmail($developer))->toBeTrue()
        ->and(Abilities::canViewSystem($reporter))->toBeFalse()
        ->and(Abilities::canViewSystem($developer))->toBeTrue()
        ->and(Abilities::shouldAutoAcknowledge($developer, (new Report)->forceFill(['status' => Status::NEW->value])))->toBeTrue()
        ->and(Abilities::shouldAutoAcknowledge($developer, (new Report)->forceFill(['status' => Status::NOTICED->value])))->toBeFalse()
        ->and(Abilities::shouldAutoAcknowledge($reporter, (new Report)->forceFill(['status' => Status::NEW->value])))->toBeFalse();
});

it('admits the shared guest only for reports while guest mode is on', function () {
    $guest = abilityTestUser('guest');

    config(['redline.auth.guest' => true]);
    expect(Abilities::isGuestSubmission($guest))->toBeTrue()
        ->and(Abilities::allows($guest, 'report', 'create'))->toBeTrue()
        ->and(Abilities::allows($guest, 'comment', 'create'))->toBeFalse()
        ->and(Abilities::allows($guest, 'report', 'view'))->toBeFalse();

    config(['redline.auth.guest' => false]);
    expect(Abilities::isGuestSubmission($guest))->toBeFalse()
        ->and(Abilities::allows($guest, 'report', 'view'))->toBeTrue();
});
