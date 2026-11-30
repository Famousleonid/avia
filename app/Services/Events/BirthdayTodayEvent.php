<?php

namespace App\Services\Events;

use App\Models\User;

class BirthdayTodayEvent extends BirthdayEvent
{
    public function key(): string
    {
        return 'user.birthday_today';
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
            'event' => 'birthday_today',
            'severity' => 'success',
            'title' => 'Birthday today',
            'text' => "Today is {$subject->name}'s birthday.",
            'ui' => [
                'birthday' => [
                    'user' => ['id' => $subject->id, 'name' => $subject->name],
                    'age' => $this->age($subject),
                ],
            ],
            'payload' => [],
            'url' => null,
        ];
    }
}
