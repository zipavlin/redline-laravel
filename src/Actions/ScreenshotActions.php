<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Events\ScreenshotAttached;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Events;
use Zipavlin\Redline\Support\MediaFile;

/**
 * The screenshot path (read, upload, binary serve); a null result means
 * "not found" or "already exists", which the controller turns into its envelope.
 */
class ScreenshotActions extends Action
{
    public function __construct(private readonly StorageProvider $storage) {}

    /**
     * The report's one screenshot, or null when it has none.
     */
    public function get(User $user, Report $report): ?Screenshot
    {
        $this->assertAllowed($user, Operation::VIEW, $report);

        return app(Screenshot::class)
            ->where('report_id', $report->id)
            ->first();
    }

    /**
     * Uploads the report's PNG (max 5 MB); null when it already has one.
     */
    public function store(User $user, Report $report, Request $request): ?Screenshot
    {
        $this->assertFeature(Feature::SCREENSHOTS);

        if (! Abilities::allows($user, 'report', 'attach_media', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $existing = app(Screenshot::class)->where('report_id', $report->id)->first();

        if ($existing) {
            return null;
        }

        $request->validate([
            'screenshot' => ['required', 'file', 'mimes:png', 'max:5120'],
        ]);

        $id = (string) Str::orderedUuid();
        $path = $this->storage->storeScreenshot($request->file('screenshot'), $id);

        $screenshot = app(Screenshot::class)->create(['id' => $id, 'report_id' => $report->id, 'path' => $path]);

        Events::emit(new ScreenshotAttached($user, $screenshot, $report));

        return $screenshot;
    }

    /**
     * Serves the stored PNG; null when the row's stored name is unusable.
     */
    public function binary(User $user, Report $report, Screenshot $screenshot): ?BinaryFileResponse
    {
        $this->assertAllowed($user, Operation::VIEW, $report);
        $this->assertRelationship($report, $screenshot);

        $plainName = MediaFile::plainName($screenshot->path);

        if ($plainName === null) {
            return null;
        }

        return response()->file($this->absolutePath($plainName));
    }

    public function absolutePath(string $plainName): string
    {
        return $this->storage->screenshotPath().DIRECTORY_SEPARATOR.$plainName;
    }
}
