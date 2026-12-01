<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Routine inspection and service-request events remain in their oversight
 * modules, without adding Super Admin bell notifications. Monitoring and
 * annual compliance notices keep their existing separate delivery paths.
 * The acting user is skipped so a Super Admin never notifies themself.
 */
class SuperAdminNotifier
{
    public static function notify(string $title, string $message, string $type, string $link): void
    {
        if (in_array($type, ['Request Update', 'Inspection Scheduled', 'Inspection Rescheduled', 'Inspection Cancelled', 'Inspection Completed'], true)) {
            return;
        }

        $recipients = User::where('role', 'super_admin')
            ->where('status', 'active')
            ->when(Auth::id(), fn ($q) => $q->where('id', '!=', Auth::id()))
            ->get();

        foreach ($recipients as $recipient) {
            Notification::create([
                'user_id' => $recipient->id,
                'title'   => $title,
                'message' => $message,
                'type'    => $type,
                'link'    => $link,
                'is_read' => false,
            ]);
        }
    }
}
