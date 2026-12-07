<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/journeys?date=2026-12-08
 */
class SearchJourneysRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.date_format' => 'The date must look like 2026-12-08 (YYYY-MM-DD).',
        ];
    }

    /**
     * The date to search, tomorrow when none was given (Tatkal opens one day before travel).
     */
    public function journeyDate(): string
    {
        return $this->validated('date', now()->addDay()->toDateString());
    }
}
