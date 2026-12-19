<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ClassCode;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\Carbon;
use DB;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class ClassCodeController extends Controller
{
    /**
     * @param ClassCode $class
     * @param bool $populate
     * @return array
     */
    private function transformClassCode($class, $populate = false)
    {
        $instructors = $class->instructors;
        $students = $class->students;

        $res = [
            'id' => (string) $class->id,
            'code' => $class->code,
            'courseCode' => $class->course_code,
            'courseName' => $class->course_name,
            'section' => $class->section,
            'academicYear' => $class->academic_year,
            'semester' => $class->semester,
            'maxEnrollment' => (int) $class->max_enrollment,
            'studentCount' => $students->count(),
            'instructorCount' => $instructors->count(),
            'isActive' => (bool) $class->is_active,
            'isArchived' => (bool) $class->is_archived,
            'createdAt' => $class->created_at->toIso8601String(),
            'updatedAt' => $class->updated_at->toIso8601String(),
        ];

        if ($populate) {
            $res['instructors'] = $instructors->map(fn($u) => [
                'id' => (string) $u->id,
                'firstName' => $u->first_name,
                'lastName' => $u->last_name,
                'email' => $u->email,
                'profilePhotoUrl' => $u->profile_photo_url
            ]);

            $res['students'] = $students->map(fn($u) => [
                'id' => (string) $u->id,
                'firstName' => $u->first_name,
                'lastName' => $u->last_name,
                'email' => $u->email,
                'yearLevel' => $u->year_level,
                'block' => $u->block,
                'profilePhotoUrl' => $u->profile_photo_url
            ]);
        } else {
            $res['instructorIds'] = $instructors->pluck('id')->map(fn($id) => (string) $id)->toArray();
            $res['studentIds'] = $students->pluck('id')->map(fn($id) => (string) $id)->toArray();
        }

        return $res;
    }

    public function getAll(Request $request)
    {
        $query = ClassCode::query();

        if ($request->filled('archived')) {
            $query->where('is_archived', $request->boolean('archived'));
        }

        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }

        if ($request->filled('academicYear')) {
            $query->where('academic_year', $request->academicYear);
        }

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(code) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(course_code) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(course_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(section) LIKE ?', [$like]);
            });
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 50));
        $page = $request->integer('page', 1);
        $totalPages = max(1, ceil($total / $limit));

        $classes = $query->orderBy('created_at', 'desc')
                         ->skip(($page - 1) * $limit)
                         ->take($limit)
                         ->get();

        return response()->json([
            'classCodes' => $classes->map(fn(ClassCode $c) => $this->transformClassCode($c)),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $totalPages
            ]
        ]);
    }

    /**
     * GET /api/class-codes/my-classes
     *
     * Return only the class codes relevant to the authenticated user:
     *   - Students  → classes they are enrolled in
     *   - Instructors → classes they are assigned to teach
     *   - Superadmin / Custodian → all active, non-archived classes
     */
    public function getMyClasses(Request $request)
    {
        $user = auth()->user();

        if ($user->role === 'student') {
            $query = ClassCode::whereHas('students', function ($q) use ($user) {
                $q->where('users.id', $user->id);
            });
        } elseif ($user->role === 'instructor') {
            $query = ClassCode::whereHas('instructors', function ($q) use ($user) {
                $q->where('users.id', $user->id);
            });
        } else {
            $query = ClassCode::where('is_active', true)->where('is_archived', false);
        }

        // Students never get their classmates' details (names, emails, ids).
        $isStudent = $user->role === 'student';
        $populate = !$isStudent && $request->boolean('populate', false);

        $classes = $query
            ->orderBy('academic_year', 'desc')
            ->orderBy('semester')
            ->orderBy('course_code')
            ->get();

        return response()->json([
            'classCodes' => $classes->map(function (ClassCode $c) use ($populate, $isStudent, $user) {
                $res = $this->transformClassCode($c, $populate);
                if ($isStudent) {
                    $res['studentIds'] = [(string) $user->id];
                }
                return $res;
            })
        ]);
    }

    public function getById(Request $request, $id)
    {
        $class = ClassCode::find($id);
        if (!$class) {
            return response()->json(['error' => 'Class code not found'], 404);
        }

        $populate = $request->boolean('populate', false);

        // The roster (names, emails) is for the superadmin and admin, and for
        // an instructor only on the classes they teach.
        if ($populate) {
            $user = auth()->user();
            $allowed = in_array($user->role, ['superadmin', 'admin'], true)
                || ($user->role === 'instructor' && DB::table('class_code_instructor')
                    ->where('class_code_id', $class->id)->where('user_id', $user->id)->exists());
            if (!$allowed) {
                return response()->json(['error' => 'Forbidden'], 403);
            }
        }

        return response()->json([
            'classCode' => $this->transformClassCode($class, $populate)
        ]);
    }

    /** GET /api/courses: the laboratory courses classes can be opened for. */
    public function getCourses()
    {
        $courses = \App\Models\Course::where('is_active', true)->orderBy('year_level')->orderBy('code')->get();

        return response()->json([
            'courses' => $courses->map(fn($course) => [
                'id' => (string) $course->id,
                'code' => $course->code,
                'title' => $course->title,
                'program' => $course->program,
                'yearLevel' => (int) $course->year_level,
                'semester' => $course->semester,
                'labUnits' => (int) $course->lab_units,
            ]),
        ]);
    }

    public function create(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'courseCode' => 'required|string|max:100',
            'courseName' => 'required|string|max:255',
            'section' => 'required|string|max:50',
            'academicYear' => 'required|string|max:50',
            'semester' => 'required|in:First,Second,Summer',
            'maxEnrollment' => 'required|integer|min:1',
            'instructorIds' => 'nullable|array',
            'instructorIds.*' => ['integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('role', 'instructor')]
        ], [
            'instructorIds.*.exists' => 'Only instructor accounts can teach a class.',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        // One class per course, section, school year and semester (the import
        // treats that combination as the same class).
        $duplicate = ClassCode::where('course_code', $request->courseCode)
            ->where('section', $request->section)
            ->where('academic_year', $request->academicYear)
            ->where('semester', $request->semester)
            ->exists();
        if ($duplicate) {
            return response()->json(['error' => 'This class already exists for that section, school year and semester.', 'code' => 'DUPLICATE_CLASS'], 409);
        }

        // Generate unique class code
        $code = strtoupper(Str::random(6));
        while (ClassCode::where('code', $code)->exists()) {
            $code = strtoupper(Str::random(6));
        }

        $class = ClassCode::create([
            'code' => $code,
            'course_code' => $request->courseCode,
            'course_name' => $request->courseName,
            'section' => $request->section,
            'academic_year' => $request->academicYear,
            'semester' => $request->semester,
            'max_enrollment' => $request->maxEnrollment,
            'is_active' => true,
            'is_archived' => false
        ]);

        if ($request->filled('instructorIds')) {
            $class->instructors()->sync($request->instructorIds);
        }

        return response()->json([
            'classCode' => $this->transformClassCode($class)
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $class = ClassCode::find($id);
        if (!$class) {
            return response()->json(['error' => 'Class code not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'courseName' => 'sometimes|required|string|max:255',
            'maxEnrollment' => 'sometimes|required|integer|min:1',
            'isActive' => 'sometimes|boolean',
            'isArchived' => 'sometimes|boolean',
            'instructorIds' => 'nullable|array',
            'instructorIds.*' => ['integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('role', 'instructor')],
            'semester' => 'sometimes|required|in:First,Second,Summer',
            'academicYear' => 'sometimes|required|string|max:50'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $updateData = [];
        if ($request->has('courseName')) $updateData['course_name'] = $request->courseName;
        if ($request->has('maxEnrollment')) $updateData['max_enrollment'] = $request->maxEnrollment;
        if ($request->has('isActive')) $updateData['is_active'] = $request->isActive;
        if ($request->has('isArchived')) $updateData['is_archived'] = $request->isArchived;
        if ($request->has('semester')) $updateData['semester'] = $request->semester;
        if ($request->has('academicYear')) $updateData['academic_year'] = $request->academicYear;

        $class->update($updateData);

        if ($request->has('instructorIds')) {
            $class->instructors()->sync($request->instructorIds);
        }

        return response()->json([
            'classCode' => $this->transformClassCode($class)
        ]);
    }

    public function delete($id)
    {
        $class = ClassCode::find($id);
        if (!$class) {
            return response()->json(['error' => 'Class code not found'], 404);
        }

        // Deleting a class would also erase its requests (borrowed ones
        // included), so a class with requests is archived instead.
        if (\App\Models\BorrowRequest::where('class_code_id', $class->id)->exists()) {
            return response()->json([
                'error' => 'This class has requests that would be erased. Archive the class instead.',
                'code' => 'HAS_REQUESTS',
            ], 409);
        }

        $class->delete();

        return response()->json([
            'success' => true,
            'message' => 'Class code deleted successfully'
        ]);
    }

    public function enrollStudents(Request $request, $id)
    {
        $class = ClassCode::find($id);
        if (!$class) {
            return response()->json(['error' => 'Class code not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'studentIds' => 'required|array',
            'studentIds.*' => [\Illuminate\Validation\Rule::exists('users', 'id')->where('role', 'student')]
        ], [
            'studentIds.*.exists' => 'Only student accounts can be enrolled.',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first() ?: 'Validation failed', 'details' => $validator->errors()], 400);
        }

        // The class maximum holds for new students.
        $current = $class->students()->pluck('users.id')->map(fn ($v) => (string) $v)->all();
        $adding = collect($request->studentIds)->map(fn ($v) => (string) $v)->unique()->diff($current)->count();
        if ($adding > 0 && $class->max_enrollment && count($current) + $adding > (int) $class->max_enrollment) {
            return response()->json([
                'error' => 'This class is full (' . (int) $class->max_enrollment . ' students). Raise the maximum to enroll more.',
                'code' => 'CLASS_FULL',
            ], 409);
        }

        // Attach unique student IDs
        $class->students()->syncWithoutDetaching($request->studentIds);

        return response()->json([
            'studentCount' => $class->students()->count()
        ]);
    }

    public function unenrollStudents(Request $request, $id)
    {
        $class = ClassCode::find($id);
        if (!$class) {
            return response()->json(['error' => 'Class code not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'studentIds' => 'required|array',
            'studentIds.*' => 'exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $class->students()->detach($request->studentIds);

        return response()->json([
            'studentCount' => $class->students()->count()
        ]);
    }

    public function getStats()
    {
        $totalClasses = ClassCode::count();
        $activeClasses = ClassCode::where('is_active', true)->where('is_archived', false)->count();
        $archivedClasses = ClassCode::where('is_archived', true)->count();
        $totalStudents = DB::table('class_code_student')->distinct('user_id')->count();
        $totalInstructors = DB::table('class_code_instructor')->distinct('user_id')->count();
        
        $avgClassSize = 0;
        if ($totalClasses > 0) {
            $enrollmentsCount = DB::table('class_code_student')->count();
            $avgClassSize = round($enrollmentsCount / $totalClasses, 1);
        }

        return response()->json([
            'stats' => [
                'totalClasses' => $totalClasses,
                'activeClasses' => $activeClasses,
                'archivedClasses' => $archivedClasses,
                'totalStudents' => $totalStudents,
                'avgClassSize' => $avgClassSize,
                'totalInstructors' => $totalInstructors
            ]
        ]);
    }

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'class_code_change' => [ChangeSignatures::class, 'classCodes'],
        ], auth()->user());
    }
}
