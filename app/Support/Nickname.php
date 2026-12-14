<?php

namespace App\Support;

use App\Models\User;

/**
 * Friendly anonymous usernames such as "CalmDiya482": a feeling, a MannMitra word, a number.
 * Nothing about the person goes into them. Edit the lists to change what is generated.
 */
class Nickname
{
    public const FEELINGS = [
        'Calm', 'Kind', 'Brave', 'Gentle', 'Hopeful', 'Bright', 'Peaceful', 'Warm',
        'Joyful', 'Mindful', 'Strong', 'Serene', 'Caring', 'Cheerful', 'Patient', 'Free',
    ];

    public const WORDS = [
        'Mitra', 'Saathi', 'Mann', 'Diya', 'Kamal', 'Kiran', 'Tara', 'Sagar',
        'Pankh', 'Ujala', 'Sukoon', 'Umang', 'Aasha', 'Neer', 'Dhoop', 'Chandni',
    ];

    public static function generate(): string
    {
        do {
            $name = self::FEELINGS[array_rand(self::FEELINGS)]
                . self::WORDS[array_rand(self::WORDS)]
                . random_int(100, 999);
        } while (User::where('name', $name)->exists());

        return $name;
    }
}
