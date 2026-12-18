<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Contracts\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * In-app + email notifications (P0). SMS/push are P2 adapters and not implemented.
 * Mandatory security notices are always delivered in-app regardless of preferences.
 */
class NotificationService implements NotificationDispatcher
{
    public function notify(int $userId, ?int $organizationId, string $type, string $title, ?string $body = null, bool $mandatory = false): void
    {
        $prefs = DB::table('iam_user_preferences')->where('user_id', $userId)->value('notification_channels');
        $channels = $prefs ? json_decode($prefs, true) : ['in_app', 'email'];

        if ($mandatory || in_array('in_app', $channels, true)) {
            DB::table('iam_notifications')->insert([
                'user_id' => $userId, 'organization_id' => $organizationId, 'type' => $type,
                'title' => Str::limit($title, 250), 'body' => $body ? Str::limit($body, 995) : null,
                'mandatory' => $mandatory, 'created_at' => now(),
            ]);
        }
        if ($mandatory || in_array('email', $channels, true)) {
            $email = DB::table('users')->where('id', $userId)->value('email');
            if ($email) {
                try {
                    Mail::raw(($body ?? $title)."\n\n— EstateOS IAM", fn ($m) => $m->to($email)->subject($title));
                } catch (\Throwable $e) {
                    Log::warning('IAM notification email failed', ['type' => $type, 'user_id' => $userId]);
                }
            }
        }
    }
}
