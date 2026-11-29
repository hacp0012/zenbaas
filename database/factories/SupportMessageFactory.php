<?php

namespace Database\Factories;

use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportMessage>
 */
class SupportMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'app_id' => null,
            'category' => SupportMessage::CATEGORY_SUPPORT,
            'priority' => SupportMessage::PRIORITY_NORMAL,
            'status' => SupportMessage::STATUS_OPEN,
            'subject' => fake()->sentence(6),
            'body' => fake()->paragraphs(2, true),
            'sent_via_email' => false,
            'email_recipient' => null,
            'admin_read_at' => null,
            'client_read_at' => now(),
        ];
    }
}
