<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NotificationService;
use App\Support\Language;
use Illuminate\Console\Command;

/**
 * One-off "please update the app" push to every app user, each in their own language.
 * Run it once the new version is fully live on Google Play.
 *
 *   php artisan app:send-update-reminder --user=12     # try it on one account first
 *   php artisan app:send-update-reminder --dry-run     # how many users, per language; sends nothing
 *   php artisan app:send-update-reminder               # everyone (asks to confirm; --force skips)
 */
class SendAppUpdateReminder extends Command
{
    protected $signature = 'app:send-update-reminder
        {--user= : Send only to this user id (to test)}
        {--dry-run : Count the users per language and send nothing}
        {--force : Do not ask for confirmation}';

    protected $description = 'Send a one-time "update the app" push notification to app users';

    public function handle(NotificationService $push): int
    {
        if ($id = $this->option('user')) {
            $user = User::find($id);
            if (!$user || !$user->fcmToken) {
                $this->error("User $id was not found or has no saved push token.");
                return self::FAILURE;
            }
            $ok = $this->send($push, $user);
            $this->info($ok ? "Sent to user $id." : "Sending to user $id failed (see the log).");
            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $recipients = fn () => User::where('role', 'anonymous')->whereNotNull('fcmToken');

        $byLanguage = $recipients()->get(['language'])
            ->groupBy(fn ($u) => Language::normalize($u->language))
            ->map->count()->sortDesc();
        $total = $byLanguage->sum();

        foreach ($byLanguage as $code => $count) {
            $this->line("  $code: $count");
        }
        $this->info("$total users with a push token.");

        if ($this->option('dry-run') || $total === 0) {
            return self::SUCCESS;
        }
        if (!$this->option('force') && !$this->confirm("Send the update reminder to $total users?")) {
            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        $recipients()->chunkById(200, function ($users) use ($push, &$sent, &$failed) {
            foreach ($users as $user) {
                $this->send($push, $user) ? $sent++ : $failed++;
            }
        });

        $this->info("Done: $sent sent, $failed failed.");
        return self::SUCCESS;
    }

    private function send(NotificationService $push, User $user): bool
    {
        return $push->sendToUser(
            $user->fcmToken,
            Language::text('push.app_update_title', $user->language),
            Language::text('push.app_update_body', $user->language),
            ['screen' => 'home', 'type' => 'app_update'],
        );
    }
}
