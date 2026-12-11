<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/bookings?status=CONFIRMED&journey_id=1&per_page=20&cursor=...
 *
 * "My bookings" uses cursor pagination: the list only grows and is read newest
 * first, so a cursor (the last id seen) stays fast at any depth and never skips
 * or repeats a row when a new booking lands between two requests.
 * The cursor itself is read by Laravel's cursorPaginate(), not validated here.
 */
class ListBookingsRequest extends FormRequest
{
    public const STATUSES = ['CONFIRMED', 'CANCELLED'];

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
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'journey_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'The status must be one of: '.implode(', ', self::STATUSES).'.',
        ];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', self::DEFAULT_PER_PAGE);
    }
}
