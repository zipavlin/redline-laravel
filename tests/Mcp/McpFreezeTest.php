<?php

use Zipavlin\Redline\Mcp\Tools\CommentCreateTool;
use Zipavlin\Redline\Mcp\Tools\ReportUpdateStatusTool;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;

it('refuses comment_create on an archived report', function () {
    $developer = makeMcpCallerUser('developer');
    $report = createMcpReport($developer);

    $report->delete();

    $text = mcpToolText(mcpToolRun(CommentCreateTool::class, [
        'report' => $report->id,
        'body' => 'Nope.',
    ], $developer));

    expect($text)->toBe('Forbidden.')
        ->and(Comment::query()->where('report_id', $report->id)->count())->toBe(0);
});

it('refuses report_update_status on an archived report', function () {
    $developer = makeMcpCallerUser('developer');
    $report = createMcpReport($developer);

    $report->delete();

    $text = mcpToolText(mcpToolRun(ReportUpdateStatusTool::class, [
        'report' => $report->id,
        'status' => 'noticed',
    ], $developer));

    expect($text)->toBe('Forbidden.')
        ->and(Report::withTrashed()->find($report->id)->status)->toBe('new');
});
