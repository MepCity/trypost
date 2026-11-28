<?php

declare(strict_types=1);

namespace App\Marmara\Designs\Http;

use App\Http\Controllers\Controller;
use App\Marmara\Designs\DesignsConfig;
use App\Marmara\Designs\Support\DesignSource;
use App\Marmara\Designs\Upload\DesignUploader;
use App\Marmara\Designs\Upload\DesignUploadUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The gallery's "Yükle": DesignUploader with the member as uploader (source site).
 *
 * store() takes the file itself (up to upload_max_mb). The page sends bigger
 * files, and every file while direct uploads are on, straight to Drive:
 * session() opens a resumable session with the lead's token and answers only
 * its URI, the browser PUTs the bytes there, and complete() checks the Drive
 * file and adds it to the gallery.
 */
class DesignUploadController extends Controller
{
    use ResolvesDesigns;

    public function store(Request $request, DesignUploader $uploader, DesignsConfig $config): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $this->authorize('createPost', $workspace);

        $maxMb = intdiv($config->uploadMaxBytes(), 1048576);
        $tooLarge = (string) __('marmara-designs::designs.upload.too_large', ['size' => $maxMb]);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.intdiv($config->uploadMaxBytes(), 1024)],
            'folder' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:200'],
        ], [
            'file.max' => $tooLarge,
            'file.uploaded' => $tooLarge,
        ], $this->attributes());

        try {
            $design = $uploader->upload(
                $validated['file'],
                (string) ($validated['folder'] ?? ''),
                (string) ($validated['title'] ?? ''),
                (string) $request->user()->name,
                $request->user(),
                source: DesignSource::Site,
                uploader: $request->user(),
            );
        } catch (DesignUploadUnavailable $unavailable) {
            throw ValidationException::withMessages(['file' => $unavailable->getMessage()]);
        }

        return redirect()->route('marmara.designs.index', ['design' => $design->id])->with('flash.banner', __('marmara-designs::designs.upload.done'));
    }

    /**
     * Direct upload, step 1: {name, size, mime, title?, folder?} → {session_uri}.
     */
    public function session(Request $request, DesignUploader $uploader, DesignsConfig $config): JsonResponse
    {
        $workspace = $this->workspace($request);
        $this->authorize('createPost', $workspace);

        $maxBytes = $config->directUploadMaxBytes();

        if ($maxBytes === 0) {
            throw ValidationException::withMessages(['file' => (string) __('marmara-designs::designs.upload.session_failed')]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1', 'max:'.$maxBytes],
            'mime' => ['required', 'string', 'max:255'],
            'folder' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:200'],
        ], [
            'size.max' => (string) __('marmara-designs::designs.upload.too_large', ['size' => intdiv($maxBytes, 1048576)]),
        ], $this->attributes());

        try {
            $sessionUri = $uploader->startDirectUpload(
                (string) $validated['name'],
                (int) $validated['size'],
                (string) $validated['mime'],
                (string) ($validated['folder'] ?? ''),
                (string) ($validated['title'] ?? ''),
                $request->user(),
                $config->appOrigin(),
            );
        } catch (DesignUploadUnavailable $unavailable) {
            throw ValidationException::withMessages(['file' => $unavailable->getMessage()]);
        }

        return response()->json(['session_uri' => $sessionUri]);
    }

    /**
     * Direct upload, step 2: {file_id, title?, folder?} → back to the gallery
     * with the new design open, like store().
     */
    public function complete(Request $request, DesignUploader $uploader): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $this->authorize('createPost', $workspace);

        $validated = $request->validate([
            'file_id' => ['required', 'string', 'max:200'],
            'folder' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:200'],
        ], [], $this->attributes());

        try {
            $design = $uploader->completeDirectUpload((string) $validated['file_id'], (string) ($validated['folder'] ?? ''), $request->user());
        } catch (DesignUploadUnavailable $unavailable) {
            throw ValidationException::withMessages(['file' => $unavailable->getMessage()]);
        }

        return redirect()->route('marmara.designs.index', ['design' => $design->id])->with('flash.banner', __('marmara-designs::designs.upload.done'));
    }

    /**
     * Field names in validation messages ("Dosya", not "file alanı").
     *
     * @return array<string, string>
     */
    private function attributes(): array
    {
        return [
            'file' => (string) __('marmara-designs::designs.upload.file'),
            'file_id' => (string) __('marmara-designs::designs.upload.file'),
            'name' => (string) __('marmara-designs::designs.upload.file'),
            'size' => (string) __('marmara-designs::designs.upload.file'),
            'mime' => (string) __('marmara-designs::designs.upload.file'),
            'folder' => (string) __('marmara-designs::designs.upload.folder_attribute'),
            'title' => (string) __('marmara-designs::designs.upload.name'),
        ];
    }
}
