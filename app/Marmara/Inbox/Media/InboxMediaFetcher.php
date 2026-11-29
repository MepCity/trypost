<?php

declare(strict_types=1);

namespace App\Marmara\Inbox\Media;

use App\Marmara\Inbox\InboxConfig;
use App\Marmara\Inbox\Jobs\FetchInboxItemMedia;
use App\Marmara\Inbox\Models\InboxItem;
use App\Marmara\Inbox\Support\InboxMedia;
use App\Services\Http\SafeHttpFetcher;
use App\Support\HeicConverter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Downloads the images of an inbox item (its network's CDN links expire)
 * into `inbox-media/<uuid>.jpg` on MARMARA_INBOX_MEDIA_DISK and records them
 * in `meta.media` (`[{type, path, disk, mime, bytes, width, height, source}]`,
 * `source` = the attachment's index in InboxMedia::sources()). Images that
 * can never be stored (gone, not an image, over the size cap) go to
 * `meta.media_skipped` with the reason; a CDN that is down or slow is left
 * for FetchInboxItemMedia to retry.
 *
 * Every download goes through SafeHttpFetcher's SSRF guard with a byte cap.
 * A JPEG WhatsApp takes as is (≤ 2560 px, ≤ 5 MB) is kept byte for byte;
 * anything else (PNG, WebP, HEIC, a larger JPEG) is re-encoded as an upright
 * JPEG, so every stored file is one WhatsApp and the browser can show.
 *
 * Bound as `scoped`: the sync budget (SYNC_BUDGET_SECONDS for all items of
 * one queue job or request) starts again with every job and request.
 */
class InboxMediaFetcher
{
    public const string DIRECTORY = 'inbox-media';

    /** What one sync job (or webhook request) may wait for images in all, before the rest goes to the background. */
    public const int SYNC_BUDGET_SECONDS = 30;

    private const int MAX_EDGE = 2560;

    private const int MAX_PIXELS = 50_000_000;

    /** WhatsApp's limit for an image sent by link or upload. */
    private const int WHATSAPP_IMAGE_BYTES = 5 * 1024 * 1024;

    private const int REQUEST_TIMEOUT_SECONDS = 30;

    private float $syncSpent = 0.0;

    public function __construct(
        private readonly InboxConfig $config,
        private readonly SafeHttpFetcher $http,
    ) {}

    /**
     * The item has images to download and has not been tried yet.
     */
    public function needsFetch(InboxItem $item): bool
    {
        return $this->config->mediaEnabled()
            && data_get($item->meta, 'media_attempted_at') === null
            && InboxMedia::images($item->meta, $this->config->mediaMaxPerItem()) !== [];
    }

    /**
     * Before `inbox.item_received`: the item's images, downloaded right now
     * within MARMARA_INBOX_MEDIA_SYNC_SECONDS (and what is left of the
     * job's budget), so the webhook carries them. Whatever is not done by
     * then is queued, and the webhook goes out without it. Never throws.
     */
    public function prepareForWebhook(InboxItem $item): void
    {
        if (! $this->needsFetch($item)) {
            return;
        }

        $seconds = min((float) $this->config->mediaSyncSeconds(), self::SYNC_BUDGET_SECONDS - $this->syncSpent);

        if ($seconds < 1) {
            $this->queue($item);

            return;
        }

        $started = microtime(true);

        try {
            $complete = $this->fetch($item, CarbonImmutable::now()->addSeconds((int) $seconds));
        } catch (Throwable $exception) {
            Log::warning('Marmara inbox media could not be fetched before the webhook', ['item' => $item->id, 'error' => $exception->getMessage()]);
            $complete = false;
        } finally {
            $this->syncSpent += microtime(true) - $started;
        }

        if (! $complete) {
            $this->queue($item);
        }
    }

    /**
     * Downloads the images to FetchInboxItemMedia (an item stored without a
     * webhook, or one whose CDN was too slow for the webhook).
     */
    public function queue(InboxItem $item): void
    {
        if (data_get($item->meta, 'media_attempted_at') === null) {
            $this->record($item, [], []);
        }

        FetchInboxItemMedia::dispatch($item->id);
    }

    /**
     * Downloads every image of the item not stored or skipped yet.
     *
     * @return bool true when nothing is left to retry (every image stored or skipped for good)
     */
    public function fetch(InboxItem $item, ?CarbonInterface $deadline = null): bool
    {
        $images = InboxMedia::images($item->meta, $this->config->mediaMaxPerItem());
        $done = $this->doneSources($item->meta);
        $stored = [];
        $skipped = [];
        $pending = false;

        foreach ($images as $index => $image) {
            if (in_array($index, $done, true)) {
                continue;
            }

            if ($deadline !== null && CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $pending = true;

                break;
            }

            $result = $this->download($image['url'], $deadline);

            if ($result['status'] === 'stored') {
                $stored[] = [...$result['entry'], 'source' => $index];
            } elseif ($result['status'] === 'skipped') {
                $skipped[] = ['source' => $index, 'reason' => $result['reason']];
            } else {
                $pending = true;
                Log::info('Marmara inbox media download will be retried', ['item' => $item->id, 'source' => $index, 'reason' => $result['reason']]);
            }
        }

        $this->record($item, $stored, $skipped);

        return ! $pending;
    }

    /**
     * The retries ran out: the images still missing are skipped for good.
     */
    public function giveUp(InboxItem $item): void
    {
        $done = $this->doneSources($item->meta);
        $skipped = [];

        foreach (array_keys(InboxMedia::images($item->meta, $this->config->mediaMaxPerItem())) as $index) {
            if (! in_array($index, $done, true)) {
                $skipped[] = ['source' => $index, 'reason' => 'unreachable'];
            }
        }

        $this->record($item, [], $skipped);
    }

    /**
     * @return array{status: 'stored', entry: array<string, mixed>}|array{status: 'skipped'|'retry', reason: string}
     */
    private function download(string $url, ?CarbonInterface $deadline): array
    {
        $max = $this->config->mediaMaxBytes();
        $tooLarge = false;

        try {
            $request = $this->http->limitTransfer(
                $this->http->guardedRequest($url, followRedirects: true, deadline: $deadline),
                $max,
                $deadline,
                self::REQUEST_TIMEOUT_SECONDS,
                function () use (&$tooLarge): void {
                    $tooLarge = true;
                },
            );
            $response = $request->accept('image/*')->get($url);
        } catch (ConnectionException $exception) {
            return ['status' => 'retry', 'reason' => 'connection: '.Str::limit($exception->getMessage(), 200)];
        } catch (Throwable $exception) {
            return $tooLarge
                ? ['status' => 'skipped', 'reason' => 'too_large']
                : ['status' => 'retry', 'reason' => Str::limit($exception->getMessage(), 200)];
        }

        $status = $response->status();

        if ($status === 408 || $status === 429 || $status >= 500) {
            return ['status' => 'retry', 'reason' => "http_{$status}"];
        }

        if (! $response->successful()) {
            // 403/404/410: the signed link expired or the message is gone.
            return ['status' => 'skipped', 'reason' => "http_{$status}"];
        }

        $body = $response->body();

        if (strlen($body) > $max) {
            return ['status' => 'skipped', 'reason' => 'too_large'];
        }

        if ($body === '') {
            return ['status' => 'retry', 'reason' => 'empty body'];
        }

        try {
            $jpeg = $this->jpeg($body, (string) $response->header('Content-Type'));
        } catch (Throwable $exception) {
            return ['status' => 'skipped', 'reason' => 'not_an_image'];
        }

        if ($jpeg === null) {
            return ['status' => 'skipped', 'reason' => 'not_an_image'];
        }

        $size = @getimagesizefromstring($jpeg);
        $path = self::DIRECTORY.'/'.Str::uuid()->toString().'.jpg';

        if (! Storage::disk($this->config->mediaDisk())->put($path, $jpeg)) {
            return ['status' => 'retry', 'reason' => 'storage write failed'];
        }

        return ['status' => 'stored', 'entry' => [
            'type' => 'image',
            'path' => $path,
            'disk' => $this->config->mediaDisk(),
            'mime' => 'image/jpeg',
            'bytes' => strlen($jpeg),
            'width' => $size !== false ? $size[0] : null,
            'height' => $size !== false ? $size[1] : null,
        ]];
    }

    /**
     * The image as a JPEG WhatsApp takes, or null when it is not an image
     * (or too large to decode safely).
     */
    private function jpeg(string $body, string $contentType): ?string
    {
        $info = @getimagesizefromstring($body);

        if ($info === false) {
            return HeicConverter::isHeicMime($contentType) && HeicConverter::available() ? $this->heicToJpeg($body) : null;
        }

        [$width, $height, $type] = $info;

        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            return null;
        }

        if ($type === IMAGETYPE_JPEG && max($width, $height) <= self::MAX_EDGE && strlen($body) <= self::WHATSAPP_IMAGE_BYTES) {
            return $body;
        }

        $image = (new ImageManager(GdDriver::class))->decodeBinary($body);

        try {
            $image->orient();
        } catch (Throwable) {
            // No readable EXIF: the pixels stay as they are.
        }

        $image->scaleDown(self::MAX_EDGE, self::MAX_EDGE);

        return (string) $image->encode(new JpegEncoder(quality: 85));
    }

    private function heicToJpeg(string $body): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'inbox_heic_');

        try {
            File::put($path, $body);
            $jpeg = HeicConverter::toJpeg($path);
        } finally {
            File::delete($path);
        }

        // A large HEIC decodes to a large JPEG: fit it like any other image.
        return $this->jpeg($jpeg, 'image/jpeg');
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return list<int>
     */
    private function doneSources(?array $meta): array
    {
        return array_values(array_map(
            fn (array $entry): int => (int) ($entry['source'] ?? -1),
            array_filter([...(array) data_get($meta, 'media', []), ...(array) data_get($meta, 'media_skipped', [])], 'is_array'),
        ));
    }

    /**
     * Adds what this run stored and skipped to the item under its row lock
     * (a parallel run, or a sync refreshing the meta, may have written in the
     * meantime). A source another run stored first is dropped, file and all.
     *
     * @param  list<array<string, mixed>>  $stored
     * @param  list<array{source: int, reason: string}>  $skipped
     */
    private function record(InboxItem $item, array $stored, array $skipped): void
    {
        $orphans = [];

        DB::transaction(function () use ($item, $stored, $skipped, &$orphans): void {
            $fresh = InboxItem::query()->lockForUpdate()->find($item->id);

            if ($fresh === null) {
                $orphans = $stored;

                return;
            }

            $meta = $fresh->meta ?? [];
            $media = array_values(array_filter((array) ($meta['media'] ?? []), 'is_array'));
            $skips = array_values(array_filter((array) ($meta['media_skipped'] ?? []), 'is_array'));
            $done = $this->doneSources($meta);

            foreach ($stored as $entry) {
                if (in_array($entry['source'], $done, true)) {
                    $orphans[] = $entry;

                    continue;
                }

                $media[] = $entry;
                $done[] = $entry['source'];
            }

            foreach ($skipped as $entry) {
                if (! in_array($entry['source'], $done, true)) {
                    $skips[] = $entry;
                    $done[] = $entry['source'];
                }
            }

            $meta = [
                ...$meta,
                'media' => $media,
                'media_skipped' => $skips,
                'media_attempted_at' => $meta['media_attempted_at'] ?? CarbonImmutable::now('UTC')->toIso8601String(),
            ];

            $fresh->meta = $meta;
            $fresh->save();

            $item->meta = $meta;
            $item->syncOriginalAttribute('meta');
        });

        foreach ($orphans as $entry) {
            Storage::disk((string) $entry['disk'])->delete((string) $entry['path']);
        }
    }
}
