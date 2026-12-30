<?php

namespace App\Services;

use App\Models\TrainingResource;
use App\Models\TrainingVideoProgress;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class VideoIntervalCredit
{
    /**
     * The caller holds the learner row lock. Merge only plausible, newly
     * watched intervals within the elapsed-time budget. A replay cannot earn
     * those same seconds again, including across devices. Browser telemetry
     * cannot prove attention or defeat a determined modified client.
     */
    public function credit(User $user, TrainingResource $resource, array $intervals, int $position, int $budget): int
    {
        $state = TrainingVideoProgress::query()->firstOrNew(['user_id' => $user->id, 'resource_id' => $resource->id]);
        $old = $state->watched_ranges ?? [];
        // The admin duration is in whole minutes, not exact media length.
        // Allow rounding of the last partial minute, capped to two hours.
        $maximum = $resource->duration_minutes > 0 ? min(7200000, ((int) $resource->duration_minutes + 1) * 60000) : 7200000;
        $previous = $this->merge($old);
        $incoming = [];
        foreach ($intervals as $interval) {
            $start = (int) $interval['start'];
            $end = (int) $interval['end'];
            if ($start < 0 || $end <= $start || $end > $maximum || $end - $start > 120000) {
                throw ValidationException::withMessages(['video_intervals' => ['Playback intervals are outside the configured video duration.']]);
            }
            $incoming[] = [$start, $end];
        }
        $incoming = $this->merge($incoming);
        // Never record more media coverage than the server elapsed-time budget.
        // Reject rather than arbitrarily clip valid intervals after a lost request.
        $new = $this->merge(array_merge($previous, $incoming));
        $unique = $this->length($new) - $this->length($previous);
        if ($unique > max(0, $budget) * 1000 + 999) {
            throw ValidationException::withMessages(['video_intervals' => ['Playback exceeds the elapsed learning-time allowance.']]);
        }
        if (count($new) > 7200) {
            throw ValidationException::withMessages(['video_intervals' => ['Playback history is too fragmented; resume continuous playback.']]);
        }
        // Carry fractional media coverage across requests. Old historical totals
        // remain unchanged; only new complete seconds are credited.
        $credited = min($budget, intdiv($this->length($new), 1000) - intdiv($this->length($previous), 1000));
        $state->watched_ranges = $new;
        $state->position_ms = min($maximum, max(0, $position));
        $state->save();
        return max(0, $credited);
    }

    private function merge(array $ranges): array
    {
        usort($ranges, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else $merged[] = [$start, $end];
        }
        return $merged;
    }

    private function length(array $ranges): int
    {
        return array_sum(array_map(fn (array $range): int => $range[1] - $range[0], $ranges));
    }
}
