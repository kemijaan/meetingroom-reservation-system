<?php

declare(strict_types=1);

namespace Reservation\Services;

use finfo;
use Reservation\PrivateStorage;
use RuntimeException;

final class LegacyAttachments
{
    private string $source;
    private string $destination;

    public function __construct(string $source, string $privateStorage)
    {
        $this->source = $source;
        $this->destination = $privateStorage;
    }

    public function inspect(array $references): array
    {
        $files = [];
        $issues = [];
        $warnings = [];
        $referenced = [];
        $root = realpath($this->source);
        $mime = new finfo(FILEINFO_MIME_TYPE);

        foreach ($references as [$id, $path]) {
            // V1 stored relative paths directly beneath uploads/.
            if (!preg_match('~^uploads/([A-Za-z0-9._-]+)$~D', $path, $matches) || in_array($matches[1], ['.', '..'], true)) {
                $issues[] = 'Attachment reference is outside the supported V1 upload layout (reservation ID ' . $id . ')';
                continue;
            }
            $name = $matches[1];
            $filename = $this->source . '/' . $name;
            $resolved = realpath($filename);
            if ($root === false || $resolved === false || dirname($resolved) !== $root || is_link($filename) || !is_file($resolved) || !is_readable($resolved)) {
                $issues[] = 'Missing or unreadable attachment (reservation ID ' . $id . ')';
                continue;
            }
            if (isset($referenced[$resolved])) {
                $warnings[] = 'Reservations share a legacy attachment (IDs ' . $referenced[$resolved] . ', ' . $id . ')';
            }
            $referenced[$resolved] = (int) $id;
            $hash = hash_file('sha256', $resolved);
            $size = filesize($resolved);
            $type = $mime->file($resolved);
            if ($hash === false || $size === false || $type === false) {
                $issues[] = 'Cannot inventory attachment content (reservation ID ' . $id . ')';
                continue;
            }
            $files[] = [
                'id' => (int) $id, 'source' => $resolved, 'hash' => $hash, 'size' => $size, 'type' => $type,
                'name' => $name, 'key' => 'legacy-' . $id . '-' . $hash,
            ];
        }

        if ($root !== false && is_dir($root)) {
            $unreferenced = 0;
            foreach (new \FilesystemIterator($root) as $entry) {
                if ($entry->isFile() && !isset($referenced[$entry->getRealPath()])) {
                    $unreferenced++;
                }
            }
            if ($unreferenced > 0) {
                $warnings[] = $unreferenced . ' unreferenced file(s) in legacy uploads. Keep them in the backup inventory.';
            }
        }

        return [$files, $issues, $warnings];
    }

    public function copy(array $file): void
    {
        $directory = PrivateStorage::directory($this->destination, 'attachments', true);
        if ($directory === null) {
            throw new RuntimeException('Cannot access private attachment directory');
        }
        $target = $directory . '/' . $file['key'];
        if (is_file($target) && !is_link($target) && hash_file('sha256', $target) === $file['hash']) {
            return;
        }
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('Private attachment destination is unsafe or differs from the legacy file');
        }

        $temporary = tempnam($directory, 'migration-');
        if ($temporary === false || dirname($temporary) !== $directory) {
            throw new RuntimeException('Cannot stage attachment in private storage');
        }
        try {
            if (!copy($file['source'], $temporary) || hash_file('sha256', $temporary) !== $file['hash'] || !rename($temporary, $target)) {
                throw new RuntimeException('Attachment copy failed checksum verification (reservation ID ' . $file['id'] . ')');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
