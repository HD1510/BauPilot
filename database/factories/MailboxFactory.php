<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Mailbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Mailbox>
 */
class MailboxFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'provider' => 'microsoft',
            'address' => 'office@example.at',
            'ai_sorting' => true,
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'token_expires_at' => now()->addHour(),
        ];
    }
}
