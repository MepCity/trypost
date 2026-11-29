<?php

declare(strict_types=1);

namespace App\Marmara\Inbox\Http;

use App\Http\Controllers\Controller;
use App\Marmara\Inbox\Models\InboxItem;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An image of an inbox item, for readers without a TryPost session (Meta
 * fetching it for a WhatsApp image message, Echo, Hermes): only through the
 * temporary signed URL in the item's `media` (InboxMedia::signedUrl). The
 * file lives on a private disk, so /storage never serves it.
 */
class InboxMediaController extends Controller
{
    public function __invoke(string $item, int $n): Response
    {
        abort_unless(Str::isUuid($item), 404);
        $model = InboxItem::query()->find($item);
        $entry = $model !== null ? (array_values((array) data_get($model->meta, 'media', []))[$n] ?? null) : null;
        abort_unless(is_array($entry) && is_string($entry['path'] ?? null), 404);

        $bytes = Storage::disk((string) ($entry['disk'] ?? 'local'))->get($entry['path']);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="'.basename($entry['path']).'"',
            // The URL changes once a day and carries its own expiry.
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
