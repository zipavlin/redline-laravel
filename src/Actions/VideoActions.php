<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Events\VideoAttached;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Events;
use Zipavlin\Redline\Support\MediaFile;

/**
 * The video path (read, upload, binary serve); a null result means
 * "not found" or "already exists", which the controller turns into its envelope.
 */
class VideoActions extends Action
{
    public function __construct(private readonly StorageProvider $storage) {}

    /**
     * The report's one video, or null when it has none.
     */
    public function get(User $user, Report $report): ?Video
    {
        $this->assertAllowed($user, Operation::VIEW, $report);

        return app(Video::class)->where('report_id', $report->id)->first();
    }

    /**
     * Uploads the report's WebM (max 50 MB); null when it already has one.
     */
    public function store(User $user, Report $report, Request $request): ?Video
    {
        $this->assertFeature(Feature::VIDEOS);

        if (! Abilities::allows($user, 'report', 'attach_media', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $existing = app(Video::class)->where('report_id', $report->id)->first();

        if ($existing) {
            return null;
        }

        $request->validate([
            'video' => ['required', 'file', 'max:51200'],
        ]);

        $path = $this->storage->storeVideo($request->file('video'), Str::uuid());

        $video = app(Video::class)->create(['report_id' => $report->id, 'path' => $path]);

        Events::emit(new VideoAttached($user, $video, $report));

        return $video;
    }

    /**
     * Serves the stored WebM file.
     */
    public function binary(User $user, Report $report, Video $video): ?BinaryFileResponse
    {
        $this->assertAllowed($user, Operation::VIEW, $report);
        $this->assertRelationship($report, $video);

        $plainName = MediaFile::plainName($video->path);

        if ($plainName === null) {
            return null;
        }

        return response()->file($this->absolutePath($plainName));
    }

    public function absolutePath(string $plainName): string
    {
        return $this->storage->videoPath().DIRECTORY_SEPARATOR.$plainName;
    }
}
