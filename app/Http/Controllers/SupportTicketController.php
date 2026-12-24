<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\Carbon;
use DB;
use App\Services\AiChatService;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class SupportTicketController extends Controller
{
    /** Subject the Help page gives a chat opened with "Message a person". */
    private const PERSON_SUBJECT = 'Direct support request';

    /** The support desk answers every ticket: the superadmin and admins. */
    public const DESK_ROLES = ['superadmin', 'admin'];

    public static function isDesk($user): bool
    {
        return $user && in_array($user->role, self::DESK_ROLES, true);
    }

    /**
     * @param \App\Models\SupportTicket|\stdClass $ticket
     * @return array
     */
    private function transformTicket($ticket)
    {
        $student = $ticket->student;
        
        return [
            'id' => (string) $ticket->id,
            'studentId' => (string) $ticket->student_id,
            'ownerRole' => $ticket->owner_role,
            'studentName' => $student ? $student->first_name . ' ' . $student->last_name : 'Unknown Student',
            'studentEmail' => $student ? $student->email : '',
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'lastMessageAt' => $ticket->last_message_at ? $ticket->last_message_at->toIso8601String() : null,
            'unreadBySuperadmin' => (int) $ticket->unread_by_superadmin,
            'unreadByStudent' => (int) $ticket->unread_by_student,
            'createdAt' => $ticket->created_at->toIso8601String(),
            'updatedAt' => $ticket->updated_at->toIso8601String(),
            'messages' => $ticket->messages->map(fn($m) => [
                'id' => (string) $m->id,
                'sender' => $m->sender,
                'senderId' => (string) $m->sender_id,
                'senderName' => $m->sender_name,
                'body' => $m->body,
                'sentAt' => $m->sent_at ? $m->sent_at->toIso8601String() : null
            ])->toArray()
        ];
    }

    public function getTickets(Request $request)
    {
        $user = auth()->user();
        $query = SupportTicket::query()->with(['student', 'messages']);

        // The desk sees every ticket; everyone else sees their own.
        if (!self::isDesk($user)) {
            $query->where('student_id', $user->id);
        }

        $tickets = $query->orderBy('last_message_at', 'desc')->get();

        return response()->json([
            'tickets' => $tickets->map(fn($t) => $this->transformTicket($t))
        ]);
    }

    public function createTicket(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'subject' => 'required|string|max:255',
            'message' => 'required|string'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $now = Carbon::now();

        $ticket = SupportTicket::create([
            'student_id' => $user->id,
            'owner_role' => $user->role,
            'subject' => $request->subject,
            'status' => 'open',
            'last_message_at' => $now,
            'unread_by_superadmin' => 1,
            'unread_by_student' => 0
        ]);

        SupportTicketMessage::create([
            'support_ticket_id' => $ticket->id,
            'sender' => $user->role === 'superadmin' ? 'superadmin' : 'student',
            'sender_id' => $user->id,
            'sender_name' => $user->first_name . ' ' . $user->last_name,
            'body' => $request->message,
            'sent_at' => $now
        ]);

        return response()->json($this->transformTicket($ticket), 201);
    }

    public function updateTicket(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ticketId' => 'required|integer|exists:support_tickets,id',
            'markRead' => 'sometimes|boolean',
            'message' => 'sometimes|string',
            'status' => 'sometimes|string|in:open,in_progress,resolved,closed'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $ticket = SupportTicket::with(['student', 'messages'])->find($request->ticketId);
        $user = auth()->user();
        $now = Carbon::now();

        // A ticket is between its owner and the support desk (superadmin
        // and admins). A desk member's reply is stored on the desk side
        // (sender 'superadmin') under their own name.
        if (!$ticket) {
            return response()->json(['error' => 'Ticket not found'], 404);
        }
        $owner = (string) $ticket->student_id === (string) $user->id;
        if (!self::isDesk($user) && !$owner) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $asDesk = self::isDesk($user) && !$owner;

        if ($request->boolean('markRead', false)) {
            if ($asDesk || $user->role === 'superadmin') {
                $ticket->unread_by_superadmin = 0;
            } else {
                $ticket->unread_by_student = 0;
            }
            $ticket->save();
        }

        if ($request->filled('status')) {
            $ticket->status = $request->status;
            $ticket->save();
        }

        if ($request->filled('message')) {
            $deskSide = $asDesk || $user->role === 'superadmin';
            SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'sender' => $deskSide ? 'superadmin' : 'student',
                'sender_id' => $user->id,
                'sender_name' => $user->first_name . ' ' . $user->last_name,
                'body' => $request->message,
                'sent_at' => $now
            ]);

            $ticket->last_message_at = $now;
            if ($deskSide) {
                $ticket->unread_by_student += 1;
            } else {
                $ticket->unread_by_superadmin += 1;
                // Auto transition back to open/in_progress on user message
                if ($ticket->status === 'resolved' || $ticket->status === 'closed') {
                    $ticket->status = 'open';
                }
            }
            $ticket->save();
        }

        // Messages were loaded before the reply was saved.
        $ticket->load('messages');

        return response()->json($this->transformTicket($ticket));
    }

    public function aiReply(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ticketId' => 'required|integer|exists:support_tickets,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid ticket ID'], 400);
        }

        $ticket = SupportTicket::with(['student', 'messages'])->find($request->ticketId);
        $user = auth()->user();

        // Same rule as updateTicket: only the owner or the support desk.
        if (!$ticket) {
            return response()->json(['error' => 'Ticket not found'], 404);
        }
        if (!$user || (!self::isDesk($user) && (string) $ticket->student_id !== (string) $user->id)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        // Ensure last message was not from superadmin
        $lastMsg = $ticket->messages->last();
        // A chat opened with "Message a person" waits for a person, not ARIA.
        if (!$lastMsg || $lastMsg->sender === 'superadmin' || $ticket->subject === self::PERSON_SUBJECT) {
            return response()->json([
                'success' => true,
                'message' => 'No AI reply needed',
                'ticket' => $this->transformTicket($ticket)
            ]);
        }

        $aiReplyText = null;
        $key = env('GEMINI_API_KEY');
        $model = env('GOOGLE_AI_MODEL', 'gemini-1.5-flash');

        if ($key) {
            try {
                $contents = [];
                $snapshot = null;
                if ($ticket->student_id && $ticket->owner_role) {
                    $snapshot = AiChatService::buildUserContextSnapshot($ticket->student_id, $ticket->owner_role);
                }
                $systemInstruction = AiChatService::getSystemInstruction($ticket->owner_role ?? 'student', $snapshot);
                
                $contents[] = [
                    'role' => 'user',
                    'parts' => [['text' => "System Instructions: " . $systemInstruction]]
                ];
                $contents[] = [
                    'role' => 'model',
                    'parts' => [['text' => "Understood. I will act as ARIA and help the user with culinary laboratory borrow management."]]
                ];

                foreach ($ticket->messages as $msg) {
                    $role = ($msg->sender === 'superadmin' && $msg->sender_name === 'ARIA') ? 'model' : 'user';
                    $contents[] = [
                        'role' => $role,
                        'parts' => [['text' => $msg->sender_name . ": " . $msg->body]]
                    ];
                }

                $response = Http::timeout(15)->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$key}", [
                    'contents' => $contents
                ]);

                if ($response->successful()) {
                    $aiReplyText = $response->json('candidates.0.content.parts.0.text');
                } else {
                    \Log::error('Gemini API failed in support reply: ' . $response->body());
                }
            } catch (\Exception $e) {
                \Log::error('Gemini API exception in support reply: ' . $e->getMessage());
            }
        }

        // Fallback response if AI is not set up or fails
        if (!$aiReplyText) {
            $userMsg = strtolower($lastMsg->body);
            if (str_contains($userMsg, 'borrow') || str_contains($userMsg, 'request')) {
                $aiReplyText = "To borrow equipment, head to the Equipment Catalog, add items to your request, select your class code and dates, and submit it. Your instructor will need to approve it first.";
            } elseif (str_contains($userMsg, 'obligation') || str_contains($userMsg, 'damage') || str_contains($userMsg, 'lost') || str_contains($userMsg, 'miss')) {
                $aiReplyText = "If you have lost or damaged equipment, a replacement obligation is issued. You will need to replace the items or coordinate with the custodian to resolve the balance.";
            } elseif (str_contains($userMsg, 'class') || str_contains($userMsg, 'code')) {
                $aiReplyText = "Class codes connect your requests to your courses. You can enroll in a class code under your profile or student home page using the code provided by your instructor.";
            } else {
                $aiReplyText = "Hi! I am ARIA, your AI support assistant. I have logged your message. If you'd like to speak with a human support agent directly, please click the 'Message a person' button above.";
            }
        }

        // Save AI reply message
        $now = Carbon::now();
        SupportTicketMessage::create([
            'support_ticket_id' => $ticket->id,
            'sender' => 'superadmin',
            'sender_id' => User::where('role', 'superadmin')->first()?->id ?? 1,
            'sender_name' => 'ARIA',
            'body' => $aiReplyText,
            'sent_at' => $now
        ]);

        $ticket->last_message_at = $now;
        $ticket->unread_by_student += 1;
        $ticket->save();

        return response()->json([
            'success' => true,
            // load() again: the messages read above do not have ARIA's reply yet.
            'ticket' => $this->transformTicket($ticket->load('messages'))
        ]);
    }

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'support_change' => [ChangeSignatures::class, 'supportTickets'],
        ], auth()->user());
    }
}
