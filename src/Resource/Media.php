<?php

declare(strict_types=1);

namespace OmniSocials\Resource;

class Media extends AbstractResource
{
    /**
     * `GET /media` - list the media library (newest first). Each item
     * carries `width` and `height` (pixels; null for videos and older
     * files).
     *
     * @param array{limit?: int, offset?: int, search?: string, folder_id?: string} $params
     */
    public function list(array $params = []): mixed
    {
        return $this->client->get('/media', [
            'limit' => $params['limit'] ?? null,
            'offset' => $params['offset'] ?? null,
            'search' => $params['search'] ?? null,
            'folder_id' => $params['folder_id'] ?? null,
        ]);
    }

    /**
     * `GET /media/:id` - fetch a single media item.
     */
    public function get(string $id): mixed
    {
        return $this->client->get('/media/' . $this->encodePathSegment($id));
    }

    /**
     * `POST /media/upload` - upload a file as multipart form data (max 50MB
     * for images, 100MB request cap overall; use `uploadFromUrl()` or
     * `createUploadUrl()` for larger videos, up to 1GB).
     *
     * Give the file in one of three ways:
     * - `path`: a file on disk (a string path or an SplFileInfo);
     * - `contents`: the raw file contents as a string (pass `filename` so the
     *   API can detect the type);
     * - `file`: a CURLFile or SplFileInfo (a file on disk), or a string of raw
     *   contents, as `contents`.
     * A string in `file` is never opened as a path: one that names an
     * existing file is refused (use `path`), so bytes that came from a user
     * can never make the SDK upload a file of your server (security scan
     * 2026-12-01, F97). A PDF is rasterized into image slides and returned as
     * a carousel (`slides` + `media_ids`); pass `pdf_mode` => 'document' to
     * keep it as ONE item of type "document" whose single id in `media_ids`
     * expands into every page.
     *
     * @param array{path?: string|\SplFileInfo, contents?: string, file?: string|\CURLFile|\SplFileInfo, filename?: string, name?: string, folder?: string, folder_id?: string, pdf_mode?: 'slides'|'document'} $params
     */
    public function upload(array $params): mixed
    {
        $filePart = $this->uploadPart($params);
        $fields = ['file' => $filePart];
        foreach (['name', 'folder', 'folder_id', 'pdf_mode'] as $key) {
            if (isset($params[$key])) {
                $fields[$key] = (string) $params[$key];
            }
        }

        return $this->client->postMultipart('/media/upload', $fields);
    }

    /**
     * The multipart file part of upload(). Decides by the parameter and the
     * type, never by whether a string happens to name a file.
     */
    private function uploadPart(array $params): \CURLFile|\CURLStringFile
    {
        $filename = isset($params['filename']) ? (string) $params['filename'] : null;
        $given = array_values(array_filter(
            ['path', 'contents', 'file'],
            static fn (string $key): bool => array_key_exists($key, $params) && $params[$key] !== null
        ));
        if (count($given) !== 1) {
            throw new \InvalidArgumentException(
                "Pass exactly one of 'path' (a file on disk), 'contents' (the raw file contents) or 'file'."
            );
        }
        $key = $given[0];
        $value = $params[$key];

        if ($value instanceof \CURLFile) {
            if ($key !== 'file') {
                throw new \InvalidArgumentException("A CURLFile goes in 'file'.");
            }
            return $filename === null ? $value : new \CURLFile($value->getFilename(), $value->getMimeType() ?: null, $filename);
        }
        if ($value instanceof \SplFileInfo) {
            if ($key === 'contents') {
                throw new \InvalidArgumentException("'contents' takes the raw file contents as a string; pass a file as 'path'.");
            }
            $value = $value->getPathname();
            $key = 'path';
        }
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException(
                "The file is required: 'path' (a file on disk), 'contents' (the raw file contents as a string) or 'file'."
            );
        }

        if ($key === 'path') {
            if (!is_file($value) || !is_readable($value)) {
                throw new \InvalidArgumentException("'path' is not a readable file.");
            }
            return new \CURLFile($value, null, $filename ?? basename($value));
        }
        if ($key === 'file' && self::namesAFile($value)) {
            throw new \InvalidArgumentException(
                "'file' takes the raw file contents and this string names a file. Pass a file on disk as 'path' => ..."
            );
        }
        return new \CURLStringFile($value, $filename ?? 'upload.bin');
    }

    /** True when a string could be, and is, the path of an existing file. */
    private static function namesAFile(string $value): bool
    {
        if (strlen($value) > 4096 || str_contains($value, "\0") || preg_match('/[\r\n]/', $value) === 1) {
            return false; // file contents, not a path
        }
        return @is_file($value);
    }

    /**
     * `POST /media/upload-from-url` - the server fetches a public URL
     * (files up to 1GB; large videos finish processing in the background and
     * come back with status "processing"). A file over 100 MB that could not
     * be queued for processing answers `503 processing_unavailable`: send the
     * same request again in a minute.
     *
     * @param array{url: string, filename?: string, name?: string, folder?: string, folder_id?: string, pdf_mode?: 'slides'|'document'} $params
     */
    public function uploadFromUrl(array $params): mixed
    {
        return $this->client->post('/media/upload-from-url', $params);
    }

    /**
     * `POST /media/upload-from-base64` - upload base64-encoded file data
     * (no data URI prefix).
     *
     * @param array{data: string, mime_type: string, filename?: string, name?: string, folder?: string, folder_id?: string, pdf_mode?: 'slides'|'document'} $params
     */
    public function uploadFromBase64(array $params): mixed
    {
        return $this->client->post('/media/upload-from-base64', $params);
    }

    /**
     * `POST /media/create-upload-url` - mint a one-time presigned upload URL
     * for large files (up to 1GB). POST the file as multipart form data
     * (field name "file") to the returned `upload_url` within
     * `expires_in_seconds`; no auth headers are needed on that second request.
     */
    public function createUploadUrl(): mixed
    {
        return $this->client->post('/media/create-upload-url');
    }

    /**
     * `POST /media/check` - preflight a file's compatibility with the
     * workspace's connected platforms BEFORE uploading. Provide one of: a
     * public `url`, an existing `media_id`, or `size_bytes` + `mime`.
     *
     * The result carries `file` (`size_bytes`, `mime`, `size_known`,
     * `width`, `height`; the pixel size is known for library images, null
     * otherwise), `connected_platforms`, `compatible`, `warnings`, `summary`
     * and `fit`: one entry per connected channel with a fit rule for an
     * IMAGE as a feed post (`platform`, `display_name`, `fits`, `ratio`,
     * `shown` = `whole` | `cut`, `target`, `default_action` = `crop` |
     * `keep` | null, `message`). `fits: false` = the ratio is outside the
     * window the channel shows uncropped; `default_action` is what a post
     * create does unless the post's `media_fit` says otherwise. Empty for
     * videos and unknown sizes.
     *
     * @param array{url?: string, media_id?: string, size_bytes?: int, mime?: string} $params
     */
    public function check(array $params): mixed
    {
        return $this->client->post('/media/check', $params);
    }

    /**
     * `PATCH /media/:id` - rename a file (`name`) and/or move it into a
     * folder (`folder_id`, or null for the root).
     *
     * @param array<string, mixed> $params
     */
    public function update(string $id, array $params): mixed
    {
        return $this->client->patch('/media/' . $this->encodePathSegment($id), $params);
    }

    /**
     * `DELETE /media/:id` - delete a media file. Returns null (204). Fails
     * with 409 `media_in_use` when the file is attached to a scheduled or
     * publishing post.
     */
    public function delete(string $id): mixed
    {
        return $this->client->delete('/media/' . $this->encodePathSegment($id));
    }
}
