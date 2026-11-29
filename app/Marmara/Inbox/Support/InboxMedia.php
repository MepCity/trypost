<?php

declare(strict_types=1);

namespace App\Marmara\Inbox\Support;

use App\Marmara\Inbox\InboxConfig;
use App\Marmara\Inbox\Models\InboxItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;

/**
 * The attachments of an item, read from what InboxMessageText kept in
 * `meta.source.attachments`: Zernio's list (`[{type, url, originalType}]`)
 * or Graph's `{data: [{image_data: {url, width, height}, video_data, ...}]}`.
 *
 * Images (photos, and stickers Meta renders as an image) are downloaded into
 * TryPost by InboxMediaFetcher (`meta.media`) and given out as temporary
 * signed URLs of the `marmara.inbox.media` route; the network's CDN links
 * expire. Other attachments (video, audio, files, GIFs) are only passed on
 * with the network's own URL (`hosted: false`, it may stop working).
 */
final class InboxMedia
{
    public const string ROUTE = 'marmara.inbox.media';

    /**
     * Every attachment with a usable URL, in the order the network gave them.
     *
     * @param  array<string, mixed>|null  $meta
     * @return list<array{type: string, url: string, width: int|null, height: int|null}>
     */
    public static function sources(?array $meta): array
    {
        $attachments = data_get($meta, 'source.attachments');

        if (! is_array($attachments)) {
            return [];
        }

        // Graph keeps the edge (`{data: [...]}`), Zernio a plain list.
        $list = is_array($attachments['data'] ?? null) ? $attachments['data'] : $attachments;
        $sources = [];

        foreach (array_values(array_filter($list, 'is_array')) as $attachment) {
            $source = is_array($attachment['image_data'] ?? null) || is_array($attachment['video_data'] ?? null) || isset($attachment['file_url'])
                ? self::graph($attachment)
                : self::zernio($attachment);

            if ($source !== null) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * The images to download: at most `$limit`, the rest are left out.
     *
     * @param  array<string, mixed>|null  $meta
     * @return array<int, array{type: string, url: string, width: int|null, height: int|null}> keyed by their index in sources()
     */
    public static function images(?array $meta, int $limit): array
    {
        $images = array_filter(self::sources($meta), fn (array $source): bool => $source['type'] === 'image');

        return array_slice($images, 0, max(0, $limit), preserve_keys: true);
    }

    /**
     * The `media` of the contract item: the images TryPost holds, as signed
     * URLs, then the other attachments with the network's URL. An image not
     * downloaded (yet) is left out.
     *
     * @return list<array{type: string, url: string, width: int|null, height: int|null, hosted: bool}>
     */
    public static function payload(InboxItem $item): array
    {
        $media = [];

        foreach (array_values((array) data_get($item->meta, 'media', [])) as $n => $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null)) {
                continue;
            }

            $media[] = [
                'type' => 'image',
                'url' => self::signedUrl($item, $n),
                'width' => isset($entry['width']) ? (int) $entry['width'] : null,
                'height' => isset($entry['height']) ? (int) $entry['height'] : null,
                'hosted' => true,
            ];
        }

        foreach (self::sources($item->meta) as $source) {
            if ($source['type'] !== 'image') {
                $media[] = [...$source, 'hosted' => false];
            }
        }

        return $media;
    }

    /**
     * A temporary signed URL of the n-th stored image. Valid for
     * MARMARA_INBOX_MEDIA_URL_DAYS, rounded up to the next midnight (UTC), so
     * the same image has the same URL all day long (Echo caches media by URL).
     */
    public static function signedUrl(InboxItem $item, int $n): string
    {
        $expires = CarbonImmutable::now('UTC')->startOfDay()->addDays(app(InboxConfig::class)->mediaUrlDays() + 1);

        return URL::temporarySignedRoute(self::ROUTE, $expires, ['item' => $item->id, 'n' => $n]);
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @return array{type: string, url: string, width: int|null, height: int|null}|null
     */
    private static function graph(array $attachment): ?array
    {
        $image = $attachment['image_data'] ?? null;

        if (is_array($image)) {
            $gif = self::url($image['animated_gif_url'] ?? null);
            $url = self::url($image['url'] ?? null);

            // An animated GIF stays a link; its still `url` is not the GIF.
            if ($gif !== null && ! (bool) ($image['render_as_sticker'] ?? false)) {
                return self::source('gif', $gif, $image);
            }

            return $url === null ? null : self::source('image', $url, $image);
        }

        $video = $attachment['video_data'] ?? null;

        if (is_array($video)) {
            $url = self::url($video['url'] ?? null);

            return $url === null ? null : self::source('video', $url, $video);
        }

        $url = self::url($attachment['file_url'] ?? null);

        if ($url === null) {
            return null;
        }

        return self::source(str_starts_with((string) ($attachment['mime_type'] ?? ''), 'audio/') ? 'audio' : 'file', $url, []);
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @return array{type: string, url: string, width: int|null, height: int|null}|null
     */
    private static function zernio(array $attachment): ?array
    {
        $type = strtolower((string) ($attachment['type'] ?? ''));
        $original = strtolower((string) ($attachment['originalType'] ?? ''));
        $url = self::url($attachment['url'] ?? null) ?? self::url(data_get($attachment, 'payload.url'));

        // A story mention or a shared post is a link to content, not a file the person sent.
        if ($url === null || in_array($original, ['story_mention', 'ig_story', 'ig_reel', 'reel', 'clip', 'ig_post', 'post', 'share', 'media_share'], true)) {
            return null;
        }

        $kind = match ($type) {
            'image', 'photo', 'sticker' => 'image',
            'gif', 'video', 'audio', 'file' => $type,
            default => null,
        };

        return $kind === null ? null : self::source($kind, $url, $attachment);
    }

    /**
     * @param  array<string, mixed>  $size
     * @return array{type: string, url: string, width: int|null, height: int|null}
     */
    private static function source(string $type, string $url, array $size): array
    {
        $dimension = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;

        return ['type' => $type, 'url' => $url, 'width' => $dimension($size['width'] ?? null), 'height' => $dimension($size['height'] ?? null)];
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^https?://#i', $value) === 1 ? $value : null;
    }
}
