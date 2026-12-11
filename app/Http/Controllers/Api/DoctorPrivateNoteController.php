<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorAuthorIdentity;
use App\Models\DoctorPrivateNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doctor-only private clinical notes.
 *
 * Ownership is the AUTHOR IDENTITY — one row per (Doctor record, login
 * account) assignment — never the Doctor directory record alone. That is
 * what makes an explicit admin transfer possible and what stops a
 * re-linked account from inheriting historical notes implicitly: a new
 * account produces a new identity, so old notes simply stop matching.
 *
 * Every endpoint derives the identity from the authenticated user's
 * linked Doctor record. A client-supplied doctor_id / author_id /
 * appointment_id is never trusted. Another doctor's appointment or note
 * is answered with 404 (not 403), so the endpoint cannot be used to
 * probe existence.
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

        $identity = $this->ownIdentity($request);

        $notes = $identity === null
            ? collect()
            : DoctorPrivateNote::query()
                ->where('author_identity_id', $identity->id)
                ->where('appointment_id', $appointment->id)
                ->latest('id')
                ->get()
                ->map(fn (DoctorPrivateNote $note) => $this->formatNote($note));

        return response()->json(['data' => $notes->values()]);
    }

    /**
     * GET /api/doctor/private-notes
     *
     * All of the authenticated doctor's notes, including retained notes
     * whose appointment has since been deleted.
     */
    public function all(Request $request): JsonResponse
    {
        $identity = $this->ownIdentity($request);

        $notes = $identity === null
            ? collect()
            : DoctorPrivateNote::query()
                ->where('author_identity_id', $identity->id)
                ->latest('id')
                ->get()
                ->map(fn (DoctorPrivateNote $note) => $this->formatNote($note));

        return response()->json(['data' => $notes->values()]);
    }

    /**
     * POST /api/doctor/appointments/{appointment}/private-notes
     *
     * Create a note for one of the authenticated doctor's appointments.
     * Multiple notes per appointment are supported. Ownership is stamped
     * from the caller's own author identity — never from input.
     */
    public function store(Request $request, Appointment $appointment): JsonResponse
    {
        $doctor = $this->linkedDoctor($request);
        $this->ensureAppointmentBelongsToDoctor($appointment, $doctor);

        // Identity and note are created together so a note can never be
        // written without an ownership scope.
        $note = DB::transaction(function () use ($request, $doctor, $appointment) {
            $identity = DoctorAuthorIdentity::query()->firstOrCreate([
                'doctor_id' => $doctor->id,
                'user_id' => $request->user()->id,
            ]);

            $note = new DoctorPrivateNote();
            $note->author_identity_id = $identity->id;
            $note->doctor_id = $doctor->id;
            $note->doctor_name = $doctor->name;
            $note->appointment_id = $appointment->id;
            $note->appointment_date = $appointment->appointment_date?->toDateString();
            $note->appointment_queue_number = $appointment->queue_number;
            $note->content = $this->validatedContent($request);
            $note->save();

            return $note;
        });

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
     * The authenticated user's LIVE author identity: the (Doctor record,
     * account) assignment this login currently acts under. Read paths are
     * a pure lookup — they never create rows — so an account that has
     * never written a note simply sees an empty list. A relinked account
     * gets a different identity and therefore never inherits notes.
     */
    private function ownIdentity(Request $request): ?DoctorAuthorIdentity
    {
        $doctor = $this->linkedDoctor($request);

        return DoctorAuthorIdentity::query()
            ->where('doctor_id', $doctor->id)
            ->where('user_id', $request->user()->id)
            ->first();
    }

    /**
     * Fetch a note scoped to the authenticated user's identity in one
     * query. A note that exists but is owned by another identity is
     * indistinguishable from a missing note (404, no content).
     */
    private function ownNote(Request $request, int $noteId): DoctorPrivateNote
    {
        $identity = $this->ownIdentity($request);

        $note = $identity === null
            ? null
            : DoctorPrivateNote::query()
                ->where('author_identity_id', $identity->id)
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
     * Explicit doctor-facing shape. `doctor` is the ORIGINAL author
     * directory record and its immutable name snapshot — an admin
     * transfer moves ownership (author_identity_id) only, so this block
     * keeps identifying who wrote the note. Visit context comes from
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
