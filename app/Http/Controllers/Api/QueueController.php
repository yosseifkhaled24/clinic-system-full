<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class QueueController extends Controller
{
    public function today($doctorId): JsonResponse
    {
        // Existing contract, unchanged: {current, waiting, finished}.
        return response()->json(
            $this->bucketQueue($this->todayAppointments((int) $doctorId))
        );
    }

    /**
     * All-doctors queue overview for the admin control center.
     *
     * Returns one entry per doctor (ordered by name), each carrying the
     * EXACT per-queue structure the existing single-doctor endpoint
     * returns ({current, waiting, finished} over raw appointment rows),
     * wrapped with the doctor's identity:
     *
     *   [
     *     { "doctor": {id, name, specialty}, "current": ..., "waiting": [...], "finished": [...] },
     *     ...
     *   ]
     *
     * Doctors with no appointments today are included with empty buckets
     * so the frontend can render an empty state per doctor.
     *
     * Efficiency: exactly TWO queries — one for the doctors, one for
     * every today appointment grouped in memory by doctor_id. No N+1.
     */
    public function all(): JsonResponse
    {
        $doctors = Doctor::query()
            ->orderBy('name')
            ->get(['id', 'name', 'specialty']);

        $byDoctor = Appointment::with('patient')
            ->whereDate('appointment_date', Carbon::today())
            ->whereIn('doctor_id', $doctors->pluck('id'))
            ->orderBy('queue_number')
            ->get()
            ->groupBy('doctor_id');

        $queues = $doctors->map(function (Doctor $doctor) use ($byDoctor) {
            $buckets = $this->bucketQueue(
                $byDoctor->get($doctor->id, new EloquentCollection)
            );

            return [
                'doctor' => [
                    'id' => $doctor->id,
                    'name' => $doctor->name,
                    'specialty' => $doctor->specialty,
                ],

                'current' => $buckets['current'],
                'waiting' => $buckets['waiting'],
                'finished' => $buckets['finished'],
            ];
        });

        return response()->json($queues->values());
    }

    /**
     * GET /api/doctor/queue — the LINKED doctor's own queue for today.
     *
     * Same bucketing as the admin endpoints above (queue-number order,
     * raw appointment rows), plus a fourth `skipped` bucket: the
     * reversible Skip state from Queue Skip & Recall. The two admin
     * endpoints keep their frozen {current, waiting, finished} contract
     * untouched — `skipped` exists only on this doctor-scoped read.
     *
     * Ownership: the `doctor` middleware guarantees a linked Doctor
     * record, and the query is scoped to it, so a doctor can only ever
     * see their own queue. Skipped rows never appear in current/waiting/
     * finished, exactly as no_show rows never reappear as eligible.
     */
    public function mine(Request $request): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);

        $appointments = $this->todayAppointments($doctor->id);

        $buckets = $this->bucketQueue($appointments);

        $buckets['skipped'] = $appointments
            ->where('status', 'skipped')
            ->map(fn (Appointment $appointment) => $this->formatRow($appointment))
            ->values();

        return response()->json($buckets);
    }

    /**
     * POST /api/doctor/queue/{appointment}/skip — the doctor's
     * REVERSIBLE skip of the currently called patient.
     *
     * Guarantees:
     *  - only the CURRENT patient (in_progress) of TODAY's queue can be
     *    skipped — anything else is 422 with an explicit message;
     *  - the row is locked (SELECT ... FOR UPDATE on MySQL; a serialized
     *    write on SQLite) inside a transaction and the state is re-checked
     *    under the lock, so a double click or a concurrent request can
     *    never skip twice — the loser gets 422;
     *  - ONLY `status` and `skipped_at` change: the queue record, queue
     *    number, appointment, patient and payment state are all preserved
     *    (nothing is deleted, nothing is completed or marked no_show);
     *  - an appointment outside the linked doctor's queue answers 404 so
     *    the endpoint never reveals whether it exists.
     */
    public function skip(Request $request, $appointment): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);
        $appointmentId = (int) $appointment;

        $result = DB::transaction(function () use ($doctor, $appointmentId) {
            $locked = Appointment::with('patient')
                ->whereKey($appointmentId)
                ->where('doctor_id', $doctor->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return ['error' => [404, 'Appointment not found.']];
            }

            if (! $locked->appointment_date->isToday()) {
                return ['error' => [422, 'Only today\'s queue can be skipped.']];
            }

            if ($locked->status === 'skipped') {
                return ['error' => [422, 'This patient is already skipped.']];
            }

            if ($locked->status !== 'in_progress') {
                return ['error' => [422, 'Only the currently called patient can be skipped.']];
            }

            $locked->update([
                'status' => 'skipped',
                'skipped_at' => now(),
            ]);

            return ['appointment' => $locked];
        });

        if (isset($result['error'])) {
            [$status, $message] = $result['error'];

            return response()->json(['message' => $message], $status);
        }

        return response()->json([
            'message' => 'Patient skipped. They left the current turn and can be recalled later.',
            'data' => $this->formatRow($result['appointment']),
        ]);
    }

    /**
     * POST /api/doctor/queue/{appointment}/recall — put a SKIPPED
     * patient back into the active queue.
     *
     * Guarantees:
     *  - only a currently-skipped row of TODAY's queue and of the linked
     *    doctor's queue can be recalled (otherwise 404/422);
     *  - the SAME row is restored — no insert, so the queue record, the
     *    original queue number and the appointment relationship are
     *    preserved and a duplicate queue entry is impossible (a repeated
     *    recall finds status != skipped and is rejected with 422);
     *  - recall restores to `arrived` (the patient is present and
     *    checked in), which is an EXISTING waiting state: the patient
     *    rejoins the waiting bucket at their original queue-number
     *    position, ordered by the same rule as everyone else;
     *  - the current turn is never touched: recall never writes
     *    in_progress, so another patient's active consultation can not be
     *    silently overwritten;
     *  - `skipped_at` is cleared so the timestamp reflects only the
     *    current skip cycle.
     */
    public function recall(Request $request, $appointment): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);
        $appointmentId = (int) $appointment;

        $result = DB::transaction(function () use ($doctor, $appointmentId) {
            $locked = Appointment::with('patient')
                ->whereKey($appointmentId)
                ->where('doctor_id', $doctor->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return ['error' => [404, 'Appointment not found.']];
            }

            if (! $locked->appointment_date->isToday()) {
                return ['error' => [422, 'Only today\'s queue can be recalled.']];
            }

            if ($locked->status !== 'skipped') {
                return ['error' => [422, 'Only a skipped patient can be recalled.']];
            }

            $locked->update([
                'status' => 'arrived',
                'skipped_at' => null,
            ]);

            return ['appointment' => $locked];
        });

        if (isset($result['error'])) {
            [$status, $message] = $result['error'];

            return response()->json(['message' => $message], $status);
        }

        return response()->json([
            'message' => 'Patient recalled. They are back in the waiting queue at their original position.',
            'data' => $this->formatRow($result['appointment']),
        ]);
    }

    /**
     * Shared bucketing for both admin endpoints. The queue returns raw
     * models; serialize appointment_date as a plain YYYY-MM-DD string
     * while keeping every other attribute and the loaded patient
     * relation exactly as the model would emit them.
     *
     * Only in_progress becomes `current` (at most one per doctor/day —
     * enforced by the appointment write paths), pending/arrived stay in
     * `waiting` in queue-number order, and completed/cancelled/no_show
     * land in `finished` — skipped (no_show) patients never reappear as
     * eligible waiting patients. The reversible `skipped` state is
     * deliberately in NEITHER list: it is exposed only by mine() above.
     */
    private function bucketQueue(Collection $appointments): array
    {
        return [
            'current' => ($current = $appointments->firstWhere('status', 'in_progress'))
                ? $this->formatRow($current)
                : null,

            'waiting' => $appointments->whereIn('status', [
                'pending',
                'arrived'
            ])->map(fn (Appointment $appointment) => $this->formatRow($appointment))->values(),

            'finished' => $appointments->whereIn('status', [
                'completed',
                'cancelled',
                'no_show'
            ])->map(fn (Appointment $appointment) => $this->formatRow($appointment))->values(),
        ];
    }

    /**
     * One queue row: the raw appointment attributes (the queue endpoints
     * return the appointment row itself) with appointment_date as a
     * plain YYYY-MM-DD string.
     */
    private function formatRow(Appointment $appointment): array
    {
        return array_merge(
            $appointment->toArray(),
            ['appointment_date' => $appointment->appointment_date?->toDateString()]
        );
    }

    /**
     * One doctor's appointments for today in queue-number order — the
     * shared read behind today() and mine().
     */
    private function todayAppointments(int $doctorId): Collection
    {
        return Appointment::with('patient')
            ->where('doctor_id', $doctorId)
            ->whereDate('appointment_date', Carbon::today())
            ->orderBy('queue_number')
            ->get();
    }

    /**
     * The authenticated user's own directory record. The `doctor`
     * middleware already guarantees this, but the controller re-reads it
     * so queue ownership is never inferred from request input.
     */
    private function linkedDoctor(Request $request): Doctor
    {
        $doctor = $request->user()?->doctor()->first();

        if ($doctor === null) {
            abort(403);
        }

        return $doctor;
    }
}
