<?php

namespace App\Domain\Shared\Actions;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

class MarkEmailUndeliverableAction
{
    /**
     * True when the SMTP server permanently rejected the recipient address
     * (550/551/553 with a 5.1.x status or recipient-unknown text). Temporary
     * 4xx failures and other 5xx errors return false.
     */
    public static function isPermanentRecipientRejection(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof UnexpectedResponseException) {
                continue;
            }

            if (! in_array((int) $current->getCode(), [550, 551, 553], true)) {
                continue;
            }

            $message = $current->getMessage();

            if (preg_match('/\b5\.1\.\d+\b/', $message) === 1
                || preg_match('/recipient|mailbox|user unknown|no such user|does not exist/i', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Flag the user's email address as undeliverable. Returns true when this
     * call set the flag (atomic claim: later calls return false).
     */
    public function execute(User $user, Throwable $e): bool
    {
        $code = self::rejectionCode($e);

        // Generic reason only — the server's reply can echo the address.
        $claimed = User::whereKey($user->getKey())
            ->whereNull('email_undeliverable_at')
            ->update([
                'email_undeliverable_at' => now(),
                'email_undeliverable_reason' => 'The mail server rejected this address (SMTP '.$code.') on '.now()->toDateString().'.',
            ]);

        if ($claimed !== 1) {
            return false;
        }

        Log::warning('Email address marked undeliverable after a permanent SMTP rejection', [
            'user_id' => $user->getKey(),
            'smtp_code' => $code,
        ]);

        return true;
    }

    private static function rejectionCode(Throwable $e): int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof UnexpectedResponseException && in_array((int) $current->getCode(), [550, 551, 553], true)) {
                return (int) $current->getCode();
            }
        }

        return 550;
    }
}
