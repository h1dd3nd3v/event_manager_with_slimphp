<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\PublishingModel;
use App\Services\EbookStorageClient;
use App\Utilities\PublishingFileUtilities;
use InvalidArgumentException;
use LengthException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

class PublishingController
{
    public function storage_upload_grant(Request $request, Response $response): Response
    {
        try {
            $storage = new EbookStorageClient();
            $grant = $storage->createUploadGrant();
            $token = $grant['upload_token']['token'] ?? null;
            $expiresAt = $grant['upload_token']['expires_at'] ?? null;
            if (!is_string($token) || !is_string($expiresAt)) {
                throw new \RuntimeException('Storage API did not return an upload grant.');
            }
            return $this->jsonResponse($response, [
                'success' => true,
                'upload_token' => $token,
                'expires_at' => $expiresAt,
            ]);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'create storage upload grant', $error);
        }
    }

    public function create_from_storage(Request $request, Response $response): Response
    {
        $body = json_decode((string) $request->getBody(), true);
        if (!is_array($body)) {
            $body = $request->getParsedBody();
        }
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => 'Invalid JSON request.'], 400);
        }

        $name = $this->validatedName($body['name'] ?? null, $response);
        if ($name instanceof Response) {
            return $name;
        }
        $ebookId = filter_var($body['ebook_file_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $coverId = filter_var($body['cover_file_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($ebookId === false) {
            return $this->jsonResponse($response, ['error' => 'ebook_file_id is required.'], 400);
        }

        try {
            $storage = new EbookStorageClient();
            $ebookResult = $storage->getFile((int) $ebookId);
            $ebook = $ebookResult['file'] ?? null;
            if (!is_array($ebook) || ($ebook['asset_type'] ?? null) !== 'ebook' || !($ebook['is_active'] ?? false)) {
                throw new \RuntimeException('Storage ebook is unavailable.');
            }
            $cover = null;
            if ($coverId !== false) {
                $coverResult = $storage->getFile((int) $coverId);
                $cover = $coverResult['file'] ?? null;
                if (!is_array($cover) || ($cover['asset_type'] ?? null) !== 'cover' || !($cover['is_active'] ?? false)) {
                    throw new \RuntimeException('Storage cover is unavailable.');
                }
            }

            $filename = (string) ($ebook['original_name'] ?? '');
            $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $entry = PublishingModel::create([
                'name' => $name,
                'delivery_key' => null,
                'filename' => $filename,
                'url' => 'storage://' . (string) $ebookId,
                'public_id' => (string) $ebookId,
                'resource_type' => 'raw',
                'format' => $format,
                'bytes' => (int) ($ebook['file_size'] ?? 0),
                'display_image' => $cover['public_url'] ?? null,
                'display_image_public_id' => $coverId !== false ? (string) $coverId : null,
            ]);
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'File uploaded successfully.',
                'data' => $entry,
            ], 201);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'create storage publication', $error);
        }
    }

    public function update_from_storage(Request $request, Response $response, array $args): Response
    {
        $entryId = $this->positiveInteger($args['publishing_id'] ?? null, 0);
        $body = json_decode((string) $request->getBody(), true);
        if (!is_array($body) || $entryId === 0) {
            return $this->jsonResponse($response, ['error' => 'Invalid request.'], 400);
        }
        $entry = PublishingModel::find($entryId);
        if ($entry === null) {
            return $this->jsonResponse($response, ['error' => 'Publishing entry not found.'], 404);
        }
        $name = $this->validatedName($body['name'] ?? $entry->name, $response);
        if ($name instanceof Response) {
            return $name;
        }

        try {
            $storage = new EbookStorageClient();
            $attributes = ['name' => $name];
            $ebookId = filter_var($body['ebook_file_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($ebookId !== false) {
                $ebookResult = $storage->getFile((int) $ebookId);
                $ebook = $ebookResult['file'] ?? null;
                if (!is_array($ebook) || ($ebook['asset_type'] ?? null) !== 'ebook' || !($ebook['is_active'] ?? false)) {
                    throw new \RuntimeException('Storage ebook is unavailable.');
                }
                $filename = (string) ($ebook['original_name'] ?? '');
                $attributes += [
                    'filename' => $filename,
                    'url' => 'storage://' . (string) $ebookId,
                    'public_id' => (string) $ebookId,
                    'resource_type' => 'raw',
                    'format' => strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
                    'bytes' => (int) ($ebook['file_size'] ?? 0),
                ];
            }
            $coverId = filter_var($body['cover_file_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($coverId !== false) {
                $coverResult = $storage->getFile((int) $coverId);
                $cover = $coverResult['file'] ?? null;
                if (!is_array($cover) || ($cover['asset_type'] ?? null) !== 'cover' || !($cover['is_active'] ?? false)) {
                    throw new \RuntimeException('Storage cover is unavailable.');
                }
                $attributes['display_image'] = $cover['public_url'] ?? null;
                $attributes['display_image_public_id'] = (string) $coverId;
            }
            $entry->fill($attributes)->save();
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Publishing entry updated successfully.',
                'data' => $entry,
            ]);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'update storage publication', $error);
        }
    }

    public function upload_file(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $deliveryKey = is_array($body) ? trim((string) ($body['delivery_key'] ?? '')) : '';
        if ($deliveryKey !== '' && !preg_match('/^[a-z0-9_]{1,32}$/', $deliveryKey)) {
            return $this->jsonResponse($response, [
                'error' => 'delivery_key must contain only lowercase letters, numbers, and underscores.',
            ], 400);
        }
        $name = $this->validatedName(
            is_array($body) ? ($body['name'] ?? null) : null,
            $response
        );
        if ($name instanceof Response) {
            return $name;
        }

        $file = $this->uploadedFile($request, $response);
        if ($file instanceof Response) {
            return $file;
        }

        $displayImageFile = $this->optionalDisplayImage($request, $response);
        if ($displayImageFile instanceof Response) {
            return $displayImageFile;
        }

        $utility = new PublishingFileUtilities();
        $upload = null;
        $displayImage = null;
        try {
            $upload = $utility->upload($file);
            if ($displayImageFile !== null) {
                $displayImage = $utility->uploadDisplayImage($displayImageFile);
            }
        } catch (LengthException $error) {
            $this->cleanupUploadedAsset($utility, $upload, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->jsonResponse($response, [
                'error' => $error->getMessage(),
            ], 413);
        } catch (InvalidArgumentException $error) {
            $this->cleanupUploadedAsset($utility, $upload, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->jsonResponse($response, [
                'error' => $error->getMessage(),
            ], 400);
        } catch (Throwable $error) {
            $this->cleanupUploadedAsset($utility, $upload, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->unexpectedError($response, 'upload publishing file', $error);
        }

        $upload['display_image'] = $displayImage['url'] ?? null;
        $upload['display_image_public_id'] = $displayImage['public_id'] ?? null;
        $upload['name'] = $name;
        $upload['delivery_key'] = $deliveryKey !== '' ? $deliveryKey : null;

        try {
            $entry = PublishingModel::create($upload);

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'File uploaded successfully.',
                'data' => $entry,
            ], 201);
        } catch (Throwable $error) {
            $this->cleanupUploadedAsset($utility, $upload, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->unexpectedError($response, 'save publishing entry', $error);
        }
    }

    public function list_entries(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $page = $this->positiveInteger($query['page'] ?? null, 1);
        $perPage = min($this->positiveInteger($query['per_page'] ?? null, 20), 100);

        try {
            $entries = PublishingModel::query()
                ->orderByDesc('id')
                ->paginate($perPage, ['*'], 'page', $page);

            return $this->jsonResponse($response, [
                'data' => $entries->items(),
                'pagination' => [
                    'currentPage' => $entries->currentPage(),
                    'perPage' => $entries->perPage(),
                    'total' => $entries->total(),
                    'lastPage' => $entries->lastPage(),
                ],
            ]);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'list publishing entries', $error);
        }
    }

    public function get_entry(Request $request, Response $response, array $args): Response
    {
        $entryId = $this->positiveInteger($args['publishing_id'] ?? null, 0);
        if ($entryId === 0) {
            return $this->jsonResponse($response, [
                'error' => 'A valid publishing entry ID is required.',
            ], 400);
        }

        try {
            $entry = PublishingModel::find($entryId);
            if ($entry === null) {
                return $this->jsonResponse($response, [
                    'error' => 'Publishing entry not found.',
                ], 404);
            }

            return $this->jsonResponse($response, ['data' => $entry]);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'read publishing entry', $error);
        }
    }

    public function update_entry(Request $request, Response $response, array $args): Response
    {
        $entryId = $this->positiveInteger($args['publishing_id'] ?? null, 0);
        if ($entryId === 0) {
            return $this->jsonResponse($response, [
                'error' => 'A valid publishing entry ID is required.',
            ], 400);
        }

        try {
            $entry = PublishingModel::find($entryId);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'read publishing entry for update', $error);
        }

        if ($entry === null) {
            return $this->jsonResponse($response, [
                'error' => 'Publishing entry not found.',
            ], 404);
        }

        $body = $request->getParsedBody();
        $name = $entry->name;
        $deliveryKey = $entry->delivery_key;
        if (is_array($body) && array_key_exists('name', $body)) {
            $name = $this->validatedName($body['name'], $response);
            if ($name instanceof Response) {
                return $name;
            }
        }
        if (is_array($body) && array_key_exists('delivery_key', $body)) {
            $deliveryKey = trim((string) $body['delivery_key']);
            if ($deliveryKey !== '' && !preg_match('/^[a-z0-9_]{1,32}$/', $deliveryKey)) {
                return $this->jsonResponse($response, [
                    'error' => 'delivery_key must contain only lowercase letters, numbers, and underscores.',
                ], 400);
            }
            $deliveryKey = $deliveryKey !== '' ? $deliveryKey : null;
        }

        $file = $this->optionalUploadedFile($request, $response);
        if ($file instanceof Response) {
            return $file;
        }

        $displayImageFile = $this->optionalDisplayImage($request, $response);
        if ($displayImageFile instanceof Response) {
            return $displayImageFile;
        }

        $utility = new PublishingFileUtilities();
        $upload = null;
        $displayImage = null;
        $migrated = null;
        try {
            if ($file !== null) {
                $upload = $utility->upload($file);
            }
            if ($displayImageFile !== null) {
                $displayImage = $utility->uploadDisplayImage($displayImageFile);
            }
            $ebookNeedsMigration =
                $upload === null
                && is_string($entry->url)
                && $entry->url !== ''
                && !str_starts_with($entry->url, 'storage://');
            $coverNeedsMigration =
                $displayImage === null
                && is_string($entry->display_image)
                && $entry->display_image !== ''
                && !str_contains($entry->display_image, 'files.mysankofa.org/public/covers/');
            if ($ebookNeedsMigration || $coverNeedsMigration) {
                $migrated = $utility->migrateLegacyAssets(
                    (string) $entry->url,
                    (string) ($entry->filename ?: 'publication'),
                    $coverNeedsMigration ? (string) $entry->display_image : null
                );
                if ($upload === null && is_array($migrated['ebook'] ?? null)) {
                    $upload = $migrated['ebook'];
                }
                if ($displayImage === null && is_array($migrated['cover'] ?? null)) {
                    $displayImage = $migrated['cover'];
                }
            }
        } catch (LengthException $error) {
            $this->cleanupUploadedAsset($utility, $upload ?? null, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->jsonResponse($response, [
                'error' => $error->getMessage(),
            ], 413);
        } catch (InvalidArgumentException $error) {
            $this->cleanupUploadedAsset($utility, $upload ?? null, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->jsonResponse($response, [
                'error' => $error->getMessage(),
            ], 400);
        } catch (Throwable $error) {
            $this->cleanupUploadedAsset($utility, $upload ?? null, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->unexpectedError($response, 'upload replacement publishing file', $error);
        }

        $oldPublicId = $entry->public_id;
        $oldResourceType = $entry->resource_type;
        $oldUrl = $entry->url;
        $oldDisplayImagePublicId = $entry->display_image_public_id;
        $oldDisplayImageUrl = $entry->display_image;
        $entryAttributes = $upload ?? [];
        $entryAttributes['name'] = $name;
        $entryAttributes['delivery_key'] = $deliveryKey;
        if ($displayImage !== null) {
            $entryAttributes['display_image'] = $displayImage['url'];
            $entryAttributes['display_image_public_id'] = $displayImage['public_id'];
        }

        try {
            if (!$entry->fill($entryAttributes)->save()) {
                throw new \RuntimeException('The publishing entry was not saved.');
            }
        } catch (Throwable $error) {
            $this->cleanupUploadedAsset($utility, $upload, 'raw');
            $this->cleanupUploadedAsset($utility, $displayImage, 'image');
            return $this->unexpectedError($response, 'update publishing entry', $error);
        }

        $previousAssetDeleted = true;
        if (
            $upload !== null
            && !str_starts_with((string) $oldUrl, 'storage://')
            && (
                $oldPublicId !== $upload['public_id']
                || $oldResourceType !== $upload['resource_type']
            )
        ) {
            try {
                $previousAssetDeleted = $utility->delete($oldPublicId, $oldResourceType);
            } catch (Throwable $error) {
                error_log(
                    'Failed to delete replaced Cloudinary publishing asset: '
                    . get_class($error) . ': ' . $error->getMessage()
                );
                $previousAssetDeleted = false;
            }
        }

        $previousDisplayImageDeleted = true;
        if ($displayImage !== null && is_string($oldDisplayImagePublicId) && $oldDisplayImagePublicId !== '') {
            try {
                if (!str_contains((string) $oldDisplayImageUrl, 'files.mysankofa.org/public/covers/')) {
                    $previousDisplayImageDeleted = $utility->delete(
                        $oldDisplayImagePublicId,
                        'image'
                    );
                }
            } catch (Throwable $error) {
                error_log(
                    'Failed to delete replaced Cloudinary publishing display image: '
                    . get_class($error) . ': ' . $error->getMessage()
                );
                $previousDisplayImageDeleted = false;
            }
        }

        $payload = [
            'success' => true,
            'message' => 'Publishing entry updated successfully.',
            'data' => $entry,
            'previousAssetDeleted' => $previousAssetDeleted,
            'previousDisplayImageDeleted' => $previousDisplayImageDeleted,
        ];
        if (!$previousAssetDeleted) {
            $payload['warning'] = 'The previous Cloudinary file could not be deleted.';
        }
        if (!$previousDisplayImageDeleted) {
            $payload['displayImageWarning'] = 'The previous display image could not be deleted.';
        }

        return $this->jsonResponse($response, $payload);
    }

    public function delete_entry(Request $request, Response $response, array $args): Response
    {
        $entryId = $this->positiveInteger($args['publishing_id'] ?? null, 0);
        if ($entryId === 0) {
            return $this->jsonResponse($response, [
                'error' => 'A valid publishing entry ID is required.',
            ], 400);
        }

        try {
            $entry = PublishingModel::find($entryId);
        } catch (Throwable $error) {
            return $this->unexpectedError($response, 'delete publishing entry', $error);
        }

        if ($entry === null) {
            return $this->jsonResponse($response, [
                'error' => 'Publishing entry not found.',
            ], 404);
        }

        $utility = new PublishingFileUtilities();
        $cloudinaryDeleted = false;
        try {
            $cloudinaryDeleted = $utility->delete(
                $entry->public_id,
                $entry->resource_type
            );
            if (!$cloudinaryDeleted) {
                error_log(
                    'Cloudinary did not confirm deletion of publishing asset '
                    . $entry->public_id . '.'
                );
            }
        } catch (Throwable $error) {
            error_log(
                'Unable to delete Cloudinary asset '
                . $entry->public_id . ' for publishing entry: '
                . get_class($error) . ': ' . $error->getMessage()
            );
        }

        $displayImageDeleted = true;
        if (
            is_string($entry->display_image_public_id)
            && $entry->display_image_public_id !== ''
        ) {
            try {
                $displayImageDeleted = $utility->delete(
                    $entry->display_image_public_id,
                    'image'
                );
                if (!$displayImageDeleted) {
                    error_log(
                        'Cloudinary did not confirm deletion of publishing display image '
                        . $entry->display_image_public_id . '.'
                    );
                }
            } catch (Throwable $error) {
                error_log(
                    'Unable to delete Cloudinary publishing display image '
                    . $entry->display_image_public_id . ': '
                    . get_class($error) . ': ' . $error->getMessage()
                );
                $displayImageDeleted = false;
            }
        }

        try {
            if (!$entry->delete()) {
                throw new \RuntimeException('The publishing entry was not deleted.');
            }
        } catch (Throwable $error) {
            error_log(
                'Cloudinary asset was deleted but the publishing database entry could not be deleted: '
                . get_class($error) . ': ' . $error->getMessage()
            );

            return $this->jsonResponse($response, [
                'error' => 'The Cloudinary file was deleted, but the publishing entry could not be removed.',
            ], 500);
        }

        $payload = [
            'success' => true,
            'message' => 'Publishing entry deleted successfully.',
            'id' => $entryId,
            'cloudinaryDeleted' => $cloudinaryDeleted,
            'displayImageDeleted' => $displayImageDeleted,
        ];
        if (!$cloudinaryDeleted) {
            $payload['warning'] = 'The publishing entry was deleted, but its Cloudinary file could not be removed.';
        }
        if (!$displayImageDeleted) {
            $payload['displayImageWarning'] = 'The publishing entry was deleted, but its display image could not be removed.';
        }

        return $this->jsonResponse($response, $payload);
    }

    private function uploadedFile(
        Request $request,
        Response $response
    ): UploadedFileInterface|Response {
        $uploadedFiles = $request->getUploadedFiles();
        $file = $uploadedFiles['file'] ?? null;

        if (!$file instanceof UploadedFileInterface) {
            $contentLength = $request->getHeaderLine('Content-Length');
            $status = ctype_digit($contentLength)
                && (int) $contentLength > PublishingFileUtilities::MAX_FILE_SIZE_BYTES
                ? 413
                : 400;
            $message = $status === 413
                ? 'The maximum file size is 500 MB.'
                : 'A file is required in the "file" field.';

            return $this->jsonResponse($response, ['error' => $message], $status);
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            $status = in_array($file->getError(), [
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE,
            ], true) ? 413 : 400;

            return $this->jsonResponse($response, [
                'error' => $status === 413
                    ? 'The maximum file size is 500 MB.'
                    : 'The uploaded file could not be received.',
            ], $status);
        }

        return $file;
    }

    private function optionalUploadedFile(
        Request $request,
        Response $response
    ): UploadedFileInterface|Response|null {
        $uploadedFiles = $request->getUploadedFiles();
        $file = $uploadedFiles['file'] ?? null;

        if ($file === null) {
            return null;
        }
        if (!$file instanceof UploadedFileInterface) {
            return $this->jsonResponse($response, [
                'error' => 'The file field must contain a publishing file.',
            ], 400);
        }
        if ($file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            $status = in_array($file->getError(), [
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE,
            ], true) ? 413 : 400;

            return $this->jsonResponse($response, [
                'error' => $status === 413
                    ? 'The maximum file size is 500 MB.'
                    : 'The uploaded file could not be received.',
            ], $status);
        }

        return $file;
    }

    private function optionalDisplayImage(
        Request $request,
        Response $response
    ): UploadedFileInterface|Response|null {
        $uploadedFiles = $request->getUploadedFiles();
        $image = $uploadedFiles['display_image'] ?? null;
        if ($image === null) {
            return null;
        }
        if (!$image instanceof UploadedFileInterface) {
            return $this->jsonResponse($response, [
                'error' => 'The display_image field must contain an image file.',
            ], 400);
        }
        if ($image->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($image->getError() !== UPLOAD_ERR_OK) {
            $status = in_array($image->getError(), [
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE,
            ], true) ? 413 : 400;

            return $this->jsonResponse($response, [
                'error' => $status === 413
                    ? 'The maximum display image size is 5 MB.'
                    : 'The display image could not be received.',
            ], $status);
        }

        return $image;
    }

    private function validatedName($value, Response $response): string|Response
    {
        if (
            !is_string($value)
            || ($name = trim($value)) === ''
            || preg_match('/\A.{1,255}\z/us', $name) !== 1
        ) {
            return $this->jsonResponse($response, [
                'error' => 'name is required and must be between 1 and 255 characters.',
            ], 400);
        }

        return $name;
    }

    private function cleanupUploadedAsset(
        PublishingFileUtilities $utility,
        ?array $upload,
        string $resourceType
    ): void {
        if ($upload === null || !isset($upload['public_id'])) {
            return;
        }
        if (isset($upload['url']) && str_starts_with((string) $upload['url'], 'storage://')) {
            return;
        }

        try {
            $resourceType = $upload['resource_type'] ?? $resourceType;
            if (!$utility->delete($upload['public_id'], $resourceType)) {
                error_log('Unable to clean up an unused Cloudinary publishing asset.');
            }
        } catch (Throwable $error) {
            error_log(
                'Unable to clean up an unused Cloudinary publishing asset: '
                . get_class($error) . ': ' . $error->getMessage()
            );
        }
    }

    private function positiveInteger($value, int $default): int
    {
        if (!is_string($value) && !is_int($value)) {
            return $default;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validated === false ? $default : $validated;
    }

    private function unexpectedError(
        Response $response,
        string $operation,
        Throwable $error
    ): Response {
        error_log(
            'Failed to ' . $operation . ': '
            . get_class($error) . ': ' . $error->getMessage()
        );

        return $this->jsonResponse($response, [
            'error' => 'Unable to ' . $operation . '.',
        ], 500);
    }

    private function jsonResponse(
        Response $response,
        array $payload,
        int $status = 200
    ): Response {
        $response->getBody()->write((string) json_encode($payload));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
