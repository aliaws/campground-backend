<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Staff edit of a reservation (BookingService::updateReservation()). Every field is optional. */
class UpdateBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $customerId = $this->route('booking')?->customer_id;

        return [
            'campsite_id' => ['sometimes', 'string', 'max:255'],
            'check_in_date' => ['sometimes', 'date_format:Y-m-d'],
            'check_out_date' => ['sometimes', 'date_format:Y-m-d'],
            'guests' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'total_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'customer' => ['sometimes', 'array'],
            'customer.name' => ['sometimes', 'string', 'max:255'],
            'customer.email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('engage_customers', 'email')->ignore($customerId)],
            'customer.phone' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
