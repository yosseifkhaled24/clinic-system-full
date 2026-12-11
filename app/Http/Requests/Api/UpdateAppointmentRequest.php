<?php

namespace App\Http\Requests\Api;

use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isAdmin = $this->user()->role === 'admin';

        // The forward-only rule (after_or_equal:today) applies ONLY when
        // the date is actually changing. An unchanged past date lets an
        // admin edit notes/status on historical appointments without
        // tripping a rule meant for new bookings.
        $appointment = $this->route('appointment');
        $dateUnchanged = $appointment instanceof Appointment
            && $this->filled('appointment_date')
            && Carbon::parse($this->input('appointment_date'))->toDateString()
                === $appointment->appointment_date->toDateString();

        $adminDateRule = $dateUnchanged
            ? 'sometimes|required|date'
            : 'sometimes|required|date|after_or_equal:today';

        return [

            // D4: only admins may change the doctor. Non-admins editing
            // their own appointment (notes) get 422 if they send
            // doctor_id at all — the controller never sees it.
            'doctor_id' => $isAdmin
                ? 'sometimes|required|exists:doctors,id'
                : 'prohibited',

            // SEC-07: only admins may change the service (the admin edit
            // form always sends the current service_id, so an unchanged
            // value still validates). Non-admins editing their own
            // appointment (notes) get 422 if they send service_id at all —
            // the controller never sees it, so a patient can never swap
            // the service (and therefore the price) behind the server's
            // back, least of all on completed or paid appointments. The
            // authoritative price is always re-read from the Service
            // record in the controller; service_price is not accepted
            // from any client.
            'service_id' => $isAdmin
                ? 'sometimes|required|exists:services,id'
                : 'prohibited',

            // D4: only admins may change the date. For admins the
            // forward-only rule still blocks booking into the past, while
            // leaving an unchanged date untouched lets admins edit
            // past-dated appointments (notes, status, backfills) freely.
            'appointment_date' => $isAdmin
                ? $adminDateRule
                : 'prohibited',

            'notes' => 'nullable|string|max:1000',

            // Status changes through the generic update are admin-only
            // (staff). Non-admins get 422 if they try; patients cancel
            // their own appointments via DELETE, which is guarded in
            // the controller.
            // Queue Skip & Recall: `skipped` is accepted ONLY to keep an
            // already-skipped row intact while an admin edits it (notes,
            // doctor, date) — the generic update may never TRANSITION a
            // row INTO skipped, because that state belongs exclusively to
            // the doctor's Skip action (with its own ownership and
            // current-turn validation).
            'status' => $isAdmin
                ? [
                    'sometimes',
                    'required',
                    'in:pending,arrived,in_progress,completed,cancelled,no_show,skipped',
                    function ($attribute, $value, $fail) {
                        $current = $this->route('appointment');

                        if ($value === 'skipped'
                            && $current instanceof Appointment
                            && $current->status !== 'skipped') {
                            $fail('The skipped status can only be set from the doctor queue Skip action.');
                        }
                    },
                ]
                : 'prohibited',

            // payment_status / payment_method / paid_at are intentionally
            // absent: payment may only be confirmed through the dedicated
            // admin PATCH /appointments/{id}/payment endpoint or the
            // signature-verified Stripe webhook. Client-sent values for
            // these keys are ignored (not updated).
        ];
    }
}