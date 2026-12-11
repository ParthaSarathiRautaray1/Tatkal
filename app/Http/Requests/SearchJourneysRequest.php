<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/journeys?date=2026-12-08&train_no=12001&q=express&per_page=20&page=2
 *
 * Journeys use page pagination: one date is a small, fixed list (one row per
 * train), so jumping to page N and showing a total is worth the COUNT(*).
 */
class SearchJourneysRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 50;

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
            'train_no' => ['sometimes', 'digits:5'],
            'q' => ['sometimes', 'string', 'max:80'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.date_format' => 'The date must look like 2026-12-08 (YYYY-MM-DD).',
            'train_no.digits' => 'The train number must be 5 digits, like 12001.',
        ];
    }

    /**
     * The date to search, tomorrow when none was given (Tatkal opens one day before travel).
     */
    public function journeyDate(): string
    {
        return $this->validated('date', now()->addDay()->toDateString());
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', self::DEFAULT_PER_PAGE);
    }
}
