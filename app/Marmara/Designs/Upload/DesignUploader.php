<?php

declare(strict_types=1);

namespace App\Marmara\Designs\Upload;

use App\Marmara\Designs\DesignEvents;
use App\Marmara\Designs\DesignsConfig;
use App\Marmara\Designs\Drive\DriveClient;
use App\Marmara\Designs\Drive\DriveException;
use App\Marmara\Designs\Jobs\SyncDesignRevisions;
use App\Marmara\Designs\Models\Design;
use App\Marmara\Designs\Models\DesignActivity;
use App\Marmara\Designs\Models\DesignDriveConnection;
use App\Marmara\Designs\Models\DesignFolder;
use App\Marmara\Designs\Support\DesignSource;
use App\Marmara\Designs\Support\DesignTypes;
use App\Marmara\Designs\Sync\DesignSync;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Puts a design into the shared folder, for the page now and for the API,
 * MCP and Echo later: DesignUploader::upload($file, 'Bahar Şenliği/Afişler',
 * 'Ana afiş', 'Elif').
 *
 * A service account has no storage quota, so the bytes go up with the
 * connected lead's own drive.file token (the file is the lead's, in the
 * lead's quota) into the shared folder the lead granted in the Picker. The
 * collection path below it is found with the service account (which sees
 * every folder); a missing folder is created with the lead's token (so it is
 * the app's and drive.file may write into it). A file meant for an existing
 * subfolder the app did not create goes into the shared folder first and is
 * then moved there by the service account (Editor), which keeps the lead as
 * the owner.
 *
 * The page's "Yükle" can skip the server for the bytes: startDirectUpload()
 * opens the resumable session (same metadata) and the browser PUTs the file
 * to it, then completeDirectUpload() checks the file and registers it the
 * same way upload() does (register()).
 */
class DesignUploader
{
    public function __construct(
        private readonly DesignsConfig $config,
        private readonly DriveClient $drive,
        private readonly DriveUploadAuth $auth,
    ) {}

    public function available(): bool
    {
        try {
            $this->connection();
        } catch (DesignUploadUnavailable) {
            return false;
        }

        return true;
    }

    /**
     * $mimeType: the type TryPost already measured for the file (a temporary
     * upload handed over by MCP / Echo); otherwise it is read from the bytes.
     * $user is who did it (the activity line); $uploader is the member the
     * design is credited to (the page's member, the WhatsApp sender, or
     * nobody when only a name is known) and $source how it came in. Both are
     * also written into the file's appProperties, so a later sync keeps them.
     *
     * @throws DesignUploadUnavailable
     */
    public function upload(UploadedFile|string $file, string $folderPath, string $title, string $uploaderName, ?User $user = null, ?string $mimeType = null, DesignSource $source = DesignSource::Site, ?User $uploader = null): Design
    {
        $connection = $this->connection();
        $workspace = $connection->workspace;
        $rootId = (string) $this->config->folderId();

        [$bytes, $mime, $originalName] = $this->read($file);
        $mime = filled($mimeType) ? strtolower((string) $mimeType) : $mime;

        if (! DesignTypes::supported($mime) || DesignTypes::isGoogleNative($mime)) {
            throw new DesignUploadUnavailable('unsupported');
        }

        if (strlen($bytes) > $this->config->uploadMaxBytes()) {
            throw new DesignUploadUnavailable('too_large', (string) __('marmara-designs::designs.upload.too_large', ['size' => intdiv($this->config->uploadMaxBytes(), 1048576)]));
        }

        $lead = $this->auth->client($connection);
        $uploaderName = self::uploaderName($uploaderName);

        try {
            [$targetId, $targetPath, $leadCanWrite] = $this->folder($workspace->id, $rootId, $folderPath, $lead);

            $uploaded = $lead->upload(
                $this->metadata($title, $originalName, $mime, $leadCanWrite ? $targetId : $rootId, $uploaderName, $uploader, $source),
                $bytes,
                $mime,
            );

            if (! $leadCanWrite) {
                [$uploaded, $targetId, $targetPath] = $this->place($uploaded, $rootId, $targetId, $targetPath);
            }
        } catch (DriveException $exception) {
            throw $this->failure($exception);
        }

        return $this->register($workspace->id, $uploaded, $targetId, $targetPath, $uploaderName, $user, $source, $uploader);
    }

    /**
     * The page's direct upload, step 1: opens a resumable session with the
     * lead's token for a file the browser then PUTs itself, with the same
     * name, folder and appProperties upload() writes. Answers the session
     * URI (never the token). $origin is the app's origin, so Google accepts
     * the browser's CORS requests to the session.
     *
     * @throws DesignUploadUnavailable
     */
    public function startDirectUpload(string $originalName, int $size, string $mimeType, string $folderPath, string $title, User $uploader, ?string $origin): string
    {
        $connection = $this->connection();
        $rootId = (string) $this->config->folderId();
        $mime = strtolower(trim($mimeType));

        if (! DesignTypes::supported($mime) || DesignTypes::isGoogleNative($mime)) {
            throw new DesignUploadUnavailable('unsupported');
        }

        if ($size < 1 || $size > $this->config->directUploadMaxBytes()) {
            throw new DesignUploadUnavailable('too_large', (string) __('marmara-designs::designs.upload.too_large', ['size' => intdiv($this->config->directUploadMaxBytes(), 1048576)]));
        }

        $lead = $this->auth->client($connection);

        try {
            [$targetId, , $leadCanWrite] = $this->folder($connection->workspace_id, $rootId, $folderPath, $lead);

            return $lead->startUpload(
                $this->metadata($title, $originalName, $mime, $leadCanWrite ? $targetId : $rootId, self::uploaderName((string) $uploader->name), $uploader, DesignSource::Site),
                $mime,
                $size,
                $origin,
            );
        } catch (DriveException $exception) {
            throw $this->failure($exception);
        }
    }

    /**
     * The page's direct upload, step 2: the browser finished the PUTs and
     * names the Drive file. It is registered only when the lead's token sees
     * it, it is not trashed, it is a supported type, it sits inside the
     * shared folder tree and its appProperties say this member uploaded it
     * from the site (startDirectUpload() wrote them), so nobody registers an
     * arbitrary file. Calling it again for the same file changes nothing
     * (one design per drive_file_id, one "uploaded" line).
     *
     * @throws DesignUploadUnavailable
     */
    public function completeDirectUpload(string $fileId, string $folderPath, User $user): Design
    {
        $connection = $this->connection();
        $rootId = (string) $this->config->folderId();

        if (! DriveClient::validId($fileId)) {
            throw new DesignUploadUnavailable('not_verified');
        }

        try {
            $file = $this->auth->client($connection)->file($fileId);
        } catch (DriveException $exception) {
            throw in_array($exception->status, [400, 403, 404], true) ? new DesignUploadUnavailable('not_verified') : $this->failure($exception);
        }

        $mime = strtolower((string) ($file['mimeType'] ?? ''));

        if (($file['id'] ?? null) !== $fileId
            || (bool) ($file['trashed'] ?? false)
            || ! DesignTypes::supported($mime) || DesignTypes::isGoogleNative($mime)
            || (string) data_get($file, 'appProperties.trypost_uploader_id', '') !== (string) $user->id
            || data_get($file, 'appProperties.trypost_source') !== DesignSource::Site->value) {
            throw new DesignUploadUnavailable('not_verified');
        }

        try {
            [$parentId, $parentPath] = $this->position($file, $rootId);

            if ($parentId === $rootId) {
                $target = $this->existingFolder($rootId, $folderPath);

                if ($target !== null) {
                    [$file, $parentId, $parentPath] = $this->place($file, $rootId, $target[0], $target[1]);
                }
            }
        } catch (DriveException $exception) {
            throw $this->failure($exception);
        }

        $uploaderName = self::uploaderName((string) data_get($file, 'appProperties.trypost_uploader', $user->name));

        return $this->register($connection->workspace_id, $file, $parentId, $parentPath, $uploaderName, $user, DesignSource::Site, $user);
    }

    /**
     * @throws DesignUploadUnavailable
     */
    public function connection(): DesignDriveConnection
    {
        $workspace = $this->config->workspace();
        $connection = $workspace === null ? null : DesignDriveConnection::query()->where('workspace_id', $workspace->id)->first();

        if ($connection === null || $this->config->folderId() === null || ! $this->config->oauthConfigured()) {
            throw new DesignUploadUnavailable('not_connected');
        }

        if ($connection->refresh_token === null) {
            throw new DesignUploadUnavailable('reconnect');
        }

        if ($connection->folder_granted_at === null) {
            throw new DesignUploadUnavailable('folder_not_granted');
        }

        return $connection;
    }

    /**
     * The target folder for a path like "Bahar Şenliği/Afişler", created as
     * needed, and whether the lead's drive.file token can write into it.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function folder(string $workspaceId, string $rootId, string $path, DriveClient $lead): array
    {
        $segments = self::segments($path);

        $parentId = $rootId;
        $parentPath = '';
        $leadCanWrite = true;

        foreach ($segments as $segment) {
            $existing = $this->drive->findChildFolder($parentId, $segment);
            $childPath = $parentPath === '' ? $segment : "{$parentPath}/{$segment}";

            if ($existing !== null) {
                // Created by a member in Drive: the lead's drive.file token cannot see it.
                $folderId = (string) $existing['id'];
                $leadCanWrite = false;
            } else {
                $folderId = (string) ($leadCanWrite ? $lead : $this->drive)->createFolder($parentId, $segment)['id'];
            }

            DesignFolder::query()->updateOrCreate(
                ['workspace_id' => $workspaceId, 'drive_id' => $folderId],
                ['parent_drive_id' => $parentId, 'name' => $segment, 'path' => $childPath, 'is_root' => false, 'removed_at' => null],
            );

            $parentId = $folderId;
            $parentPath = $childPath;
        }

        return [$parentId, $parentPath, $leadCanWrite];
    }

    /**
     * The new file's metadata, the same for the server upload and the
     * browser's direct upload.
     *
     * @return array<string, mixed>
     */
    private function metadata(string $title, string $originalName, string $mime, string $parentId, string $uploaderName, ?User $uploader, DesignSource $source): array
    {
        $extension = DesignTypes::extensionFor($mime);
        $name = trim($title) === '' ? trim($originalName) : trim($title);
        $name = $name === '' ? 'design' : $name;
        $name = Str::endsWith(Str::lower($name), '.'.$extension) ? $name : "{$name}.{$extension}";

        return [
            'name' => Str::limit($name, 250, ''),
            'mimeType' => $mime,
            'parents' => [$parentId],
            'description' => "TryPost üzerinden {$uploaderName} yükledi",
            'appProperties' => array_filter([
                'trypost_uploader' => $uploaderName,
                'trypost_uploader_id' => $uploader?->id,
                'trypost_source' => $source->value,
            ], fn (?string $value): bool => $value !== null),
        ];
    }

    /**
     * A file that went into the shared folder because the lead's token may
     * not write into its (member-made) target is moved there by the service
     * account; if that fails it stays in the shared folder.
     *
     * @param  array<string, mixed>  $uploaded
     * @return array{0: array<string, mixed>, 1: string, 2: string}
     */
    private function place(array $uploaded, string $rootId, string $targetId, string $targetPath): array
    {
        if ($targetId === $rootId || in_array($targetId, (array) ($uploaded['parents'] ?? []), true)) {
            return [$uploaded, $targetId, $targetPath];
        }

        try {
            return [$this->drive->moveFile((string) $uploaded['id'], $targetId, $rootId), $targetId, $targetPath];
        } catch (DriveException $exception) {
            Log::warning('Marmara designs: uploaded file stays in the shared folder root', ['status' => $exception->status]);

            return [$uploaded, $rootId, ''];
        }
    }

    /**
     * The design row for a file now in the shared folder tree, its
     * "uploaded" line, design.added and the revision sync. Shared by
     * upload() and completeDirectUpload(); the sync may have found the file
     * first, so a design that already has its "uploaded" line is only
     * updated.
     *
     * @param  array<string, mixed>  $uploaded
     */
    private function register(string $workspaceId, array $uploaded, string $folderId, string $folderPath, string $uploaderName, ?User $user, DesignSource $source, ?User $uploader): Design
    {
        $design = Design::query()->updateOrCreate(
            ['workspace_id' => $workspaceId, 'drive_file_id' => (string) $uploaded['id']],
            [...DesignSync::attributes($uploaded), 'uploader_name' => $uploaderName, 'uploader_user_id' => $uploader?->id, 'source' => $source, 'folder_drive_id' => $folderId, 'folder_path' => $folderPath, 'removed_at' => null],
        );

        $first = $design->wasRecentlyCreated || ! DesignActivity::query()->where('design_id', $design->id)->where('type', 'uploaded')->exists();

        if ($first) {
            DesignActivity::record($design, $user, 'uploaded', ['name' => $uploaderName]);
        }

        if ($design->wasRecentlyCreated) {
            app(DesignEvents::class)->added($design);
        }

        if ($first) {
            SyncDesignRevisions::dispatch($design->id);
        }

        return $design;
    }

    /**
     * Where a file sits below the shared folder: its parent's id and path,
     * walking up with the service account (which sees every folder).
     *
     * @param  array<string, mixed>  $file
     * @return array{0: string, 1: string}
     *
     * @throws DesignUploadUnavailable when it is not inside the shared folder
     */
    private function position(array $file, string $rootId): array
    {
        $parentId = (string) (((array) ($file['parents'] ?? []))[0] ?? '');
        $current = $parentId;
        $names = [];

        for ($depth = 0; $depth < 20; $depth++) {
            if ($current === $rootId) {
                return [$parentId, implode('/', array_reverse($names))];
            }

            if (! DriveClient::validId($current)) {
                break;
            }

            try {
                $folder = $this->drive->file($current, 'id,name,mimeType,parents,trashed');
            } catch (DriveException $exception) {
                if ($exception->status === 404) {
                    break;
                }

                throw $exception;
            }

            if (($folder['mimeType'] ?? null) !== DriveClient::FOLDER_MIME || (bool) ($folder['trashed'] ?? false)) {
                break;
            }

            $names[] = (string) ($folder['name'] ?? '');
            $current = (string) (((array) ($folder['parents'] ?? []))[0] ?? '');
        }

        throw new DesignUploadUnavailable('not_verified');
    }

    /**
     * The folder for a collection path when it already exists (nothing is
     * created): its id and path, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private function existingFolder(string $rootId, string $path): ?array
    {
        $parentId = $rootId;
        $segments = self::segments($path);

        foreach ($segments as $segment) {
            $existing = $this->drive->findChildFolder($parentId, $segment);

            if ($existing === null) {
                return null;
            }

            $parentId = (string) $existing['id'];
        }

        return $segments === [] ? null : [$parentId, implode('/', $segments)];
    }

    /**
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        return array_values(array_filter(array_map(
            fn (string $segment): string => Str::limit(trim(str_replace(['\\', "\0"], '', $segment)), 100, ''),
            explode('/', $path),
        ), fn (string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..'));
    }

    private static function uploaderName(string $name): string
    {
        return Str::limit(trim($name), 100, '') ?: 'TryPost';
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function read(UploadedFile|string $file): array
    {
        if ($file instanceof UploadedFile) {
            return [(string) file_get_contents($file->getRealPath() ?: $file->getPathname()), (string) ($file->getMimeType() ?? $file->getClientMimeType()), $file->getClientOriginalName()];
        }

        if (! is_file($file) || ! is_readable($file)) {
            throw new DesignUploadUnavailable('failed', (string) __('marmara-designs::designs.upload.failed', ['detail' => 'file not readable']));
        }

        return [(string) file_get_contents($file), (string) File::mimeType($file), basename($file)];
    }

    private function failure(DriveException $exception): DesignUploadUnavailable
    {
        return match (true) {
            $exception->reason === 'storageQuotaExceeded' => new DesignUploadUnavailable('quota'),
            in_array($exception->status, [401], true) => new DesignUploadUnavailable('reconnect'),
            in_array($exception->status, [403, 404], true) && in_array($exception->reason, ['notFound', 'insufficientFilePermissions', 'appNotAuthorizedToFile'], true) => new DesignUploadUnavailable('folder_not_granted'),
            default => new DesignUploadUnavailable('failed', (string) __('marmara-designs::designs.upload.failed', ['detail' => Str::limit($exception->getMessage(), 160)])),
        };
    }
}
