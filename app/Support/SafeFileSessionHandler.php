<?php

namespace App\Support;

use Illuminate\Session\FileSessionHandler;

/**
 * Race-safe file session handler.
 *
 * Laravel's default FileSessionHandler writes via file_put_contents(..., LOCK_EX),
 * which opens the file with O_TRUNC *before* acquiring LOCK_EX. Under rapid concurrent
 * AJAX requests (such as barcode scanning on the POS screen), a concurrent reader can
 * observe a 0-byte truncated file, treat the request as unauthenticated, and then
 * overwrite the session file with an empty guest session.
 *
 * Opening with "c+b" and acquiring LOCK_EX *before* ftruncate(0) eliminates that window
 * on both Linux and Windows while remaining fully compatible with sharedGet() (LOCK_SH).
 */
class SafeFileSessionHandler extends FileSessionHandler
{
    public function write($sessionId, $data): bool
    {
        $path = $this->path.'/'.$sessionId;

        if (! is_dir($this->path)) {
            @mkdir($this->path, 0755, true);
        }

        $handle = @fopen($path, 'c+b');

        if ($handle === false) {
            return parent::write($sessionId, $data);
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return false;
            }

            try {
                ftruncate($handle, 0);
                rewind($handle);
                $written = fwrite($handle, (string) $data);
                fflush($handle);

                return $written !== false;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
