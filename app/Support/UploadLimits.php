<?php

namespace App\Support;

/**
 * The server's own upload ceilings, read from php.ini at runtime so the UI can
 * never contradict the server.
 *
 * Background: PHP throws away the ENTIRE request body (every field and every
 * file) when a POST exceeds post_max_size, before the application sees any of
 * it. A week-long Travel claim with many receipts easily passes 8MB, and the
 * user then loses the whole form. The UI therefore keeps the running total of
 * attached files under this budget.
 */
class UploadLimits
{
    /** Room kept for the ordinary form fields and multipart framing. */
    const FORM_OVERHEAD_BYTES = 1048576;

    /** A php.ini size shorthand ("8M", "50M", "1G", "512K", "0", "-1") in bytes; 0 means unlimited. */
    public static function iniBytes($raw): int
    {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '0' || $raw === '-1') {
            return 0;
        }

        $value = (float) $raw;
        switch (strtoupper(substr($raw, -1))) {
            case 'G':
                $value *= 1024;
                // no break
            case 'M':
                $value *= 1024;
                // no break
            case 'K':
                $value *= 1024;
        }

        return (int) $value;
    }

    /** post_max_size in bytes (0 = unlimited). */
    public static function postMaxBytes(): int
    {
        return self::iniBytes(ini_get('post_max_size'));
    }

    /**
     * Total size of attached files one submission may carry: post_max_size
     * minus room for the form fields. 0 = no limit enforced.
     */
    public static function safePostBytes(): int
    {
        $max = self::postMaxBytes();
        if ($max <= 0) {
            return 0;
        }

        return max(1048576, $max - self::FORM_OVERHEAD_BYTES);
    }
}
