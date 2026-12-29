<?php

namespace App\Services\ApprovalReminder;

use App\Support\FonnteMessenger;

class FonnteClient
{
    public function send(string $target, string $message): array
    {
        $result = FonnteMessenger::send($target, $message, ['channel' => 'approval_reminder']);

        if ($result === null) {
            throw new \RuntimeException('Fonnte send failed or phone number is invalid');
        }

        // Fonnte menjawab 200 dengan status:false untuk token salah atau perangkat terputus.
        if (empty($result['status'])) {
            throw new \RuntimeException('Fonnte rejected the message: ' . ($result['reason'] ?? 'no valid response'));
        }

        return $result;
    }
}