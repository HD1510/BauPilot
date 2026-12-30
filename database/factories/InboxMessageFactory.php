<?php

namespace Database\Factories;

use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\InboxMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboxMessage>
 */
class InboxMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'message_key' => sha1(fake()->unique()->uuid()),
            'from_name' => fake()->name(),
            'from_email' => fake()->safeEmail(),
            'subject' => fake()->sentence(4),
            'preview' => fake()->sentence(12),
            'summary' => fake()->sentence(8),
            'category' => MailCategory::Other,
            'sorted_by' => InboxMessage::SORTED_BY_AI,
            'received_at' => now()->subHours(2),
        ];
    }
}
