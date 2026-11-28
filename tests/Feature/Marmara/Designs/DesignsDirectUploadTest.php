<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

use App\Marmara\Designs\DesignEvents;
use App\Marmara\Designs\Jobs\SyncDesignRevisions;
use App\Marmara\Designs\Models\Design;
use App\Marmara\Designs\Models\DesignActivity;
use App\Marmara\Designs\Models\DesignDriveConnection;
use App\Marmara\Designs\Support\DesignSource;
use App\Marmara\Designs\Sync\DesignSync;
use App\Marmara\Designs\Upload\DriveUploadAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| The page's direct upload (browser → Drive): POST designs/upload/session
| opens the resumable session with the lead's token, the browser PUTs the
| bytes (not tested here: it talks to Google), POST designs/upload/complete
| checks the Drive file and adds the design.
*/

const DIRECT_SESSION_URI = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=direct-xyz';

beforeEach(function () {
    Queue::fake([SyncDesignRevisions::class]);
    ['workspace' => $this->workspace, 'user' => $this->owner] = createApiTestToken();
    designsConfigure($this->workspace);
    config()->set('marmara-designs.oauth.client_id', 'client-123.apps.googleusercontent.com');
    config()->set('marmara-designs.oauth.client_secret', 'secret-xyz');
    config()->set('app.url', 'https://trypost.example/app');
    $this->member = workspaceMember($this->workspace, 'member');
    $this->events = Mockery::spy(DesignEvents::class);
    app()->instance(DesignEvents::class, $this->events);
});

function directUploadConnection($workspace): DesignDriveConnection
{
    return DesignDriveConnection::query()->create([
        'workspace_id' => $workspace->id,
        'google_email' => 'lead@example.com',
        'access_token' => 'lead-access',
        'refresh_token' => 'lead-refresh',
        'expires_at' => now()->addHour(),
        'scopes' => [DriveUploadAuth::SCOPE],
        'folder_granted_at' => now(),
    ]);
}

/**
 * Google for the session endpoint: no existing collection folder (the lead
 * creates it), and a resumable session.
 */
function directFakeSession(): void
{
    Http::fake(function (Request $request) {
        $url = $request->url();

        return match (true) {
            str_starts_with($url, 'https://oauth2.googleapis.com/token') => Http::response(['access_token' => 'sa-access-token', 'expires_in' => 3599]),
            $request->method() === 'POST' && str_contains($url, '/upload/drive/v3/files?uploadType=resumable') => Http::response('', 200, ['Location' => DIRECT_SESSION_URI]),
            $request->method() === 'GET' && str_contains($url, '/drive/v3/files?') => Http::response(['files' => []]),
            $request->method() === 'POST' && str_contains($url, '/drive/v3/files?') => Http::response(designsDriveFolder('fld'.md5((string) data_get($request->data(), 'name')), (string) data_get($request->data(), 'name'), DESIGNS_ROOT)),
            default => Http::response(['error' => ['code' => 404, 'message' => "unexpected {$request->method()} {$url}"]], 404),
        };
    });
}

/**
 * Google for the complete endpoint: the lead's token sees $files (id =>
 * resource), the service account sees $folders (id => resource).
 *
 * @param  array<string, array<string, mixed>>  $files
 * @param  array<string, array<string, mixed>>  $folders
 */
function directFakeComplete(array $files, array $folders = []): void
{
    Http::fake(function (Request $request) use ($files, $folders) {
        $url = urldecode($request->url());
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $id = str_starts_with($path, '/drive/v3/files/') ? substr($path, strlen('/drive/v3/files/')) : null;
        $lead = $request->hasHeader('Authorization', 'Bearer lead-access');

        return match (true) {
            str_starts_with($url, 'https://oauth2.googleapis.com/token') => Http::response(['access_token' => 'sa-access-token', 'expires_in' => 3599]),
            $request->method() === 'GET' && $lead && $id !== null && isset($files[$id]) => Http::response($files[$id]),
            $request->method() === 'GET' && ! $lead && $id !== null && isset($folders[$id]) => Http::response($folders[$id]),
            $request->method() === 'GET' && str_contains($url, "name = 'Afişler'") => Http::response(['files' => array_values(array_filter($folders, fn (array $folder): bool => $folder['name'] === 'Afişler'))]),
            $request->method() === 'PATCH' && $id !== null && isset($files[$id]) => Http::response([...$files[$id], 'parents' => ['fldMember']]),
            default => Http::response(['error' => ['code' => 404, 'message' => 'File not found.', 'errors' => [['reason' => 'notFound']]]], 404),
        };
    });
}

function directUploadedFile(string $id, string $parent, ?string $uploaderId, array $overrides = []): array
{
    return designsDriveFile($id, 'Tanıtım.mp4', $parent, [
        'mimeType' => 'video/mp4',
        'size' => '381681664',
        'imageMediaMetadata' => null,
        'videoMediaMetadata' => ['width' => 1920, 'height' => 1080],
        'appProperties' => array_filter(['trypost_uploader' => 'Elif Tasarım', 'trypost_uploader_id' => $uploaderId, 'trypost_source' => 'site']),
        ...$overrides,
    ]);
}

test('only members of the designs workspace may open a session, and only once drive uploads are set up', function () {
    directFakeSession();
    $body = ['name' => 'video.mp4', 'size' => 1000, 'mime' => 'video/mp4'];

    $this->actingAs(workspaceOutsider($this->workspace))->postJson('/designs/upload/session', $body)->assertNotFound();
    $this->actingAs($this->member)->postJson('/designs/upload/session', $body)
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', fn (string $message): bool => str_contains($message, 'Drive'));

    config()->set('marmara-designs.direct_upload_max_mb', 0);
    directUploadConnection($this->workspace);
    $this->actingAs($this->member)->postJson('/designs/upload/session', $body)->assertUnprocessable()->assertJsonValidationErrors('file');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'uploadType=resumable'));
});

test('the session refuses unsupported types and files over the direct limit', function () {
    directUploadConnection($this->workspace);
    directFakeSession();
    config()->set('marmara-designs.direct_upload_max_mb', 500);

    $this->actingAs($this->member)->postJson('/designs/upload/session', ['name' => 'notes.txt', 'size' => 1000, 'mime' => 'text/plain'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->actingAs($this->member)->postJson('/designs/upload/session', ['name' => 'a.gdoc', 'size' => 1000, 'mime' => 'application/vnd.google-apps.drawing'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->actingAs($this->member)->postJson('/designs/upload/session', ['name' => 'huge.mp4', 'size' => 501 * 1024 * 1024, 'mime' => 'video/mp4'])
        ->assertUnprocessable()->assertJsonValidationErrors('size');
    $this->actingAs($this->member)->postJson('/designs/upload/session', ['name' => 'empty.mp4', 'size' => 0, 'mime' => 'video/mp4'])
        ->assertUnprocessable()->assertJsonValidationErrors('size');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'uploadType=resumable'));
});

test('the session is opened with the lead\'s token, our metadata, the app origin and the upload headers, and answers only its uri', function () {
    directUploadConnection($this->workspace);
    directFakeSession();
    $size = 364 * 1024 * 1024;

    $response = $this->actingAs($this->member)->postJson('/designs/upload/session', [
        'name' => 'tanitim-final.mp4',
        'size' => $size,
        'mime' => 'video/mp4',
        'title' => 'Tanıtım',
        'folder' => 'Bahar Şenliği/Afişler',
    ])->assertOk()->assertExactJson(['session_uri' => DIRECT_SESSION_URI]);

    expect($response->getContent())->not->toContain('lead-access')->not->toContain('sa-access-token')->not->toContain('lead-refresh');

    $member = $this->member;
    Http::assertSent(function (Request $request) use ($member, $size): bool {
        return $request->method() === 'POST' && str_contains($request->url(), '/upload/drive/v3/files?uploadType=resumable')
            && str_contains($request->url(), 'supportsAllDrives=true')
            && $request->hasHeader('Authorization', 'Bearer lead-access')
            && $request->hasHeader('Origin', 'https://trypost.example')
            && $request->hasHeader('X-Upload-Content-Type', 'video/mp4')
            && $request->hasHeader('X-Upload-Content-Length', (string) $size)
            && data_get($request->data(), 'name') === 'Tanıtım.mp4'
            && data_get($request->data(), 'mimeType') === 'video/mp4'
            && data_get($request->data(), 'parents') === ['fld'.md5('Afişler')]
            && data_get($request->data(), 'appProperties.trypost_uploader') === $member->name
            && data_get($request->data(), 'appProperties.trypost_uploader_id') === $member->id
            && data_get($request->data(), 'appProperties.trypost_source') === 'site';
    });
    // No bytes went through the server.
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    expect(Design::query()->count())->toBe(0);
});

test('complete registers the drive file as the member\'s site upload', function () {
    directUploadConnection($this->workspace);
    directFakeComplete(
        ['fileBig01' => directUploadedFile('fileBig01', 'fldAfis', $this->member->id)],
        ['fldAfis' => designsDriveFolder('fldAfis', 'Afişler', 'fldBahar'), 'fldBahar' => designsDriveFolder('fldBahar', 'Bahar Şenliği', DESIGNS_ROOT)],
    );

    $this->actingAs($this->member)
        ->post('/designs/upload/complete', ['file_id' => 'fileBig01', 'title' => 'Tanıtım', 'folder' => 'Bahar Şenliği/Afişler'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('marmara.designs.index', ['design' => Design::query()->sole()->id]));

    $design = Design::query()->sole();
    expect($design->drive_file_id)->toBe('fileBig01')
        ->and($design->workspace_id)->toBe($this->workspace->id)
        ->and($design->kind)->toBe('video')
        ->and($design->size)->toBe(381681664)
        ->and($design->source)->toBe(DesignSource::Site)
        ->and($design->uploader_user_id)->toBe($this->member->id)
        ->and($design->uploader_name)->toBe('Elif Tasarım')
        ->and($design->folder_drive_id)->toBe('fldAfis')
        ->and($design->folder_path)->toBe('Bahar Şenliği/Afişler')
        ->and(DesignActivity::query()->where('design_id', $design->id)->where('type', 'uploaded')->where('user_id', $this->member->id)->count())->toBe(1);

    $this->events->shouldHaveReceived('added')->once();
    Queue::assertPushed(SyncDesignRevisions::class, 1);
});

test('a file left in the shared folder because its collection is member-made is moved there on complete', function () {
    directUploadConnection($this->workspace);
    directFakeComplete(
        ['fileRoot01' => directUploadedFile('fileRoot01', DESIGNS_ROOT, $this->member->id)],
        ['fldMember' => designsDriveFolder('fldMember', 'Afişler', DESIGNS_ROOT)],
    );

    $this->actingAs($this->member)->post('/designs/upload/complete', ['file_id' => 'fileRoot01', 'folder' => 'Afişler'])->assertSessionHasNoErrors();

    expect(Design::query()->sole())->folder_drive_id->toBe('fldMember')->folder_path->toBe('Afişler');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_contains(urldecode($request->url()), 'addParents=fldMember') && $request->hasHeader('Authorization', 'Bearer sa-access-token'));
});

test('complete refuses a file outside the shared folder, another member\'s upload, a missing file and a bad id', function () {
    directUploadConnection($this->workspace);
    $other = workspaceMember($this->workspace, 'member');
    directFakeComplete(
        [
            'fileOutside' => directUploadedFile('fileOutside', 'fldElsewhere', $this->member->id),
            'fileOthers' => directUploadedFile('fileOthers', DESIGNS_ROOT, $other->id),
            'fileNoProps' => directUploadedFile('fileNoProps', DESIGNS_ROOT, null, ['appProperties' => []]),
            'fileAgent' => directUploadedFile('fileAgent', DESIGNS_ROOT, $this->member->id, ['appProperties' => ['trypost_uploader_id' => $this->member->id, 'trypost_source' => 'agent']]),
            'fileTrashed' => directUploadedFile('fileTrashed', DESIGNS_ROOT, $this->member->id, ['trashed' => true]),
            'fileDoc' => directUploadedFile('fileDoc', DESIGNS_ROOT, $this->member->id, ['mimeType' => 'text/plain']),
        ],
        // fldElsewhere is in the lead's own Drive, not below the shared folder.
        ['fldElsewhere' => designsDriveFolder('fldElsewhere', 'Özel', 'leadMyDrive')],
    );

    foreach (['fileOutside', 'fileOthers', 'fileNoProps', 'fileAgent', 'fileTrashed', 'fileDoc', 'fileMissing', '../etc'] as $fileId) {
        $this->actingAs($this->member)->post('/designs/upload/complete', ['file_id' => $fileId])->assertSessionHasErrors('file');
    }

    expect(Design::query()->count())->toBe(0);
    $this->events->shouldNotHaveReceived('added');
});

test('complete twice for the same file keeps one design and one upload line', function () {
    directUploadConnection($this->workspace);
    directFakeComplete(['fileTwice01' => directUploadedFile('fileTwice01', DESIGNS_ROOT, $this->member->id)]);

    $this->actingAs($this->member)->post('/designs/upload/complete', ['file_id' => 'fileTwice01'])->assertSessionHasNoErrors();
    $this->actingAs($this->member)->post('/designs/upload/complete', ['file_id' => 'fileTwice01'])->assertSessionHasNoErrors();

    $design = Design::query()->sole();
    expect(DesignActivity::query()->where('design_id', $design->id)->where('type', 'uploaded')->count())->toBe(1)
        ->and($design->folder_path)->toBe('');
    $this->events->shouldHaveReceived('added')->once();
    Queue::assertPushed(SyncDesignRevisions::class, 1);
});

test('complete after the sync already found the file credits the member without a second design.added', function () {
    directUploadConnection($this->workspace);
    $file = directUploadedFile('fileSynced1', DESIGNS_ROOT, $this->member->id);
    Design::query()->create([
        ...DesignSync::attributes($file),
        'workspace_id' => $this->workspace->id,
        'drive_file_id' => 'fileSynced1',
        'folder_drive_id' => DESIGNS_ROOT,
        'folder_path' => '',
        'source' => DesignSource::Drive,
    ]);
    directFakeComplete(['fileSynced1' => $file]);

    $this->actingAs($this->member)->post('/designs/upload/complete', ['file_id' => 'fileSynced1'])->assertSessionHasNoErrors();

    $design = Design::query()->sole();
    expect($design->source)->toBe(DesignSource::Site)
        ->and($design->uploader_user_id)->toBe($this->member->id)
        ->and(DesignActivity::query()->where('design_id', $design->id)->where('type', 'uploaded')->count())->toBe(1);
    $this->events->shouldNotHaveReceived('added');
});

test('the server upload names the file field "Dosya" in turkish and says the limit in MB', function () {
    $this->member->forceFill(['locale' => 'tr'])->save();
    config()->set('marmara-designs.upload_max_mb', 1);

    $this->actingAs($this->member)->post('/designs/upload', ['file' => UploadedFile::fake()->create('big.mp4', 2048, 'video/mp4')])
        ->assertSessionHasErrors(['file' => 'Dosya en fazla 1 MB olabilir.']);

    $this->actingAs($this->member)->post('/designs/upload', [])->assertSessionHasErrors('file');
    $message = (string) session('errors')->first('file');
    expect($message)->toStartWith('Dosya')->not->toContain('file alanı');

    $this->actingAs($this->member)->postJson('/designs/upload/session', ['name' => 'x.mp4', 'mime' => 'video/mp4'])
        ->assertJsonPath('errors.size.0', fn (string $message): bool => str_starts_with($message, 'Dosya') && ! str_contains($message, 'size'));
});

test('the page tells the dialog both limits and the direct upload urls', function () {
    directUploadConnection($this->workspace);
    config()->set('marmara-designs.direct_upload_max_mb', 2048);

    $this->actingAs($this->member)->get('/designs')
        ->assertInertia(fn ($page) => $page
            ->where('driveUpload.max_mb', 100)
            ->where('driveUpload.direct_max_mb', 2048)
            ->where('urls.upload_session', route('marmara.designs.upload.session'))
            ->where('urls.upload_complete', route('marmara.designs.upload.complete')));
});
