<?php

declare(strict_types=1);

use App\Enums\Webhook\EventType;
use App\Jobs\DispatchWebhook;
use App\Marmara\Inbox\InboxItemStore;
use App\Marmara\Inbox\InboxProviders;
use App\Marmara\Inbox\Jobs\FetchInboxItemMedia;
use App\Marmara\Inbox\Media\InboxMediaFetcher;
use App\Marmara\Inbox\Models\InboxItem;
use App\Marmara\Inbox\Providers\InboxItemData;
use App\Marmara\Inbox\Support\InboxMedia;
use App\Marmara\Inbox\Support\InboxMessageText;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    fakePublicDns();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00 UTC'));

    config()->set('trypost.platforms.instagram.graph_api', 'https://graph.instagram.com/v25.0');
    config()->set('marmara-inbox.enabled', true);
    config()->set('marmara-inbox.providers.instagram', true);
    config()->set('marmara-inbox.media.disk', 'local');

    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['user_id' => $this->user->id]);
    $this->instagram = SocialAccount::factory()->instagram()->create([
        'workspace_id' => $this->workspace->id,
        'platform_user_id' => '17841400000000001',
        'username' => 'marmaraai',
        'scopes' => ['instagram_business_basic', 'instagram_business_manage_comments', 'instagram_business_manage_messages'],
        'token_expires_at' => now()->addDays(50),
    ]);
    Webhook::factory()->create(['workspace_id' => $this->workspace->id, 'events' => [EventType::InboxItemReceived->value]]);

    // Keep the fake file in a variable: its temp file goes away once the object does.
    $jpeg = UploadedFile::fake()->image('a.jpg', 40, 30);
    $this->jpeg = file_get_contents($jpeg->getRealPath());
});

/**
 * Stores a DM the way a provider does: the message rendered by
 * InboxMessageText (Graph, or Zernio with `$zernio`), received a minute ago.
 *
 * @param  array<string, mixed>  $message
 */
function inboxMediaIngest(object $test, array $message, string $id = 'm_photo', bool $zernio = false, ?CarbonImmutable $at = null): InboxItem
{
    $rendered = $zernio ? InboxMessageText::zernio($message) : InboxMessageText::graph($message);
    $at ??= CarbonImmutable::now()->subMinute();

    app(InboxItemStore::class)->ingest($test->instagram, app(InboxProviders::class)->for($test->instagram), new InboxItemData(
        kind: InboxItem::KIND_MESSAGE,
        externalId: $id,
        receivedAt: $at,
        text: $rendered['text'],
        threadId: 'conv1',
        authorId: '556',
        authorName: 'zirve',
        authorHandle: 'zirve',
        replyWindowEndsAt: $at->addHours(24),
        meta: $rendered['meta'],
    ));

    return InboxItem::query()->where('external_id', $id)->sole();
}

/**
 * @return array<string, mixed>
 */
function inboxMediaGraphPhoto(string $url = 'https://cdn.example/ig/a.jpg?oh=1'): array
{
    return [
        'id' => 'm_photo', 'created_time' => '2026-11-17T11:59:00+0000', 'from' => ['id' => '556', 'username' => 'zirve'], 'message' => 'Afiş',
        'attachments' => ['data' => [['id' => 'a1', 'image_data' => ['url' => $url, 'width' => 40, 'height' => 30]]]],
    ];
}

/**
 * The `item` of the inbox.item_received webhooks queued so far.
 *
 * @return list<array<string, mixed>>
 */
function inboxMediaWebhookItems(): array
{
    return Queue::pushed(DispatchWebhook::class)
        ->filter(fn (DispatchWebhook $job): bool => $job->eventType === EventType::InboxItemReceived->value)
        ->map(fn (DispatchWebhook $job): array => $job->payload['item'])
        ->values()
        ->all();
}

test('a dm photo is stored in trypost before the webhook, which carries its signed url', function () {
    Http::fake(['cdn.example/ig/a.jpg*' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

    $item = inboxMediaIngest($this, inboxMediaGraphPhoto());

    $entry = $item->meta['media'][0];
    expect($item->text)->toBe("Afiş\n🖼️ Görsel gönderdi")
        ->and($item->meta['media'])->toHaveCount(1)
        ->and($entry['path'])->toMatch('#^inbox-media/[0-9a-f-]{36}\.jpg$#')
        ->and($entry['source'])->toBe(0)
        ->and([$entry['width'], $entry['height'], $entry['mime']])->toBe([40, 30, 'image/jpeg'])
        ->and($item->meta['media_attempted_at'])->toBe('2026-11-17T12:00:00+00:00');
    // The original JPEG, byte for byte (small enough for WhatsApp as is).
    expect(Storage::disk('local')->get($entry['path']))->toBe($this->jpeg);

    $items = inboxMediaWebhookItems();
    expect($items)->toHaveCount(1)
        ->and($items[0]['media'])->toHaveCount(1)
        ->and($items[0]['media'][0])->toMatchArray(['type' => 'image', 'width' => 40, 'height' => 30, 'hosted' => true])
        ->and($items[0]['media'][0]['url'])->toStartWith(url("/inbox-media/{$item->id}/0").'?expires=')
        ->and($items[0]['media'][0]['url'])->toContain('&signature=')
        ->and($items[0]['media'][0]['url'])->not->toContain('cdn.example');
    Queue::assertNotPushed(FetchInboxItemMedia::class);
    Http::assertSentCount(1);
});

test('the signed route serves the image and refuses unsigned, tampered and expired urls', function () {
    Http::fake(['cdn.example/ig/a.jpg*' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg'])]);
    $item = inboxMediaIngest($this, inboxMediaGraphPhoto());
    $signed = InboxMedia::signedUrl($item, 0);

    $this->get($signed)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($this->get($signed)->getContent())->toBe($this->jpeg);

    $this->get(strtok($signed, '?'))->assertForbidden();
    $this->get(str_replace("/{$item->id}/0?", "/{$item->id}/1?", $signed))->assertForbidden();
    // Signed, but there is no second image.
    $this->get(InboxMedia::signedUrl($item, 1))->assertNotFound();

    // Valid for 7 days (until 2026-11-24 12:00), rounded up to the next midnight; then refused.
    $this->travelTo(CarbonImmutable::parse('2026-11-24 23:59:00 UTC'));
    $this->get($signed)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 00:00:01 UTC'));
    $this->get($signed)->assertForbidden();

    // Off with the module.
    config()->set('marmara-inbox.enabled', false);
    $this->get(InboxMedia::signedUrl($item, 0))->assertNotFound();
});

test('a png is stored as a jpeg', function () {
    $pngFile = UploadedFile::fake()->image('a.png', 60, 20);
    $png = file_get_contents($pngFile->getRealPath());
    Http::fake(['cdn.example/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

    $item = inboxMediaIngest($this, inboxMediaGraphPhoto('https://cdn.example/ig/a.png'));

    $stored = Storage::disk('local')->get($item->meta['media'][0]['path']);
    expect(substr($stored, 0, 3))->toBe("\xFF\xD8\xFF")
        ->and(getimagesizefromstring($stored)[2])->toBe(IMAGETYPE_JPEG)
        ->and([$item->meta['media'][0]['width'], $item->meta['media'][0]['height']])->toBe([60, 20]);
});

test('at most four images per item and none over the size cap are stored; a video keeps its own url', function () {
    config()->set('marmara-inbox.media.max_mb', 1);
    Http::fake([
        // The first matching stub wins: the oversized image before the catch-all.
        'cdn.example/z/2.jpg' => Http::response(str_repeat("\xFF", 1024 * 1024 + 10), 200, ['Content-Type' => 'image/jpeg']),
        'cdn.example/*' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg']),
    ]);
    $attachments = [
        ['id' => 'v', 'type' => 'video', 'url' => 'https://cdn.example/z/clip.mp4'],
        ...array_map(fn (int $n): array => ['id' => "i{$n}", 'type' => 'image', 'url' => "https://cdn.example/z/{$n}.jpg"], range(1, 6)),
    ];

    $item = inboxMediaIngest($this, ['id' => 'zmsg', 'message' => null, 'attachments' => $attachments], 'zmsg', zernio: true);

    // Sources 1..4 are the first four images; 2 is too large; 5 and 6 are never asked for.
    expect(array_column($item->meta['media'], 'source'))->toBe([1, 3, 4])
        ->and($item->meta['media_skipped'])->toEqual([['source' => 2, 'reason' => 'too_large']])
        ->and(Storage::disk('local')->allFiles('inbox-media'))->toHaveCount(3);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/z/5.jpg') || str_contains($request->url(), '/z/6.jpg') || str_contains($request->url(), 'clip.mp4'));

    $media = inboxMediaWebhookItems()[0]['media'];
    expect(array_column($media, 'type'))->toBe(['image', 'image', 'image', 'video'])
        ->and(array_column($media, 'hosted'))->toBe([true, true, true, false])
        ->and($media[3]['url'])->toBe('https://cdn.example/z/clip.mp4');
    Queue::assertNotPushed(FetchInboxItemMedia::class);
});

test('a cdn that is down does not hold the webhook back; the job stores the image later', function () {
    Http::fake(['cdn.example/*' => Http::sequence()
        ->push('', 503)
        ->pushFailedConnection()
        ->push($this->jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

    $item = inboxMediaIngest($this, inboxMediaGraphPhoto());

    // The webhook went out at once, without the image, and the download is queued.
    expect(inboxMediaWebhookItems())->toHaveCount(1)
        ->and(inboxMediaWebhookItems()[0]['media'])->toBe([])
        ->and($item->meta['media'])->toBe([])
        ->and($item->meta['media_skipped'])->toEqual([]);
    Queue::assertPushed(FetchInboxItemMedia::class, fn (FetchInboxItemMedia $job): bool => $job->itemId === $item->id);

    // First retry: the connection fails, nothing stored, tried again later.
    (new FetchInboxItemMedia($item->id))->handle(app(InboxMediaFetcher::class));
    expect($item->fresh()->meta['media'])->toBe([]);

    // Second retry: stored; the API and MCP now give its signed url.
    (new FetchInboxItemMedia($item->id))->handle(app(InboxMediaFetcher::class));
    $item->refresh();
    expect($item->meta['media'])->toHaveCount(1)
        ->and(InboxMedia::payload($item)[0]['url'])->toStartWith(url("/inbox-media/{$item->id}/0"));
    Storage::disk('local')->assertExists($item->meta['media'][0]['path']);

    // Done: another run fetches nothing.
    (new FetchInboxItemMedia($item->id))->handle(app(InboxMediaFetcher::class));
    Http::assertSentCount(3);
    expect(Storage::disk('local')->allFiles('inbox-media'))->toHaveCount(1);
});

test('a link that is gone is skipped for good, and retries that run out give up', function () {
    Http::fake([
        'cdn.example/gone.jpg' => Http::response('', 404),
        'cdn.example/html.jpg' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
        'cdn.example/down.jpg' => Http::response('', 500),
    ]);

    $gone = inboxMediaIngest($this, inboxMediaGraphPhoto('https://cdn.example/gone.jpg'), 'm_gone');
    $html = inboxMediaIngest($this, inboxMediaGraphPhoto('https://cdn.example/html.jpg'), 'm_html');

    expect($gone->meta['media_skipped'])->toEqual([['source' => 0, 'reason' => 'http_404']])
        ->and($html->meta['media_skipped'])->toEqual([['source' => 0, 'reason' => 'not_an_image']]);
    Queue::assertNotPushed(FetchInboxItemMedia::class);

    $down = inboxMediaIngest($this, inboxMediaGraphPhoto('https://cdn.example/down.jpg'), 'm_down');
    Queue::assertPushed(FetchInboxItemMedia::class, 1);
    $job = new FetchInboxItemMedia($down->id);
    $job->failed(new RuntimeException('Max attempts'));

    expect($down->fresh()->meta['media_skipped'])->toEqual([['source' => 0, 'reason' => 'unreachable']])
        ->and(InboxMedia::payload($down->fresh()))->toBe([]);
});

test('an item without images is announced as before and fetches nothing', function () {
    Http::fake();

    $item = inboxMediaIngest($this, ['id' => 'm_text', 'message' => 'Kulübe nasıl katılırım?'], 'm_text');

    expect($item->meta)->toBe(['message_parts' => ['text']])
        ->and(inboxMediaWebhookItems())->toHaveCount(1)
        ->and(inboxMediaWebhookItems()[0]['media'])->toBe([]);
    Http::assertNothingSent();
    Queue::assertNotPushed(FetchInboxItemMedia::class);
});

test('an old item stored without a webhook gets its images in the background', function () {
    Http::fake(['cdn.example/*' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

    $item = inboxMediaIngest($this, inboxMediaGraphPhoto(), at: CarbonImmutable::now()->subDays(3));

    expect(inboxMediaWebhookItems())->toBe([])
        ->and($item->meta['media_attempted_at'])->toBe('2026-11-17T12:00:00+00:00');
    Http::assertNothingSent();
    Queue::assertPushed(FetchInboxItemMedia::class, 1);

    (new FetchInboxItemMedia($item->id))->handle(app(InboxMediaFetcher::class));
    expect($item->fresh()->meta['media'])->toHaveCount(1);

    // Read again by the next sync: not queued a second time.
    inboxMediaIngest($this, inboxMediaGraphPhoto(), at: CarbonImmutable::now()->subDays(3));
    Queue::assertPushed(FetchInboxItemMedia::class, 1);
});

test('the sources of graph and zernio attachments', function () {
    expect(InboxMedia::sources(['source' => ['attachments' => ['data' => [
        ['image_data' => ['url' => 'https://cdn.example/s.png', 'render_as_sticker' => true]],
        ['image_data' => ['url' => 'https://cdn.example/still.jpg', 'animated_gif_url' => 'https://cdn.example/a.gif']],
        ['video_data' => ['url' => 'https://cdn.example/v.mp4', 'width' => 720, 'height' => 1280]],
        ['mime_type' => 'audio/mpeg', 'file_url' => 'https://cdn.example/a.mp3'],
        ['image_data' => ['url' => 'javascript:alert(1)']],
    ]]]]))->toBe([
        ['type' => 'image', 'url' => 'https://cdn.example/s.png', 'width' => null, 'height' => null],
        ['type' => 'gif', 'url' => 'https://cdn.example/a.gif', 'width' => null, 'height' => null],
        ['type' => 'video', 'url' => 'https://cdn.example/v.mp4', 'width' => 720, 'height' => 1280],
        ['type' => 'audio', 'url' => 'https://cdn.example/a.mp3', 'width' => null, 'height' => null],
    ]);

    expect(InboxMedia::sources(['source' => ['attachments' => [
        ['type' => 'share', 'originalType' => 'story_mention', 'url' => 'https://lookaside.fbsbx.com/x'],
        ['type' => 'share', 'url' => 'https://www.instagram.com/p/abc'],
        ['type' => 'image', 'url' => 'https://cdn.example/1.jpg'],
        ['type' => 'unsupported_type'],
    ]]]))->toBe([['type' => 'image', 'url' => 'https://cdn.example/1.jpg', 'width' => null, 'height' => null]]);
});

test('without an inbox webhook the sync does not wait for the images', function () {
    Webhook::query()->delete();
    Http::fake(['cdn.example/*' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

    inboxMediaIngest($this, inboxMediaGraphPhoto());

    Http::assertNothingSent();
    Queue::assertPushed(FetchInboxItemMedia::class, 1);
});
