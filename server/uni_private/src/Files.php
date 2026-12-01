<?php
declare(strict_types=1);

namespace Uni;

/** Secure upload handling. Files live outside the web root and are served only through authorised endpoints. */
final class Files
{
    private const EXT_MIME = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'apk' => ['application/vnd.android.package-archive', 'application/zip', 'application/java-archive', 'application/octet-stream'],
    ];

    private const PURPOSE_EXT = [
        'submission' => ['pdf', 'jpg', 'jpeg', 'png'],
        'assignment' => ['pdf', 'jpg', 'jpeg', 'png', 'docx', 'pptx'],
        'material' => ['pdf', 'jpg', 'jpeg', 'png', 'docx', 'pptx'],
        'apk' => ['apk'],
    ];

    public static function root(): string
    {
        return UNI_PRIVATE . '/storage';
    }

    public static function maxBytes(string $purpose): int
    {
        return ($purpose === 'apk' ? Env::int('APK_MAX_MB', 150) : max(1, Settings::int('upload_max_mb'))) * 1024 * 1024;
    }

    /** @param array{name?:string,tmp_name?:string,size?:int,error?:int} $up an entry of $_FILES */
    public static function store(array $up, string $purpose, int $ownerId): array
    {
        $allowed = self::PURPOSE_EXT[$purpose] ?? null;
        if (!$allowed) {
            throw new ApiException(500, 'Unknown upload purpose', 'server_error');
        }
        $err = (int)($up['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            $msg = [UPLOAD_ERR_INI_SIZE => 'File exceeds the server upload limit (upload_max_filesize).', UPLOAD_ERR_FORM_SIZE => 'File is too large.',
                UPLOAD_ERR_PARTIAL => 'Upload was interrupted.', UPLOAD_ERR_NO_FILE => 'No file was uploaded.'][$err] ?? 'Upload failed.';
            throw new ApiException($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE ? 413 : 422, $msg, 'upload_failed');
        }
        $tmp = (string)($up['tmp_name'] ?? '');
        $testing = Env::get('APP_ENV') === 'testing';
        if ($tmp === '' || (!$testing && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new ApiException(422, 'Invalid upload.', 'upload_failed');
        }
        $size = (int)filesize($tmp);
        if ($size <= 0 || $size > self::maxBytes($purpose)) {
            throw new ApiException(413, 'File is empty or larger than ' . intdiv(self::maxBytes($purpose), 1048576) . ' MB.', 'file_too_large');
        }
        $name = self::cleanName((string)($up['name'] ?? 'file'));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            throw new ApiException(422, 'File type not allowed. Allowed: ' . implode(', ', $allowed), 'file_type_not_allowed');
        }
        $mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, self::EXT_MIME[$ext], true)) {
            throw new ApiException(422, 'File content does not match its extension.', 'file_type_mismatch');
        }
        $head = (string)file_get_contents($tmp, false, null, 0, 8);
        if ($ext === 'pdf' && !str_starts_with($head, '%PDF-')) {
            throw new ApiException(422, 'Not a valid PDF file.', 'file_type_mismatch');
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png'], true) && @getimagesize($tmp) === false) {
            throw new ApiException(422, 'Not a valid image file.', 'file_type_mismatch');
        }
        if (in_array($ext, ['docx', 'pptx', 'apk'], true)) {
            $z = new \ZipArchive();
            $needle = ['docx' => 'word/document.xml', 'pptx' => 'ppt/presentation.xml', 'apk' => 'AndroidManifest.xml'][$ext];
            if (!str_starts_with($head, "PK\x03\x04") || $z->open($tmp) !== true || $z->locateName($needle) === false) {
                throw new ApiException(422, 'Not a valid ' . strtoupper($ext) . ' file.', 'file_type_mismatch');
            }
            $z->close();
        }
        $sub = ($purpose === 'apk' ? 'apk' : 'uploads/' . date('Y/m'));
        $dir = self::root() . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new ApiException(500, 'Storage directory is not writable.', 'storage_error');
        }
        $stored = $sub . '/' . Util::token(16) . '.' . $ext;
        $dest = self::root() . '/' . $stored;
        $ok = $testing ? copy($tmp, $dest) : move_uploaded_file($tmp, $dest);
        if (!$ok) {
            throw new ApiException(500, 'Could not save the file.', 'storage_error');
        }
        @chmod($dest, 0640);
        $id = Db::insert('files', [
            'owner_id' => $ownerId, 'original_name' => $name, 'stored_name' => $stored, 'mime' => $mime, 'size_bytes' => $size,
            'sha256' => hash_file('sha256', $dest), 'purpose' => $purpose, 'created_at' => Util::now(),
        ]);
        return self::find($id);
    }

    public static function cleanName(string $n): string
    {
        $n = basename(str_replace('\\', '/', $n));
        $n = preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $n) ?? 'file';
        return mb_substr(trim($n, '. '), 0, 120) ?: 'file';
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM files WHERE id=?', [$id]);
    }

    public static function path(array $row): string
    {
        $p = realpath(self::root() . '/' . $row['stored_name']);
        $root = realpath(self::root());
        if (!$p || !$root || !str_starts_with($p, $root . DIRECTORY_SEPARATOR)) {
            throw new ApiException(404, 'File not found', 'not_found');
        }
        return $p;
    }

    public static function response(array $row, bool $inline = false): Response
    {
        $mime = $row['mime'] === 'application/octet-stream' || $row['mime'] === 'application/zip'
            ? (['docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'apk' => 'application/vnd.android.package-archive'][strtolower(pathinfo($row['stored_name'], PATHINFO_EXTENSION))] ?? $row['mime'])
            : $row['mime'];
        return Response::file(self::path($row), $mime, $row['original_name'], $inline && str_starts_with($mime, 'image/'));
    }

    public static function delete(?int $id): void
    {
        if (!$id || !($row = self::find($id))) {
            return;
        }
        try {
            @unlink(self::path($row));
        } catch (ApiException) {
        }
        Db::delete('files', 'id=?', [$id]);
    }
}
