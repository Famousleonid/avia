<?php

namespace App\Services\Events;

use App\Models\User;

class BirthdayInTwoDaysEvent extends BirthdayEvent
{
    protected const DAYS_BEFORE = 2;

    public function key(): string
    {
        return 'user.birthday_2days';
    }

    public function message($subject): array
    {
        if (! $subject instanceof User) {
            return [];
        }

        return [
            'fromUserId' => 0,
            'fromName' => 'System',
            'type' => 'birthday',
            'event' => 'birthday_2days',
            'severity' => 'info',
            'title' => 'Birthday in 2 days',
            'text' => "{$subject->name} has a birthday in 2 days.",
            'ui' => [
                'birthday' => [
                    'user' => ['id' => $subject->id, 'name' => $subject->name],
                    'age' => $this->age($subject),
                    'days_until' => 2,
                ],
            ],
            'payload' => [],
            'url' => null,
        ];
    }
}
