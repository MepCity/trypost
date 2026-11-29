<?php

declare(strict_types=1);

namespace App\Marmara\Inbox\Jobs;

use App\Marmara\Inbox\Media\InboxMediaFetcher;
use App\Marmara\Inbox\Models\InboxItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Downloads the images of one inbox item in the background: an item stored
 * without a webhook (an old one, or a refreshed one), or one whose CDN was
 * too slow for the webhook. A CDN that is down or slow is tried again later
 * (BACKOFF); after the last try the missing images are skipped for good.
 * Images already stored are never fetched again.
 */
class FetchInboxItemMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds before each retry. */
    public const array BACKOFF = [60, 300, 900, 3600];

    public int $tries = 5;

    public int $timeout = 180;

    public function __construct(public string $itemId) {}

    public function handle(InboxMediaFetcher $media): void
    {
        $item = InboxItem::query()->find($this->itemId);

        if ($item === null || $media->fetch($item)) {
            return;
        }

        if ($this->attempts() >= $this->tries) {
            $media->giveUp($item);

            return;
        }

        $this->release(self::BACKOFF[min($this->attempts() - 1, count(self::BACKOFF) - 1)]);
    }

    public function failed(?Throwable $exception): void
    {
        $item = InboxItem::query()->find($this->itemId);

        if ($item !== null) {
            app(InboxMediaFetcher::class)->giveUp($item);
        }
    }
}
