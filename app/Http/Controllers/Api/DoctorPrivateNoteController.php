<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorPrivateNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Doctor-only private clinical notes.
 *
 * Every endpoint derives the author from the authenticated user's linked
 * Doctor record. A client-supplied doctor_id / author_id / appointment_id
 * is never trusted. Another doctor's appointment or note is answered with
 * 404 (not 403), so the endpoint cannot be used to probe existence.
 *
 * This controller is the ONLY read path for doctor_private_notes. The
 * Appointment / Patient / Queue / Export formatters never load the
 * relation, so note content cannot leak through existing responses.
 */
class DoctorPrivateNoteController extends Controller
{
    /**
     * Sensible non-empty ceiling for one note. Existing appointment notes
     * are unbounded TEXT, but these are free-text clinical notes edited
     * through a single form, so a bounded payload is safer.
     */
    private const MAX_CONTENT_LENGTH = 5000;

    /**
     * GET /api/doctor/appointments/{appointment}/private-notes
     *
     * List the authenticated doctor's notes for one of THEIR appointments.
     */
    public function index(Request $request, Appointment $appointment): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);
        $this->ensureAppointmentBelongsToDoctor($appointment, $doctor);

        $notes = DoctorPrivateNote::query()
            ->where('doctor_id', $doctor->id)
            ->where('appointment_id', $appointment->id)
            ->latest('id')
            ->get()
            ->map(fn (DoctorPrivateNote $note) => $this->formatNote($note))
            ->values();

        return response()->json(['data' => $notes]);
    }

    /**
     * GET /api/doctor/private-notes
     *
     * All of the authenticated doctor's notes, including retained notes
     * whose appointment has since been deleted.
     */
    public function all(Request $request): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);

        $notes = DoctorPrivateNote::query()
            ->where('doctor_id', $doctor->id)
            ->latest('id')
            ->get()
            ->map(fn (DoctorPrivateNote $note) => $this->formatNote($note))
            ->values();

        return response()->json(['data' => $notes]);
    }

    /**
     * POST /api/doctor/appointments/{appointment}/private-notes
     *
     * Create a note for one of the authenticated doctor's appointments.
     * Multiple notes per appointment are supported.
     */
    public function store(Request $request, Appointment $appointment): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);
        $this->ensureAppointmentBelongsToDoctor($appointment, $doctor);

        $note = new DoctorPrivateNote();
        $note->doctor_id = $doctor->id;
        $note->doctor_name = $doctor->name;
        $note->appointment_id = $appointment->id;
        $note->appointment_date = $appointment->appointment_date?->toDateString();
        $note->appointment_queue_number = $appointment->queue_number;
        $note->content = $this->validatedContent($request);
        $note->save();

        return response()->json(['data' => $this->formatNote($note)], 201);
    }

    /**
     * GET /api/doctor/private-notes/{privateNote}
     *
     * Also the way a retained note stays readable after its appointment
     * was deleted. Notes belonging to another doctor answer 404.
     */
    public function show(Request $request, int $privateNote): JsonResponse
    {
        $note = $this->ownNote($request, $privateNote);

        return response()->json(['data' => $this->formatNote($note)]);
    }

    /**
     * PATCH/PUT /api/doctor/private-notes/{privateNote}
     */
    public function update(Request $request, int $privateNote): JsonResponse
    {
        $note = $this->ownNote($request, $privateNote);

        $note->content = $this->validatedContent($request);
        $note->save();

        return response()->json(['data' => $this->formatNote($note)]);
    }

    /**
     * DELETE /api/doctor/private-notes/{privateNote}
     */
    public function destroy(Request $request, int $privateNote): JsonResponse
    {
        $this->ownNote($request, $privateNote)->delete();

        return response()->json(null, 204);
    }

    /**
     * The authenticated doctor's own directory record. The `doctor`
     * middleware already guarantees this, but the controller re-reads it
     * so the identity is never inferred from request input.
     */
    private function linkedDoctor(Request $request): Doctor
    {
        $doctor = $request->user()?->doctor()->first();

        if ($doctor === null) {
            abort(403);
        }

        return $doctor;
    }

    /**
     * IDOR guard for appointment-scoped routes. Cross-doctor access is a
     * 404 so the endpoint never reveals whether the appointment exists.
     */
    private function ensureAppointmentBelongsToDoctor(Appointment $appointment, Doctor $doctor): void
    {
        if ((int) $appointment->doctor_id !== (int) $doctor->id) {
            abort(404);
        }
    }

    /**
     * Fetch a note scoped to the authenticated doctor in one query. A note
     * that exists but belongs to another doctor is indistinguishable from
     * a missing note (404, no content).
     */
    private function ownNote(Request $request, int $noteId): DoctorPrivateNote
    {
        $doctor = $this->linkedDoctor($request);

        $note = DoctorPrivateNote::query()
            ->where('doctor_id', $doctor->id)
            ->whereKey($noteId)
            ->first();

        if ($note === null) {
            abort(404);
        }

        return $note;
    }

    /**
     * Validate and normalize note content. Whitespace-only content is
     * rejected with the standard 422 validation envelope.
     */
    private function validatedContent(Request $request): string
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:' . self::MAX_CONTENT_LENGTH],
        ]);

        $content = trim($validated['content']);

        if ($content === '') {
            throw ValidationException::withMessages([
                'content' => ['The content field must not be empty.'],
            ]);
        }

        return $content;
    }

    /**
     * Explicit doctor-facing shape. Author and visit context come from
     * server-held snapshots, never from the request.
     */
    private function formatNote(DoctorPrivateNote $note): array
    {
        return [
            'id' => $note->id,
            'appointment_id' => $note->appointment_id,
            'appointment_date' => $note->appointment_date?->toDateString(),
            'appointment_queue_number' => $note->appointment_queue_number,
            'doctor' => [
                'id' => $note->doctor_id,
                'name' => $note->doctor_name,
            ],
            'content' => $note->content,
            'created_at' => $note->created_at?->toDateTimeString(),
            'updated_at' => $note->updated_at?->toDateTimeString(),
        ];
    }
}
