<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Chat\ChatDirectoryService;
use App\Services\Chat\ChatMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiChatController extends Controller
{
    public function __construct(
        private ChatDirectoryService $directoryService,
        private ChatMessageService $messageService,
    ) {}

    /**
     * Ambil daftar kontak & grup terpaginasi (`GET /api/v1/contacts`).
     */
    public function contacts(Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $filter = (string) $request->query('filter', $request->query('role', 'all'));
        $query = (string) $request->query('q', $request->query('keyword', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(60, max(10, (int) $request->query('per_page', 40)));

        return response()->json(
            $this->directoryService->listApiContacts($currentUser, $filter, $query, $page, $perPage)
        );
    }

    /**
     * Ambil riwayat pesan DM atau Grup (`GET /api/v1/messages/{receiver_id}`).
     */
    public function messages(Request $request, string $receiver_id): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();
        $userId = $currentUser->chatIdentifier();

        if ($receiver_id === $userId) {
            return response()->json([
                'message' => 'Tidak dapat membuka percakapan dengan diri sendiri.',
            ], 422);
        }

        $afterId = max(0, (int) $request->query('after_id', 0));
        $beforeId = max(0, (int) $request->query('before_id', 0));
        $markReadOnly = $request->boolean('mark_read');

        // Saat dibuka tanpa cursor after_id/before_id, kembalikan maksimal 50 pesan terbaru secara kronologis
        $effectiveBeforeId = ($afterId === 0 && $beforeId === 0 && ! $markReadOnly)
            ? PHP_INT_MAX
            : $beforeId;

        if ($this->directoryService->isGroupIdentifier($receiver_id)) {
            $groupId = $this->directoryService->extractGroupId($receiver_id);
            $group = $this->directoryService->findAuthorizedGroup($groupId, $userId);
            $payload = $this->messageService->fetchGroupMessagesPayload(
                $group,
                $currentUser,
                $afterId,
                $effectiveBeforeId,
                $markReadOnly
            );

            return response()->json([
                'receiver_id' => 'group_'.$group->id,
                'channel_type' => 'group',
                'has_more' => (bool) ($payload['has_more'] ?? false),
                'messages' => $payload['messages'] ?? [],
            ]);
        }

        $this->directoryService->resolveDirectReceiver($receiver_id);
        $payload = $this->messageService->fetchDirectMessagesPayload(
            $receiver_id,
            $currentUser,
            $afterId,
            $effectiveBeforeId,
            $markReadOnly
        );

        return response()->json([
            'receiver_id' => $receiver_id,
            'channel_type' => 'dm',
            'has_more' => (bool) ($payload['has_more'] ?? false),
            'last_read_id' => (int) ($payload['last_read_id'] ?? 0),
            'messages' => $payload['messages'] ?? [],
        ]);
    }

    /**
     * Kirim pesan baru ke DM atau Grup (`POST /api/v1/messages/{receiver_id}`).
     */
    public function sendMessage(Request $request, string $receiver_id): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();
        $userId = $currentUser->chatIdentifier();

        if ($receiver_id === $userId) {
            return response()->json([
                'message' => 'Tidak dapat mengirim pesan ke diri sendiri.',
            ], 422);
        }

        if (! $request->has('message') && $request->has('body')) {
            $request->merge(['message' => $request->input('body')]);
        }

        $isGroupTarget = $this->directoryService->isGroupIdentifier($receiver_id);
        $replyTable = $isGroupTarget ? 'group_messages' : 'messages';

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'reply_to_id' => ['nullable', 'integer', 'exists:'.$replyTable.',id'],
        ], [
            'message.required' => 'Pesan tidak boleh kosong.',
            'message.max' => 'Pesan maksimal 5000 karakter.',
            'reply_to_id.exists' => 'Pesan yang dibalas tidak ditemukan.',
        ]);

        $replyToId = ! empty($validated['reply_to_id']) ? (int) $validated['reply_to_id'] : null;

        if ($isGroupTarget) {
            $groupId = $this->directoryService->extractGroupId($receiver_id);
            $group = $this->directoryService->findAuthorizedGroup($groupId, $userId);
            $formattedMessage = $this->messageService->sendGroupMessage(
                $group,
                $currentUser,
                $validated['message'],
                $replyToId
            );
        } else {
            $formattedMessage = $this->messageService->sendDirectMessage(
                $receiver_id,
                $currentUser,
                $validated['message'],
                $replyToId
            );
        }

        return response()->json([
            'status' => 'sent',
            'data' => $formattedMessage,
        ], 201);
    }
}
