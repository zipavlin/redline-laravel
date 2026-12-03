<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Events\CommentBodyUpdated;
use Zipavlin\Redline\Events\CommentCreated;
use Zipavlin\Redline\Events\CommentDeleted;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Events;
use Zipavlin\Redline\Support\HtmlSanitizer;

/**
 * The comment read+write path, shared by the HTTP controller and the MCP tools.
 */
class CommentActions extends Action
{
    /**
     * A report's comment list, oldest first.
     */
    public function list(Request $request, Report $report): array
    {
        $user = $this->requestUser($request);

        if (! Abilities::allows($user, 'comment', 'list')) {
            throw new ForbiddenAction;
        }

        $this->assertReportView($user, $report);

        return $this->query($report)->get()->toArray();
    }

    /**
     * One page of the same list for the MCP envelope; the id tiebreak keeps
     * paging deterministic where created_at collides.
     *
     * @return LengthAwarePaginator<int, Comment>
     */
    public function page(User $user, Report $report, int $perPage, int $page): LengthAwarePaginator
    {
        if (! Abilities::allows($user, 'comment', 'list')) {
            throw new ForbiddenAction;
        }

        $this->assertReportView($user, $report);

        return $this->query($report)->orderBy('id')->paginate($perPage, page: $page);
    }

    /**
     * @return Builder<Comment>
     */
    private function query(Report $report): Builder
    {
        return app(Comment::class)
            ->with('author:id,name')
            ->where('report_id', $report->id)
            ->orderBy('created_at');
    }

    /**
     * Creates a comment; the feature gate, CREATE gate and body validation run in that order.
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(User $user, Report $report, array $payload): Comment
    {
        $this->assertFeature(Feature::COMMENTS);

        if (! Abilities::allows($user, 'comment', 'create')) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $this->assertReportView($user, $report);

        $validated = Validator::make($payload, self::createRules())->validate();

        $comment = app(Comment::class)->create([
            'report_id' => $report->id,
            'author_id' => $user->id,
            'body' => HtmlSanitizer::clean((string) $validated['body']),
        ]);

        $fresh = $comment->fresh();

        if ($fresh !== null) {
            Events::emit(new CommentCreated($user, $fresh, $report));

            foreach ($this->mentionedUsers($user, $fresh, (string) $fresh->body) as $mentioned) {
                Events::emit(new MemberMentioned($user, $mentioned, $fresh, $report));
            }

            $comment = $fresh;
        }

        return $comment->load('author');
    }

    /**
     * Rewrites a comment body; author only, the addressed parent pair must match,
     * and MCP has no edit surface.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateBody(Report $report, Comment $comment, User $user, array $payload): Comment
    {
        if (! Abilities::allows($user, 'comment', 'edit_body', $comment->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $this->assertReportView($user, $report);

        $this->assertRelationship($report, $comment);

        $validated = Validator::make($payload, ['body' => ['required', 'string']])->validate();
        $validated['body'] = HtmlSanitizer::clean((string) $validated['body']);

        $comment->update($validated);

        $fresh = $comment->fresh();

        if ($fresh !== null) {
            if ($comment->wasChanged('body')) {
                Events::emit(new CommentBodyUpdated($user, $fresh, $report));
            }

            foreach ($this->mentionedUsers($user, $fresh, (string) $fresh->body) as $mentioned) {
                Events::emit(new MemberMentioned($user, $mentioned, $fresh, $report));
            }

            $comment = $fresh;
        }

        return $comment->load('author');
    }

    /**
     * Deletes a comment; own or admin, and the addressed parent pair must match.
     */
    public function delete(Report $report, Comment $comment, User $user): void
    {
        if (! Abilities::allows($user, 'comment', 'delete', $comment->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $this->assertReportView($user, $report);

        $this->assertRelationship($report, $comment);

        $comment->delete();

        Events::emit(new CommentDeleted($user, $comment, $report));
    }

    /**
     * Comment reach rides the report: a caller who cannot view the report sees
     * none of its comments on any surface.
     */
    private function assertReportView(?User $user, Report $report): void
    {
        if (! Abilities::allows($user, 'report', 'view', $report->author_id)) {
            throw new ForbiddenAction;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function createRules(): array
    {
        return [
            'body' => ['required', 'string'],
        ];
    }
}
