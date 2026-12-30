<?php

namespace Database\Factories;

use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\MailRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailRule>
 */
class MailRuleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'kind' => MailRule::KIND_KEYWORD,
            'pattern' => fake()->unique()->word().fake()->unique()->numerify('##'),
            'category' => MailCategory::Other,
        ];
    }
}
