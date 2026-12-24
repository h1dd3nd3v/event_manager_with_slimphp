<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Services\EbookStorageClient;
use Cloudinary\Cloudinary;
use InvalidArgumentException;
use LengthException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;

class PublishingFileUtilities
{
    public const MAX_FILE_SIZE_BYTES = 500 * 1024 * 1024;
    private const MAX_DISPLAY_IMAGE_SIZE_BYTES = 5 * 1024 * 1024;

    private const DOCUMENT_MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip',
            'application/x-zip-compressed',
        ],
        'epub' => [
            'application/epub+zip',
            'application/zip',
            'application/x-zip',
        ],
        'mobi' => [
            'application/x-mobipocket-ebook',
            'application/octet-stream',
        ],
        'azw' => [
            'application/vnd.amazon.ebook',
            'application/octet-stream',
        ],
        'azw3' => [
            'application/vnd.amazon.ebook',
            'application/octet-stream',
        ],
    ];

    private const VIDEO_MIME_TYPES = [
        '3g2' => ['video/3gpp2'],
        '3gp' => ['video/3gpp'],
        'avi' => ['video/avi', 'video/x-msvideo'],
        'flv' => ['video/x-flv'],
        'm4v' => ['video/mp4', 'video/x-m4v'],
        'mkv' => ['video/x-matroska'],
        'mov' => ['video/quicktime'],
        'mp4' => ['video/mp4'],
        'mpeg' => ['video/mpeg'],
        'mpg' => ['video/mpeg'],
        'ogv' => ['video/ogg'],
        'webm' => ['video/webm'],
        'wmv' => ['video/x-ms-wmv', 'video/x-ms-asf'],
    ];

    private const DISPLAY_IMAGE_MIME_TYPES = [
        'gif' => ['image/gif'],
        'jpeg' => ['image/jpeg'],
        'jpg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
    ];

    public function upload(UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The uploaded file could not be received.');
        }

        $size = $file->getSize();
        if ($size === null || $size <= 0) {
            throw new InvalidArgumentException('The uploaded file is empty.');
        }
        if ($size > self::MAX_FILE_SIZE_BYTES) {
            throw new LengthException('The maximum file size is 500 MB.');
        }

        $clientFilename = $file->getClientFilename() ?? '';
        $filename = basename(str_replace('\\', '/', $clientFilename));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($extension, ['pdf', 'epub'], true)) {
            throw new InvalidArgumentException('Supported publishing files are PDF and EPUB.');
        }
        $mimeTypes = self::VIDEO_MIME_TYPES[$extension]
            ?? self::DOCUMENT_MIME_TYPES[$extension]
            ?? null;

        if ($mimeTypes === null) {
            throw new InvalidArgumentException(
                'Supported publishing files are PDF and EPUB.'
            );
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'publishing_');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create a temporary upload file.');
        }

        try {
            if (!unlink($tempPath)) {
                throw new RuntimeException('Unable to prepare a temporary upload file.');
            }

            $file->moveTo($tempPath);
            $detectedMimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($tempPath);

            if (!is_string($detectedMimeType) || !in_array($detectedMimeType, $mimeTypes, true)) {
                throw new InvalidArgumentException(
                    'The file contents do not match a supported file type.'
                );
            }
            if (!$this->hasValidFileStructure($tempPath, $extension)) {
                throw new InvalidArgumentException(
                    'The file contents do not match a supported file type.'
                );
            }

            $resourceType = 'raw';
            $storage = new EbookStorageClient();
            if (!$storage->isConfigured()) {
                throw new RuntimeException('EBOOK_STORAGE_API_URL and EBOOK_STORAGE_API_KEY must be configured.');
            }
            $stored = $storage->upload(
                $tempPath,
                $filename,
                (is_string($detectedMimeType) ? $detectedMimeType : ($extension === 'pdf' ? 'application/pdf' : 'application/epub+zip')),
                'ebook'
            );
            $file = $stored['file'] ?? null;
            if (!is_array($file) || !isset($file['id'])) {
                throw new RuntimeException('Ebook storage API did not return file details.');
            }
            return [
                'filename' => $filename,
                'url' => 'storage://' . (string) $file['id'],
                'public_id' => (string) $file['id'],
                'resource_type' => 'raw',
                'format' => $extension,
                'bytes' => $file['file_size'] ?? $size,
            ];
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    public function delete(string $publicId, string $resourceType): bool
    {
        if (!in_array($resourceType, ['image', 'raw', 'video'], true)) {
            throw new InvalidArgumentException('Unsupported Cloudinary resource type.');
        }

        try {
            $result = $this->cloudinary()->uploadApi()->destroy($publicId, [
                'resource_type' => $resourceType,
                'invalidate' => true,
            ]);

            return in_array($result['result'] ?? null, ['ok', 'not found'], true);
        } catch (Throwable $error) {
            throw new RuntimeException('Cloudinary file deletion failed.', 0, $error);
        }
    }

    public function uploadDisplayImage(UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The display image could not be received.');
        }

        $size = $file->getSize();
        if ($size === null || $size <= 0) {
            throw new InvalidArgumentException('The display image is empty.');
        }
        if ($size > self::MAX_DISPLAY_IMAGE_SIZE_BYTES) {
            throw new LengthException('The maximum display image size is 5 MB.');
        }

        $clientFilename = $file->getClientFilename() ?? '';
        $filename = basename(str_replace('\\', '/', $clientFilename));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimeTypes = self::DISPLAY_IMAGE_MIME_TYPES[$extension] ?? null;
        if ($mimeTypes === null) {
            throw new InvalidArgumentException(
                'Display images must be JPG, PNG, GIF, or WEBP files.'
            );
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'publishing_image_');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create a temporary image file.');
        }

        try {
            if (!unlink($tempPath)) {
                throw new RuntimeException('Unable to prepare a temporary image file.');
            }

            $file->moveTo($tempPath);
            $detectedMimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($tempPath);
            if (!is_string($detectedMimeType) || !in_array($detectedMimeType, $mimeTypes, true)) {
                throw new InvalidArgumentException(
                    'The display image contents do not match its file type.'
                );
            }

            try {
                $storage = new EbookStorageClient();
                if (!$storage->isConfigured()) {
                    throw new RuntimeException('EBOOK_STORAGE_API_URL and EBOOK_STORAGE_API_KEY must be configured.');
                }
                $stored = $storage->upload(
                    $tempPath,
                    $filename,
                    (is_string($detectedMimeType) ? $detectedMimeType : 'application/octet-stream'),
                    'cover'
                );
                $file = $stored['file'] ?? null;
                if (!is_array($file) || !is_string($file['public_url'] ?? null)) {
                    throw new RuntimeException('Ebook storage API did not return a cover URL.');
                }
                return [
                    'url' => $file['public_url'],
                    'public_id' => (string) ($file['id'] ?? ''),
                ];
            } catch (Throwable $error) {
                if ($error instanceof RuntimeException) {
                    throw $error;
                }
                throw new RuntimeException('Ebook storage cover upload failed.', 0, $error);
            }
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    public function migrateLegacyAssets(
        string $ebookUrl,
        string $ebookFilename,
        ?string $coverUrl
    ): array {
        $storage = new EbookStorageClient();
        if (!$storage->isConfigured()) {
            throw new RuntimeException('EBOOK_STORAGE_API_URL and EBOOK_STORAGE_API_KEY must be configured.');
        }

        $ebook = str_starts_with($ebookUrl, 'storage://')
            ? null
            : $this->downloadAndUploadLegacyAsset($storage, $ebookUrl, $ebookFilename, 'ebook');
        $cover = null;
        if (
            is_string($coverUrl)
            && $coverUrl !== ''
            && !str_contains($coverUrl, 'files.mysankofa.org/public/covers/')
        ) {
            $coverFilename = basename((string) parse_url($coverUrl, PHP_URL_PATH));
            if ($coverFilename === '') {
                $coverFilename = 'cover.jpg';
            }
            $cover = $this->downloadAndUploadLegacyAsset($storage, $coverUrl, $coverFilename, 'cover');
        }

        return ['ebook' => $ebook, 'cover' => $cover];
    }

    private function downloadAndUploadLegacyAsset(
        EbookStorageClient $storage,
        string $url,
        string $filename,
        string $assetType
    ): array {
        $tempPath = tempnam(sys_get_temp_dir(), 'legacy_storage_');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create a temporary legacy asset file.');
        }
        try {
            $context = stream_context_create(['http' => ['timeout' => 120]]);
            $bytes = @file_get_contents($url, false, $context);
            if (!is_string($bytes) || $bytes === '') {
                throw new RuntimeException('Unable to download legacy publishing asset.');
            }
            file_put_contents($tempPath, $bytes);
            $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($tempPath);
            if (!is_string($mimeType)) {
                $mimeType = 'application/octet-stream';
            }
            $stored = $storage->upload($tempPath, $filename, $mimeType, $assetType);
            $file = $stored['file'] ?? null;
            if (!is_array($file) || !isset($file['id'])) {
                throw new RuntimeException('Ebook storage API did not return migrated asset details.');
            }
            if ($assetType === 'cover') {
                if (!is_string($file['public_url'] ?? null)) {
                    throw new RuntimeException('Ebook storage API did not return migrated cover URL.');
                }
                return ['url' => $file['public_url'], 'public_id' => (string) $file['id']];
            }
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return [
                'filename' => $filename,
                'url' => 'storage://' . (string) $file['id'],
                'public_id' => (string) $file['id'],
                'resource_type' => 'raw',
                'format' => $extension,
                'bytes' => $file['file_size'] ?? strlen($bytes),
            ];
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    private function cloudinary(): Cloudinary
    {
        return new Cloudinary([
            'cloud' => [
                'cloud_name' => $_ENV['CLOUDINARY_CLOUD_NAME'] ?? '',
                'api_key' => $_ENV['CLOUDINARY_API_KEY'] ?? '',
                'api_secret' => $_ENV['CLOUDINARY_API_SECRET'] ?? '',
            ],
        ]);
    }

    private function hasValidFileStructure(string $path, string $extension): bool
    {
        if (in_array($extension, ['docx', 'epub'], true)) {
            $archive = new \ZipArchive();
            if ($archive->open($path, \ZipArchive::RDONLY) !== true) {
                return false;
            }

            try {
                if ($extension === 'docx') {
                    return $archive->locateName('[Content_Types].xml') !== false
                        && $archive->locateName('word/document.xml') !== false;
                }

                return $archive->getFromName('mimetype') === 'application/epub+zip'
                    && $archive->locateName('META-INF/container.xml') !== false;
            } finally {
                $archive->close();
            }
        }

        if (in_array($extension, ['mobi', 'azw', 'azw3'], true)) {
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return false;
            }

            try {
                return fseek($handle, 60) === 0 && fread($handle, 8) === 'BOOKMOBI';
            } finally {
                fclose($handle);
            }
        }

        return true;
    }
}
