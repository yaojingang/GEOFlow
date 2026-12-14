<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\Admin;
use App\Models\AiButlerAttachment;
use App\Models\AiConversation;
use App\Support\AdminWeb;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 入站暂存附件（文档/CSV/图片/ZIP）与出站签名下载卡（Markdown ZIP / CSV 导出）服务。
 *
 * 附件绑定当前管理员与会话，默认 24 小时后由 geoflow:prune-ai-workspace 自动清理。
 */
final class AiButlerAttachmentService
{
    private const MAX_UPLOAD_BYTES = 20 * 1024 * 1024; // 20 MB

    private const ALLOWED_EXTENSIONS = [
        'txt', 'md', 'markdown', 'csv', 'json', 'pdf', 'docx', 'pptx',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'zip',
    ];

    public function storeInbound(
        Admin $admin,
        AiConversation $conversation,
        UploadedFile $file,
        int $ttlHours = 24,
    ): AiButlerAttachment {
        $size = (int) ($file->getSize() ?? 0);
        if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
            throw new InvalidArgumentException('附件大小需在 1 字节至 20MB 之间。');
        }

        $originalName = Str::limit(trim(basename((string) $file->getClientOriginalName())), 240, '');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === '' || ! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new InvalidArgumentException('不支持的附件格式：.'.$ext);
        }

        $id = (string) Str::uuid7();
        $disk = 'local';
        $dir = 'ai-butler-attachments/'.date('Y/m');
        $storagePath = $dir.'/'.$id.'.'.$ext;
        $realPath = $file->getRealPath();
        $sha256 = is_string($realPath) && is_file($realPath) ? hash_file('sha256', $realPath) : null;

        Storage::disk($disk)->putFileAs($dir, $file, $id.'.'.$ext);

        return AiButlerAttachment::query()->create([
            'id' => $id,
            'conversation_id' => (string) $conversation->getKey(),
            'admin_id' => (int) $admin->getKey(),
            'direction' => AiButlerAttachment::DIRECTION_INBOUND,
            'original_name' => $originalName !== '' ? $originalName : ($id.'.'.$ext),
            'mime_type' => Str::limit((string) ($file->getMimeType() ?: 'application/octet-stream'), 120, ''),
            'size_bytes' => $size,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'sha256' => is_string($sha256) ? $sha256 : null,
            'meta' => ['extension' => $ext],
            'expires_at' => now()->addHours(max(1, min(168, $ttlHours))),
        ]);
    }

    /**
     * 生成出站导出文件（CSV / Markdown ZIP 等），并返回前端可渲染的下载卡元数据。
     *
     * @param  array<string, mixed>  $meta
     * @return array{attachment: AiButlerAttachment, download_card: array<string, mixed>}
     */
    public function createOutboundFromContent(
        Admin $admin,
        string $conversationId,
        string $filename,
        string $mimeType,
        string $binaryContent,
        array $meta = [],
        int $ttlHours = 24,
    ): array {
        $id = (string) Str::uuid7();
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'bin';
        $disk = 'local';
        $storagePath = 'ai-butler-exports/'.date('Y/m').'/'.$id.'.'.$ext;

        Storage::disk($disk)->put($storagePath, $binaryContent);
        $size = strlen($binaryContent);

        $attachment = AiButlerAttachment::query()->create([
            'id' => $id,
            'conversation_id' => $conversationId,
            'admin_id' => (int) $admin->getKey(),
            'direction' => AiButlerAttachment::DIRECTION_OUTBOUND,
            'original_name' => Str::limit($filename, 240, ''),
            'mime_type' => Str::limit($mimeType, 120, ''),
            'size_bytes' => $size,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'sha256' => hash('sha256', $binaryContent),
            'meta' => $meta,
            'expires_at' => now()->addHours(max(1, min(168, $ttlHours))),
        ]);

        return [
            'attachment' => $attachment,
            'download_card' => [
                'attachment_id' => $attachment->id,
                'filename' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size_bytes' => $attachment->size_bytes,
                'expires_at' => $attachment->expires_at?->toIso8601String(),
                'download_url' => AdminWeb::routePath('admin.ai-workspace.attachments.download', ['attachment' => $attachment->id]),
                'meta' => $meta,
            ],
        ];
    }

    public function findAuthorized(Admin $admin, string $attachmentId, ?string $conversationId = null): AiButlerAttachment
    {
        $query = AiButlerAttachment::query()->whereKey($attachmentId);
        if ($conversationId !== null && $conversationId !== '') {
            $query->where('conversation_id', $conversationId);
        }

        $attachment = $query->first();
        if (! $attachment instanceof AiButlerAttachment) {
            throw (new ModelNotFoundException)->setModel(AiButlerAttachment::class, [$attachmentId]);
        }

        if ((int) $attachment->admin_id !== (int) $admin->getKey()) {
            throw new AuthorizationException('Attachment belongs to another administrator.');
        }

        if ($attachment->isExpired()) {
            throw new HttpException(410, '该附件已过期。');
        }

        return $attachment;
    }

    public function readTextContent(Admin $admin, string $attachmentId, ?string $conversationId = null, int $maxBytes = 512 * 1024): string
    {
        $attachment = $this->findAuthorized($admin, $attachmentId, $conversationId);
        if (! Storage::disk($attachment->storage_disk)->exists($attachment->storage_path)) {
            throw new HttpException(404, '附件文件不存在或已被清理。');
        }

        $content = (string) Storage::disk($attachment->storage_disk)->get($attachment->storage_path);
        $attachment->forceFill(['consumed_at' => now()])->save();

        return strlen($content) > $maxBytes ? substr($content, 0, $maxBytes) : $content;
    }

    public function absolutePath(AiButlerAttachment $attachment): string
    {
        return Storage::disk($attachment->storage_disk)->path($attachment->storage_path);
    }

    public function pruneExpired(): int
    {
        $expired = AiButlerAttachment::query()
            ->where('expires_at', '<', now())
            ->limit(500)
            ->get();

        $count = 0;
        foreach ($expired as $item) {
            try {
                if (Storage::disk($item->storage_disk)->exists($item->storage_path)) {
                    Storage::disk($item->storage_disk)->delete($item->storage_path);
                }
            } catch (\Throwable) {
                // Best effort file cleanup
            }
            $item->delete();
            $count++;
        }

        return $count;
    }
}
