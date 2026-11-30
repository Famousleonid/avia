<?php

namespace App\Services\Events;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

abstract class BirthdayEvent implements AnnualEventDefinition
{
    protected const DAYS_BEFORE = 0;

    public function dueSubjects(): Collection
    {
        $birthday = $this->celebratedDate();

        return User::query()
            ->whereMonth('birthday', $birthday->month)
            ->where(function ($query) use ($birthday): void {
                $query->whereDay('birthday', $birthday->day);
                // Match the birthday background's date for February 29.
                if ($birthday->month === 2 && $birthday->day === 28 && ! $birthday->isLeapYear()) {
                    $query->orWhereDay('birthday', 29);
                }
            })
            ->get(['id', 'name', 'birthday']);
    }

    public function recipients($subject): array
    {
        return [];
    }

    public function repeatEveryMinutes(): int
    {
        return 0;
    }

    public function occurrenceStartsAt(): CarbonInterface
    {
        // A reminder for January 1 or 2 can already be sent in December.
        return $this->celebratedDate()->startOfYear()->subDays(static::DAYS_BEFORE);
    }

    protected function age(User $subject): int
    {
        return max(0, $this->celebratedDate()->year - $subject->birthday->year);
    }

    private function celebratedDate(): CarbonInterface
    {
        return now()->startOfDay()->addDays(static::DAYS_BEFORE);
    }
}
