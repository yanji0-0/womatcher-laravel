<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AcceptanceDatasetLock
{
    /** @var array<string, true> */
    private array $heldLocks = [];

    /** @template T @param array<string, mixed> $dataset @param callable(): T $operation @return T */
    public function exclusive(array $dataset, callable $operation): mixed
    {
        $ownerId = (int) ($dataset['owner_id'] ?? 0);
        if ($ownerId < 1) {
            throw new RuntimeException('The dataset lifecycle identity is invalid.');
        }

        $directory = "acceptance-locks/{$ownerId}";
        Storage::disk('local')->makeDirectory($directory);
        // One stable lock per server-authoritative workspace owner coordinates old and
        // replacement dataset identities. Lock files are intentionally retained.
        $path = Storage::disk('local')->path("{$directory}/workspace.lock");
        if (isset($this->heldLocks[$path])) {
            return $operation();
        }
        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('The dataset is temporarily unavailable. Try again.');
        }

        $deadline = microtime(true) + (float) config('acceptance.lifecycle_lock_timeout_seconds', 3);
        try {
            do {
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    $this->heldLocks[$path] = true;
                    try {
                        return $operation();
                    } finally {
                        unset($this->heldLocks[$path]);
                        flock($handle, LOCK_UN);
                    }
                }
                usleep(20_000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('The dataset is being changed by another request. Refresh and try again.');
        } catch (Throwable $exception) {
            throw $exception;
        } finally {
            fclose($handle);
        }
    }
}
