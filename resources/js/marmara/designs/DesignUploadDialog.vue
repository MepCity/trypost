<script setup lang="ts">
/**
 * Marmara AI fork: "Yükle" — puts a file into the shared Drive folder
 * (app/Marmara/README.md, Designs).
 *
 * With direct uploads on (`drive.direct_max_mb` > 0) every file goes from the
 * browser straight to Drive: the server opens a resumable session
 * (urls.upload_session), driveDirectUpload.ts PUTs the bytes in chunks with
 * progress, cancel and resume, and urls.upload_complete adds the design. If
 * nothing reached Drive (the browser could not talk to Google at all) a file
 * within `drive.max_mb` is sent through the server instead. With direct
 * uploads off the file goes through the server (DesignUploader) as before.
 * Files over the limit are refused at once, before anything is sent.
 */
import { router, useForm } from '@inertiajs/vue3';
import { IconUpload, IconX } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref } from 'vue';

import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    cancelDriveUpload,
    DirectUploadError,
    uploadToDrive,
} from '@/marmara/designs/driveDirectUpload';
import type { DriveUpload, Translate } from '@/marmara/designs/types';

const props = defineProps<{
    t: Translate;
    drive: DriveUpload;
    folders: string[];
    url: string;
    sessionUrl: string;
    completeUrl: string;
    defaultFolder: string | null;
}>();

const open = defineModel<boolean>('open', { default: false });

const MIB = 1024 * 1024;

const form = useForm({
    file: null as File | null,
    folder: props.defaultFolder ?? '',
    title: '',
});

type Phase = 'idle' | 'uploading' | 'resuming' | 'finishing';

const phase = ref<Phase>('idle');
const percent = ref(0);
const error = ref<string | null>(null);
let controller: AbortController | null = null;
let sessionUri: string | null = null;

const direct = computed(() => props.drive.direct_max_mb > 0);
const limitMb = computed(() =>
    direct.value ? props.drive.direct_max_mb : props.drive.max_mb,
);
const busy = computed(() => phase.value !== 'idle' || form.processing);

const formatSize = (megabytes: number): string => {
    if (megabytes >= 1024) {
        const gigabytes = megabytes / 1024;

        return `${Number.isInteger(gigabytes) ? gigabytes : gigabytes.toFixed(1)} GB`;
    }

    return `${megabytes} MB`;
};

/** The file's size for the message, never shown as equal to the limit it is over. */
const fileSize = (bytes: number, limit: number): string => {
    const megabytes = bytes / MIB;
    const rounded = Math.round(megabytes);

    return formatSize(rounded > limit ? rounded : Number(megabytes.toFixed(1)));
};

const tooLarge = computed<string | null>(() => {
    const file = form.file;

    if (!file || file.size <= limitMb.value * MIB) {
        return null;
    }

    return props.t(
        direct.value ? 'upload.too_large_direct' : 'upload.too_large_here',
        {
            size: fileSize(file.size, limitMb.value),
            max: formatSize(limitMb.value),
        },
    );
});

const EXTENSION_TYPES: Record<string, string> = {
    heic: 'image/heic',
    heif: 'image/heif',
    mov: 'video/quicktime',
    mp4: 'video/mp4',
    m4v: 'video/mp4',
    webm: 'video/webm',
    pdf: 'application/pdf',
};

/** The browser leaves `type` empty for some files (HEIC, some videos). */
const mimeOf = (file: File): string =>
    file.type ||
    EXTENSION_TYPES[file.name.split('.').pop()?.toLowerCase() ?? ''] ||
    'application/octet-stream';

const pick = (event: Event): void => {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.file = file;
    form.clearErrors();
    error.value = null;

    if (file && form.title === '') {
        form.title = file.name.replace(/\.[A-Za-z0-9]{2,5}$/, '');
    }
};

const csrfToken = (): string =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content ?? '';

const firstMessage = (body: unknown): string | null => {
    const data = body as {
        message?: unknown;
        errors?: Record<string, unknown>;
    } | null;
    const messages = Object.values(data?.errors ?? {}).flat();
    const first = messages.find(
        (message): message is string => typeof message === 'string',
    );

    return first ?? (typeof data?.message === 'string' ? data.message : null);
};

const warnBeforeLeaving = (event: BeforeUnloadEvent): void => {
    event.preventDefault();
};

const finish = (): void => {
    phase.value = 'idle';
    percent.value = 0;
    controller = null;
    sessionUri = null;
    window.removeEventListener('beforeunload', warnBeforeLeaving);
};

const closeDone = (): void => {
    form.reset();
    error.value = null;
    open.value = false;
};

const submitThroughServer = (): void => {
    form.post(props.url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: closeDone,
    });
};

const startSession = async (
    file: File,
    signal: AbortSignal,
): Promise<string> => {
    const response = await fetch(props.sessionUrl, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        signal,
        body: JSON.stringify({
            name: file.name,
            size: file.size,
            mime: mimeOf(file),
            title: form.title,
            folder: form.folder,
        }),
    });
    const body = (await response.json().catch(() => null)) as {
        session_uri?: unknown;
    } | null;

    if (!response.ok || typeof body?.session_uri !== 'string') {
        throw new Error(firstMessage(body) ?? props.t('upload.session_failed'));
    }

    return body.session_uri;
};

const submitDirect = async (file: File): Promise<void> => {
    controller = new AbortController();
    const signal = controller.signal;
    phase.value = 'uploading';
    percent.value = 0;
    error.value = null;
    window.addEventListener('beforeunload', warnBeforeLeaving);

    try {
        sessionUri = await startSession(file, signal);
    } catch (exception) {
        if (!signal.aborted) {
            error.value =
                exception instanceof Error
                    ? exception.message
                    : props.t('upload.session_failed');
        }

        finish();

        return;
    }

    try {
        const uploaded = await uploadToDrive({
            file,
            sessionUri,
            signal,
            onProgress: (sent, total) => {
                phase.value = 'uploading';
                percent.value =
                    total > 0 ? Math.floor((sent / total) * 100) : 100;
            },
            onResuming: () => {
                phase.value = 'resuming';
            },
        });

        phase.value = 'finishing';
        router.post(
            props.completeUrl,
            { file_id: uploaded.id, title: form.title, folder: form.folder },
            {
                preserveScroll: true,
                onSuccess: closeDone,
                onError: (errors) => {
                    error.value =
                        errors.file ??
                        errors.file_id ??
                        props.t('upload.not_verified');
                },
                onFinish: finish,
            },
        );
    } catch (exception) {
        if (signal.aborted) {
            return;
        }

        const failure =
            exception instanceof DirectUploadError
                ? exception
                : new DirectUploadError('failed', false);
        finish();

        if (
            !failure.started &&
            failure.kind !== 'expired' &&
            file.size <= props.drive.max_mb * MIB
        ) {
            submitThroughServer();

            return;
        }

        error.value = props.t(
            failure.kind === 'expired'
                ? 'upload.expired'
                : 'upload.interrupted',
        );
    }
};

const submit = (): void => {
    const file = form.file;

    if (!file || tooLarge.value || busy.value) {
        return;
    }

    if (direct.value) {
        void submitDirect(file);

        return;
    }

    submitThroughServer();
};

const cancel = (): void => {
    if (!controller) {
        return;
    }

    controller.abort();

    if (sessionUri) {
        cancelDriveUpload(sessionUri);
    }

    finish();
    error.value = props.t('upload.cancelled');
};

/** The dialog stays open while bytes are on the way (Cancel stops them). */
const setOpen = (value: boolean): void => {
    if (!value && busy.value) {
        return;
    }

    open.value = value;
};

const status = computed(() => {
    if (phase.value === 'resuming') {
        return props.t('upload.resuming');
    }

    if (phase.value === 'finishing') {
        return props.t('upload.finishing');
    }

    return props.t('upload.uploading', { percent: percent.value });
});

onBeforeUnmount(() => {
    if (controller) {
        cancel();
    }
});
</script>

<template>
    <Dialog :open="open" @update:open="setOpen">
        <DialogContent
            class="sm:max-w-md"
            data-testid="marmara-designs-upload-dialog"
        >
            <DialogHeader>
                <DialogTitle>{{ t('upload.title') }}</DialogTitle>
                <DialogDescription>{{
                    t('upload.hint', { size: formatSize(limitMb) })
                }}</DialogDescription>
            </DialogHeader>

            <form class="flex flex-col gap-3" @submit.prevent="submit">
                <div class="flex flex-col gap-1.5">
                    <Label for="marmara-designs-upload-file">{{
                        t('upload.file')
                    }}</Label>
                    <input
                        id="marmara-designs-upload-file"
                        type="file"
                        accept="image/jpeg,image/png,image/webp,image/heic,image/heif,application/pdf,video/*"
                        class="text-sm file:mr-3 file:h-8 file:rounded-md file:border file:border-border-strong file:bg-transparent file:px-3 file:text-sm"
                        data-testid="marmara-designs-upload-file"
                        :disabled="busy"
                        @change="pick"
                    />
                    <InputError
                        :message="tooLarge ?? error ?? form.errors.file"
                        data-testid="marmara-designs-upload-error"
                    />
                </div>
                <div class="flex flex-col gap-1.5">
                    <Label for="marmara-designs-upload-title">{{
                        t('upload.name')
                    }}</Label>
                    <Input
                        id="marmara-designs-upload-title"
                        v-model="form.title"
                        maxlength="200"
                        :disabled="busy"
                    />
                </div>
                <div class="flex flex-col gap-1.5">
                    <Label for="marmara-designs-upload-folder">{{
                        t('upload.folder')
                    }}</Label>
                    <Input
                        id="marmara-designs-upload-folder"
                        v-model="form.folder"
                        list="marmara-designs-folders"
                        maxlength="500"
                        :disabled="busy"
                    />
                    <datalist id="marmara-designs-folders">
                        <option
                            v-for="folder in folders"
                            :key="folder"
                            :value="folder"
                        />
                    </datalist>
                </div>

                <div
                    v-if="phase !== 'idle'"
                    class="flex flex-col gap-1.5"
                    data-testid="marmara-designs-upload-progress"
                >
                    <div
                        class="h-2 w-full overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        :aria-valuenow="percent"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-label="status"
                    >
                        <div
                            class="h-full rounded-full bg-primary transition-[width] duration-300"
                            :style="{ width: `${percent}%` }"
                        />
                    </div>
                    <p class="text-xs text-muted-foreground" aria-live="polite">
                        {{ status }}
                    </p>
                </div>

                <DialogFooter>
                    <Button
                        v-if="phase === 'uploading' || phase === 'resuming'"
                        type="button"
                        variant="outline"
                        data-testid="marmara-designs-upload-cancel"
                        @click="cancel"
                    >
                        <IconX class="size-4" />
                        {{ t('upload.cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="busy || !form.file || tooLarge !== null"
                        data-testid="marmara-designs-upload-submit"
                    >
                        <IconUpload class="size-4" />
                        {{ t('upload.submit') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
