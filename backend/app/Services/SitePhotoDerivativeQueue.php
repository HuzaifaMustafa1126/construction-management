<?php

namespace App\Services;

use App\Jobs\GenerateSitePhotoDerivatives;
use Illuminate\Queue\DatabaseQueue;
use Throwable;

class SitePhotoDerivativeQueue
{
    private const MAX_QUEUE_ROWS = 1000;

    public static function outstandingWork(int $companyId, int $projectId, int $photoId, ?DatabaseQueue $queue): ?string
    {
        if ($queue === null) {
            return 'queue_state_uncertain';
        }
        try {
            $rows = $queue->getDatabase()->table(config('queue.connections.database.table'))->useWritePdo()
                ->where('queue', GenerateSitePhotoDerivatives::QUEUE)->orderBy('id')->limit(self::MAX_QUEUE_ROWS + 1)->pluck('payload');
        } catch (Throwable) {
            return 'queue_state_uncertain';
        }
        if ($rows->count() > self::MAX_QUEUE_ROWS) {
            return 'queue_state_uncertain';
        }
        $type = GenerateSitePhotoDerivatives::class;
        $pattern = '~\A'.preg_quote($type, '~').':([1-9][0-9]*):([1-9][0-9]*):([1-9][0-9]*):([1-9][0-9]*)\z~';
        $uncertain = false;
        foreach ($rows as $payload) {
            $data = json_decode($payload, true, 16);
            $name = $data['displayName'] ?? null;
            if (($data['data']['commandName'] ?? null) !== $type || ! is_string($name) || ! preg_match($pattern, $name, $parts)) {
                $uncertain = true;

                continue;
            }
            if ([$parts[1], $parts[2], $parts[3]] === [(string) $companyId, (string) $projectId, (string) $photoId]) {
                return 'outstanding_job';
            }
        }

        return $uncertain ? 'queue_state_uncertain' : null;
    }
}
