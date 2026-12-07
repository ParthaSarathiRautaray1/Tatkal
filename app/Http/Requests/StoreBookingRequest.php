<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/bookings
 *
 * Laravel runs these rules before BookingController@store is called.
 * If any rule fails the controller never runs and the client gets a 422.
 */
class StoreBookingRequest extends FormRequest
{
    /**
     * Tatkal allows at most 4 passengers on one PNR.
     */
    public const MAX_PASSENGERS = 4;

    /**
     * Berth types a passenger may ask for (same codes the seats table uses).
     */
    public const BERTH_TYPES = ['LB', 'MB', 'UB', 'SL', 'SU'];

    /**
     * // Check whether the user is authorized
     * Anyone logged in may try to book (auth:sanctum already checked the login).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * // Modify input before validation
     * Accept "lb" as well as "LB" for the berth preference.
     */
    protected function prepareForValidation(): void
    {
        $passengers = $this->input('passengers');

        if (! is_array($passengers)) {
            return;
        }

        foreach ($passengers as $index => $passenger) {
            if (is_array($passenger) && is_string($passenger['berth_preference'] ?? null)) {
                $passengers[$index]['berth_preference'] = strtoupper($passenger['berth_preference']);
            }
        }

        $this->merge(['passengers' => $passengers]);
    }

    /**
     * // Define validation rules
     * @return array<string, ValidationRule|array<mixed>|string>
     * // if validation failed retured 422
     */
    public function rules(): array
    {
        return [
            'journey_id' => ['required', 'integer', 'exists:journeys,id'],
            'passengers' => ['required', 'array', 'min:1', 'max:'.self::MAX_PASSENGERS],
            'passengers.*.name' => ['required', 'string', 'max:60'],
            // Children under 5 travel without a ticket, so they are not booked.
            'passengers.*.age' => ['required', 'integer', 'between:5,120'],
            // Optional. Validated now; seat allocation does not use it yet.
            'passengers.*.berth_preference' => ['nullable', 'string', Rule::in(self::BERTH_TYPES)],
        ];
    }

    /**
     * // 	Customize validation error messages
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'journey_id.exists' => 'There is no journey with this id.',
            'passengers.max' => 'A Tatkal ticket can have at most '.self::MAX_PASSENGERS.' passengers.',
            'passengers.*.age.between' => 'Passenger #:position must be between 5 and 120 years old. Children under 5 travel without a ticket.',
            'passengers.*.berth_preference.in' => 'Passenger #:position berth preference must be one of: '.implode(', ', self::BERTH_TYPES).'.',
        ];
    }

    /**
     *
     * // Customize field names in errors
     * Names used in the default messages, e.g. "The passenger #2 name field is required."
     *
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'journey_id' => 'journey',
            'passengers.*.name' => 'passenger #:position name',
            'passengers.*.age' => 'passenger #:position age',
            'passengers.*.berth_preference' => 'passenger #:position berth preference',
        ];
    }
}
