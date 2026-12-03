<?php

use Zipavlin\Redline\Mcp\Tools\ReportGetTool;
use Zipavlin\Redline\Mcp\Tools\ReportListTool;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;

it('report_get resolves an archived report with its comments and media', function () {
    $developer = makeMcpCallerUser('developer');
    $report = createMcpReport($developer);
    app(Comment::class)->create(['report_id' => $report->id, 'author_id' => $developer->id, 'body' => 'kept']);
    app(Screenshot::class)->create(['report_id' => $report->id, 'path' => 'kept.png']);

    $report->delete();

    $payload = mcpToolPayload(mcpToolRun(ReportGetTool::class, ['report' => $report->id], $developer));

    expect($payload['id'])->toBe($report->id)
        ->and($payload['deleted_at'])->not->toBeNull()
        ->and($payload['comments_count'])->toBe(1)
        ->and($payload['screenshot']['url'])->toBeString();
});

it('refuses mark_noticed on an archived report', function () {
    $developer = makeMcpCallerUser('developer');
    $report = createMcpReport($developer);

    $report->delete();

    $text = mcpToolText(mcpToolRun(ReportGetTool::class, ['report' => $report->id, 'mark_noticed' => true], $developer));

    expect($text)->toBe('Forbidden.')
        ->and(Report::withTrashed()->find($report->id)->status)->toBe('new');
});

it('refuses mark_noticed to a non-developer before it reads the archived state', function () {
    $reporter = makeMcpCallerUser('reporter');
    $report = createMcpReport($reporter);

    $report->delete();

    $text = mcpToolText(mcpToolRun(ReportGetTool::class, ['report' => $report->id, 'mark_noticed' => true], $reporter));

    expect($text)->toBe('Only developers may mark a report noticed.');
});

it('report_list excludes archived reports unless asked for them', function () {
    $developer = makeMcpCallerUser('developer');
    $live = createMcpReport($developer);
    $archived = createMcpReport($developer);

    $archived->delete();

    $default = mcpToolPayload(mcpToolRun(ReportListTool::class, [], $developer));

    expect($default['meta']['total'])->toBe(1)
        ->and($default['data'][0]['id'])->toBe($live->id);

    $withArchived = mcpToolPayload(mcpToolRun(ReportListTool::class, ['archived' => true], $developer));

    expect($withArchived['meta']['total'])->toBe(1)
        ->and($withArchived['data'][0]['id'])->toBe($archived->id)
        ->and($withArchived['data'][0]['deleted_at'])->not->toBeNull();
});
