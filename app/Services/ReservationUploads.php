<?php

declare(strict_types=1);

namespace Reservation\Services;

use finfo;
use Reservation\Config;
use Reservation\ErrorHandler;
use Reservation\PrivateStorage;
use RuntimeException;
use ZipArchive;

final class ReservationUploads
{
    private string $storage;
    private int $maxBytes;

    public function __construct(Config $config)
    {
        $this->storage = $config->get('APP_STORAGE_PATH');
        $this->maxBytes = $config->integer('UPLOAD_MAX_BYTES', 1);
    }

    public function stage(?array $file): ?array
    {
        if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $error = $file['error'] ?? null;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new ReservationException('attachment_size');
        }
        $source = $file['tmp_name'] ?? null;
        $name = $file['name'] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source) || !is_string($name)
            || !preg_match('/^[^\p{Cc}]{1,255}$/uD', $name) || str_contains($name, '/') || str_contains($name, '\\')) {
            throw new ReservationException('attachment_invalid');
        }

        $size = filesize($source);
        if ($size === false || $size < 1 || $size > $this->maxBytes) {
            throw new ReservationException('attachment_size');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source);
        $type = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => $mime === 'application/pdf' ? $mime : null,
            'doc' => $mime === 'application/msword' ? $mime : null,
            'docx' => $this->isWordPackage($source, $mime) ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : null,
            default => null,
        };
        if ($type === null) {
            throw new ReservationException('attachment_type');
        }

        $hash = hash_file('sha256', $source);
        $key = bin2hex(random_bytes(32));
        $directory = PrivateStorage::directory($this->storage, 'attachments', true);
        if ($hash === false || $directory === null || !@move_uploaded_file($source, $directory . '/' . $key)) {
            throw new ReservationException('attachment_storage');
        }

        return ['key' => $key, 'name' => $name, 'type' => $type, 'size' => $size, 'sha256' => $hash];
    }

    public function discard(array $file): void
    {
        $directory = PrivateStorage::directory($this->storage, 'attachments');
        if ($directory === null || !@unlink($directory . '/' . $file['key'])) {
            ErrorHandler::log($this->storage, new RuntimeException('Cannot remove staged reservation attachment ' . $file['key']));
        }
    }

    public function openDownload(?string $key): array
    {
        $directory = PrivateStorage::directory($this->storage, 'attachments');
        if ($key === null || $directory === null || !preg_match('/^(?:legacy-[0-9]+-)?[a-f0-9]{64}$/D', $key)) {
            throw new ReservationException('attachment_missing');
        }
        $path = $directory . '/' . $key;
        $file = realpath($path);
        if ($file === false || dirname($file) !== $directory || is_link($path) || !is_file($file)) {
            throw new ReservationException('attachment_missing');
        }
        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            throw new ReservationException('attachment_missing');
        }
        $stat = fstat($stream);
        if ($stat === false) {
            fclose($stream);
            throw new ReservationException('attachment_missing');
        }
        return [$stream, $stat['size']];
    }

    private function isWordPackage(string $source, $mime): bool
    {
        if (!in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true)
            || !class_exists(ZipArchive::class)) {
            return false;
        }
        $archive = new ZipArchive();
        if (@$archive->open($source, ZipArchive::CHECKCONS) !== true) {
            return false;
        }
        try {
            if ($archive->numFiles > 2048 || $archive->locateName('[Content_Types].xml') === false
                || $archive->locateName('word/document.xml') === false) {
                return false;
            }
            $remaining = 64 * 1024 * 1024;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if ($entry === false || $entry['size'] > $remaining || ($entry['encryption_method'] ?? 0) !== 0
                    || preg_match('~(^/|^[a-z]:|(?:^|/)\.\.(?:/|$)|(?:^|/)vbaProject\.bin$)~i', str_replace('\\', '/', $entry['name']))) {
                    return false;
                }
                $remaining -= $entry['size'];
            }
            return true;
        } finally {
            $archive->close();
        }
    }
}
