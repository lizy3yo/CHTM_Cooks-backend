<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\StorageService;
use Carbon\Carbon;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class UserController extends Controller
{
    /**
     * @param User $u
     * @return array
     */
    private function transformUser($u)
    {
        return [
            'id' => (string) $u->id,
            'email' => $u->email,
            'role' => $u->role,
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'profilePhotoUrl' => $u->profile_photo_url,
            'isActive' => (bool) $u->is_active,
            'emailVerified' => (bool) $u->email_verified,
            'createdAt' => $u->created_at->toIso8601String(),
            'lastLogin' => $u->last_login ? $u->last_login->toIso8601String() : null,
            'yearLevel' => $u->year_level,
            'block' => $u->block,
            'studentNumber' => $u->student_number,
            'middleName' => $u->middle_name,
            'nameSuffix' => $u->name_suffix,
            'program' => $u->program,
            'enrollmentStatus' => $u->enrollment_status,
            'mustChangePassword' => (bool) $u->must_change_password,
        ];
    }

    // ==========================================
    // USER MANAGEMENT CRUD (SUPERADMIN)
    // ==========================================

    public function getAll(Request $request)
    {
        $query = User::query();

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(email) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(student_number) LIKE ?', [$like]);
            });
        }

        $total = $query->count();
        $limit = $request->integer('limit', 50);
        $page = $request->integer('page', 1);
        $totalPages = max(1, ceil($total / $limit));

        $users = $query->orderBy('first_name')
                       ->skip(($page - 1) * $limit)
                       ->take($limit)
                       ->get();

        return response()->json([
            'users' => $users->map(fn(User $u) => $this->transformUser($u)),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $totalPages
            ],
            // Everyone, by role (not just this page), for the dashboard.
            'roleCounts' => User::query()->selectRaw('role, COUNT(*) as n')->groupBy('role')->pluck('n', 'role')->map(fn ($n) => (int) $n),
        ]);
    }

    public function getById($id)
    {
        $u = User::find($id);
        if (!$u) {
            return response()->json(['error' => 'User not found'], 404);
        }
        return response()->json([
            'user' => $this->transformUser($u)
        ]);
    }

    public function create(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|in:student,custodian,instructor,superadmin,admin',
            'firstName' => 'required|string|max:100',
            'lastName' => 'required|string|max:100',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = User::create([
            'email' => strtolower(trim($request->email)),
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'first_name' => $request->firstName,
            'last_name' => $request->lastName,
            'is_active' => true,
            'email_verified' => true, // Admin-created accounts are pre-verified
            'year_level' => $request->yearLevel,
            'block' => $request->block,
            'trust_score' => 100
        ]);

        return response()->json([
            'user' => $this->transformUser($user)
        ], 201);
    }

    public function update(Request $request)
    {
        $userId = $request->query('userId');
        if (!$userId) {
            return response()->json(['error' => 'User ID is required'], 400);
        }

        $u = User::find($userId);
        if (!$u) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'firstName' => 'sometimes|required|string|max:100',
            'lastName' => 'sometimes|required|string|max:100',
            'isActive' => 'sometimes|boolean',
            'role' => 'sometimes|required|in:student,custodian,instructor,superadmin,admin',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string',
            'middleName' => 'nullable|string|max:100',
            'studentNumber' => 'nullable|string|max:20|unique:users,student_number,' . $u->id,
            'program' => 'nullable|string|in:BSHM,BSTM',
            'enrollmentStatus' => 'nullable|string|in:Officially Enrolled,For Enlistment,Will Not Enroll,Dropped'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $updateData = [];
        if ($request->has('middleName')) $updateData['middle_name'] = $request->middleName;
        if ($request->has('studentNumber')) $updateData['student_number'] = $request->studentNumber ?: null;
        if ($request->has('program')) $updateData['program'] = $request->program;
        if ($request->has('enrollmentStatus')) $updateData['enrollment_status'] = $request->enrollmentStatus;
        if ($request->has('firstName')) $updateData['first_name'] = $request->firstName;
        if ($request->has('lastName')) $updateData['last_name'] = $request->lastName;
        if ($request->has('isActive')) $updateData['is_active'] = $request->isActive;
        if ($request->has('role')) $updateData['role'] = $request->role;
        if ($request->has('yearLevel')) $updateData['year_level'] = $request->yearLevel;
        if ($request->has('block')) $updateData['block'] = $request->block;

        $u->update($updateData);

        return response()->json([
            'user' => $this->transformUser($u)
        ]);
    }

    public function delete(Request $request)
    {
        $userId = $request->query('userId');
        if (!$userId) {
            return response()->json(['error' => 'User ID is required'], 400);
        }

        $u = User::find($userId);
        if (!$u) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $u->delete();

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully'
        ]);
    }

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'user_change' => [ChangeSignatures::class, 'users'],
        ], auth()->user());
    }

    // ==========================================
    // PROFILE MANAGEMENT (LOGGED-IN USER)
    // ==========================================

    public function getProfile()
    {
        $user = auth()->user();
        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'firstName' => 'required|string|max:100',
            'lastName' => 'required|string|max:100',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user->first_name = $request->firstName;
        $user->last_name = $request->lastName;
        $user->year_level = $request->yearLevel;
        $user->block = $request->block;
        $user->save();

        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function uploadProfilePhoto(Request $request)
    {
        $user = auth()->user();

        // Check if pre-uploaded profile photo details are provided (e.g. from SvelteKit BFF)
        if ($request->filled('profile_photo_url') && $request->filled('profile_photo_public_id')) {
            $validator = Validator::make($request->all(), [
                'profile_photo_url' => 'required|url',
                'profile_photo_public_id' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
            }

            // Delete old profile photo if exists and is different
            if ($user->profile_photo_public_id && $user->profile_photo_public_id !== $request->profile_photo_public_id) {
                StorageService::delete($user->profile_photo_public_id, 'profiles');
            }

            $user->profile_photo_url = $request->profile_photo_url;
            $user->profile_photo_public_id = $request->profile_photo_public_id;
            $user->save();

            return response()->json([
                'user' => $this->transformUser($user)
            ]);
        }

        // Otherwise fallback to standard file upload validation and processing
        $validator = Validator::make($request->all(), [
            'file' => 'required|image|max:5120' // Max 5MB
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $file = $request->file('file');

        // Delete old profile photo if exists
        if ($user->profile_photo_public_id) {
            StorageService::delete($user->profile_photo_public_id, 'profiles');
        }

        try {
            $uploadResult = StorageService::upload($file, 'profiles');
            
            $user->profile_photo_url = $uploadResult['url'];
            $user->profile_photo_public_id = $uploadResult['filename'];
            $user->save();

            return response()->json([
                'user' => $this->transformUser($user)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Upload failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function removeProfilePhoto()
    {
        $user = auth()->user();
        
        if ($user->profile_photo_public_id) {
            StorageService::delete($user->profile_photo_public_id, 'profiles');
        }

        $user->profile_photo_url = null;
        $user->profile_photo_public_id = null;
        $user->save();

        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function changePassword(Request $request)
    {
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'currentPassword' => 'required|string',
            // Same rule the profile and first-login forms show.
            'newPassword' => ['required', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
        ], [], ['newPassword' => 'new password']);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }

        if (!Hash::check($request->currentPassword, $user->password)) {
            return response()->json(['error' => 'Current password is incorrect'], 400);
        }

        // A starting password has to be replaced by a different one.
        if ($user->must_change_password && Hash::check($request->newPassword, $user->password)) {
            return response()->json(['error' => 'Choose a password different from the starting password.'], 400);
        }

        $user->password = Hash::make($request->newPassword);
        $user->must_change_password = false;
        $user->save();

        return response()->json(['success' => true]);
    }

    public function profileStream()
    {
        return new StreamedResponse(function () {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            echo "retry: 15000\n";
            echo "event: connected\n";
            echo "data: {}\n\n";
            flush();

            $hasMultipleWorkers = function_exists('pcntl_fork') && getenv('PHP_CLI_SERVER_WORKERS') && intval(getenv('PHP_CLI_SERVER_WORKERS')) > 1;
            if (php_sapi_name() !== 'cli-server' || $hasMultipleWorkers) {
                // Heartbeat
                $start = time();
                while (time() - $start < 30) {
                    echo ": keepalive\n\n";
                    flush();
                    sleep(10);
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
