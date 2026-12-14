<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Therapist profiles, weekly hours and the free slots that follow from them. Times are Indian. */
class TherapistService
{
    private const DAYS_AHEAD = 14;
    private const NOTICE_HOURS = 2;

    public function slotMinutes(): int
    {
        return max(15, (int) config('services.pricing.appointment_minutes', 60));
    }

    /** Therapists a patient can book: those who have set working hours. */
    public function listed(): array
    {
        $rows = User::where('users.role', 'doctor')
            ->whereIn('users.id', DB::table('therapist_hours')->select('user_id'))
            ->leftJoin('therapist_profiles as p', 'p.user_id', '=', 'users.id')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'p.qualification', 'p.languages', 'p.bio']);

        return $rows->map(fn ($r) => [
            'id' => $r->id,
            'name' => $r->name,
            'qualification' => $r->qualification,
            'languages' => $r->languages,
            'bio' => $r->bio,
        ])->values()->all();
    }

    public function profile(int $therapistId): array
    {
        $p = DB::table('therapist_profiles')->where('user_id', $therapistId)->first();

        return [
            'qualification' => $p->qualification ?? '',
            'languages' => $p->languages ?? '',
            'bio' => $p->bio ?? '',
            'hours' => DB::table('therapist_hours')->where('user_id', $therapistId)
                ->orderBy('weekday')->get(['weekday', 'start_time as start', 'end_time as end'])->all(),
        ];
    }

    public function save(int $therapistId, array $data): void
    {
        DB::transaction(function () use ($therapistId, $data) {
            DB::table('therapist_profiles')->updateOrInsert(['user_id' => $therapistId], [
                'qualification' => $data['qualification'] ?? null,
                'languages' => $data['languages'] ?? null,
                'bio' => $data['bio'] ?? null,
                'updated_at' => now(),
            ]);

            DB::table('therapist_hours')->where('user_id', $therapistId)->delete();
            foreach ($data['hours'] ?? [] as $h) {
                DB::table('therapist_hours')->insert([
                    'user_id' => $therapistId,
                    'weekday' => $h['weekday'],
                    'start_time' => $h['start'],
                    'end_time' => $h['end'],
                ]);
            }
        });
    }

    /**
     * Free start times ('Y-m-d H:i:s') for the next two weeks. A patient's own unpaid hold
     * does not hide the slot from them.
     *
     * @return string[]
     */
    public function freeSlots(int $therapistId, ?int $patientId = null): array
    {
        if (!User::whereKey($therapistId)->where('role', 'doctor')->exists()) {
            return [];
        }

        $hours = DB::table('therapist_hours')->where('user_id', $therapistId)->get()->keyBy('weekday');
        $now = Carbon::now('Asia/Kolkata');
        $earliest = $now->copy()->addHours(self::NOTICE_HOURS);
        $minutes = $this->slotMinutes();
        $taken = $this->takenStarts($therapistId, $patientId);

        $slots = [];
        for ($i = 0; $i < self::DAYS_AHEAD; $i++) {
            $day = $now->copy()->startOfDay()->addDays($i);
            $window = $hours->get($day->dayOfWeek);
            if (!$window) {
                continue;
            }

            $slot = $day->copy()->setTimeFromTimeString($window->start_time);
            $end = $day->copy()->setTimeFromTimeString($window->end_time);
            for (; $slot->copy()->addMinutes($minutes)->lte($end); $slot->addMinutes($minutes)) {
                if ($slot->lt($earliest) || $this->overlaps($slot, $taken)) {
                    continue;
                }
                $slots[] = $slot->format('Y-m-d H:i:s');
            }
        }

        return $slots;
    }

    /** Whether another booking already occupies this time. */
    public function isTaken(int $therapistId, Carbon $start, ?int $patientId, ?int $exceptId = null): bool
    {
        // Only paid bookings count here: whoever pays first keeps the slot.
        return $this->overlaps($start, $this->takenStarts($therapistId, $patientId, $exceptId, false));
    }

    private function overlaps(Carbon $start, array $taken): bool
    {
        $minutes = $this->slotMinutes();

        foreach ($taken as $other) {
            if (abs($start->getTimestamp() - $other->getTimestamp()) < $minutes * 60) {
                return true;
            }
        }

        return false;
    }

    /** @return Carbon[] */
    private function takenStarts(int $therapistId, ?int $patientId, ?int $exceptId = null, bool $withHolds = true): array
    {
        return Appointment::where('psychiatrist_id', $therapistId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where(function ($q) use ($patientId, $withHolds) {
                $q->whereIn('status', ['pending', 'confirmed']);
                if (!$withHolds) {
                    return;
                }
                $q->orWhere(fn ($held) => $held->where('status', 'pending_payment')
                        ->where('held_until', '>', now())
                        ->when($patientId, fn ($own) => $own->where('user_id', '!=', $patientId)));
            })
            ->pluck('scheduled_at')
            ->map(fn ($at) => Carbon::parse($at, 'Asia/Kolkata'))
            ->all();
    }
}
