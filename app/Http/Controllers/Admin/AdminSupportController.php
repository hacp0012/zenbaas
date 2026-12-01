<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\SupportReplyMail;
use App\Models\App;
use App\Models\PlatformSetting;
use App\Models\SupportMessage;
use App\Models\SupportMessageReply;
use App\Models\User;
use App\Services\DashboardRealtimeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AdminSupportController extends Controller
{
    public function __construct(
        public DashboardRealtimeService $dashboardRealtime,
    ) {}

    /**
     * Display the administrator internal messaging inbox and support configuration.
     */
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', 'all'));
        $category = trim((string) $request->query('category', 'all'));
        $unreadOnly = $request->boolean('unread', false);
        $selectedId = $request->integer('message', 0);

        if (! in_array($status, ['all', ...SupportMessage::STATUSES], true)) {
            $status = 'all';
        }

        if (! in_array($category, ['all', ...SupportMessage::CATEGORIES], true)) {
            $category = 'all';
        }

        $query = SupportMessage::query()
            ->with(['user:id,name,email', 'app:id,name'])
            ->withCount('replies')
            ->orderByRaw('CASE WHEN admin_read_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($category !== 'all') {
            $query->where('category', $category);
        }

        if ($unreadOnly) {
            $query->whereNull('admin_read_at');
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(subject) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(body) LIKE ?', [$like])
                    ->orWhereHas('user', function (Builder $userQuery) use ($like): void {
                        $userQuery->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                    });
            });
        }

        $paginator = $query->paginate(20)->withQueryString();

        $activeMessageModel = null;
        if ($selectedId > 0) {
            $activeMessageModel = SupportMessage::query()
                ->with(['user:id,name,email', 'app:id,name', 'replies.user:id,name,email,is_admin'])
                ->find($selectedId);

            if ($activeMessageModel instanceof SupportMessage && $activeMessageModel->admin_read_at === null) {
                $activeMessageModel->forceFill(['admin_read_at' => now()])->save();
            }
        } elseif ($paginator->isNotEmpty()) {
            /** @var SupportMessage $first */
            $first = $paginator->getCollection()->first();
            $activeMessageModel = SupportMessage::query()
                ->with(['user:id,name,email', 'app:id,name', 'replies.user:id,name,email,is_admin'])
                ->find($first->id);
        }

        $stats = [
            'total' => SupportMessage::query()->count(),
            'unread' => SupportMessage::query()->whereNull('admin_read_at')->count(),
            'open' => SupportMessage::query()->whereIn('status', [SupportMessage::STATUS_OPEN, SupportMessage::STATUS_IN_PROGRESS])->count(),
            'feature_requests' => SupportMessage::query()->where('category', SupportMessage::CATEGORY_FEATURE_REQUEST)->count(),
            'bug_reports' => SupportMessage::query()->where('category', SupportMessage::CATEGORY_BUG_REPORT)->count(),
        ];

        $items = $paginator->getCollection()->map(fn (SupportMessage $msg): array => [
            'id' => $msg->id,
            'category' => $msg->category,
            'priority' => $msg->priority,
            'status' => $msg->status,
            'subject' => $msg->subject,
            'body_preview' => mb_strimwidth($msg->body, 0, 110, '…'),
            'is_unread' => $msg->admin_read_at === null,
            'sent_via_email' => $msg->sent_via_email,
            'email_recipient' => $msg->email_recipient,
            'replies_count' => (int) ($msg->replies_count ?? 0),
            'sender' => $msg->user instanceof User ? [
                'id' => $msg->user->id,
                'name' => $msg->user->name,
                'email' => $msg->user->email,
            ] : null,
            'app_name' => $msg->app instanceof App ? $msg->app->name : null,
            'created_at' => $msg->created_at?->toIso8601String(),
            'updated_at' => $msg->updated_at?->toIso8601String(),
        ])->values()->all();

        return Inertia::render('admin/support/index', [
            'supportEmail' => PlatformSetting::supportEmail(),
            'stats' => $stats,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'category' => $category,
                'unread' => $unreadOnly,
            ],
            'messages' => [
                'items' => $items,
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
            ],
            'activeMessage' => $activeMessageModel instanceof SupportMessage
                ? $this->serializeActiveMessage($activeMessageModel)
                : null,
        ]);
    }

    /**
     * Reply to a client's support message and optionally send an e-mail copy to the client.
     */
    public function reply(Request $request, SupportMessage $supportMessage): RedirectResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
            'status' => ['sometimes', 'string', Rule::in(SupportMessage::STATUSES)],
            'notify_by_email' => ['sometimes', 'boolean'],
        ]);

        $replyBody = trim($validated['body']);

        $supportMessage->replies()->create([
            'user_id' => $admin->id,
            'is_admin_reply' => true,
            'body' => $replyBody,
        ]);

        $nextStatus = $validated['status'] ?? (
            $supportMessage->status === SupportMessage::STATUS_OPEN
                ? SupportMessage::STATUS_IN_PROGRESS
                : $supportMessage->status
        );

        $supportMessage->forceFill([
            'status' => $nextStatus,
            'admin_read_at' => now(),
            'client_read_at' => null,
        ])->save();

        $this->dashboardRealtime->notifySupportUpdated($supportMessage->user_id, $supportMessage->id, 'admin_reply');

        if ($request->boolean('notify_by_email', false)) {
            $supportMessage->loadMissing('user');
            $recipient = $supportMessage->user;

            if ($recipient instanceof User && $recipient->email !== '') {
                try {
                    Mail::to($recipient->email)->send(new SupportReplyMail(
                        supportMessage: $supportMessage,
                        replyBody: $replyBody,
                        adminName: $admin->name,
                        replyToAddress: PlatformSetting::supportEmail(),
                    ));

                    return redirect()
                        ->route('admin.support.index', ['message' => $supportMessage->id])
                        ->with('success', "Réponse envoyée et notifiée par e-mail à {$recipient->email}.");
                } catch (Throwable) {
                    return redirect()
                        ->route('admin.support.index', ['message' => $supportMessage->id])
                        ->with('warning', "Réponse enregistrée dans la messagerie, mais l'envoi e-mail vers {$recipient->email} a échoué.");
                }
            }
        }

        return redirect()
            ->route('admin.support.index', ['message' => $supportMessage->id])
            ->with('success', 'Réponse envoyée au client.');
    }

    /**
     * Update the workflow status of a support message.
     */
    public function updateStatus(Request $request, SupportMessage $supportMessage): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(SupportMessage::STATUSES)],
        ]);

        $supportMessage->forceFill([
            'status' => $validated['status'],
            'admin_read_at' => $supportMessage->admin_read_at ?? now(),
        ])->save();

        $this->dashboardRealtime->notifySupportUpdated($supportMessage->user_id, $supportMessage->id, 'status_updated');

        return back()->with('success', 'Statut du message mis à jour.');
    }

    /**
     * Toggle the read/unread state of a support message for the admin inbox.
     */
    public function toggleRead(SupportMessage $supportMessage): RedirectResponse
    {
        $isNowRead = $supportMessage->admin_read_at === null;

        $supportMessage->forceFill([
            'admin_read_at' => $isNowRead ? now() : null,
        ])->save();

        $this->dashboardRealtime->notifySupportUpdated($supportMessage->user_id, $supportMessage->id, 'read_toggled');

        return back()->with('success', $isNowRead ? 'Message marqué comme lu.' : 'Message marqué comme non lu.');
    }

    /**
     * Update the global support e-mail address directly from the admin support workspace.
     */
    public function updateSupportEmail(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'support_email' => ['nullable', 'string', 'email', 'max:255'],
        ]);

        $raw = $validated['support_email'] ?? null;
        $email = is_string($raw) && trim($raw) !== '' ? mb_strtolower(trim($raw)) : null;

        PlatformSetting::saveSettings([
            'support_email' => $email,
        ]);

        $message = $email !== null
            ? "Adresse e-mail de support configurée sur « {$email} »."
            : 'Adresse e-mail de support désactivée (seule la messagerie interne reste active).';

        return back()->with('success', $message);
    }

    /**
     * Permanently delete a support conversation.
     */
    public function destroy(SupportMessage $supportMessage): RedirectResponse
    {
        $clientUserId = $supportMessage->user_id;
        $messageId = $supportMessage->id;

        $supportMessage->delete();

        $this->dashboardRealtime->notifySupportUpdated($clientUserId, $messageId, 'deleted');

        return redirect()
            ->route('admin.support.index')
            ->with('success', 'Message supprimé de la messagerie.');
    }

    /**
     * Serialize a full support message with sender, app, and replies for the admin inbox.
     *
     * @return array<string, mixed>
     */
    private function serializeActiveMessage(SupportMessage $message): array
    {
        return [
            'id' => $message->id,
            'category' => $message->category,
            'priority' => $message->priority,
            'status' => $message->status,
            'subject' => $message->subject,
            'body' => $message->body,
            'is_unread' => $message->admin_read_at === null,
            'sent_via_email' => $message->sent_via_email,
            'email_recipient' => $message->email_recipient,
            'sender' => $message->user instanceof User ? [
                'id' => $message->user->id,
                'name' => $message->user->name,
                'email' => $message->user->email,
            ] : null,
            'app_name' => $message->app instanceof App ? $message->app->name : null,
            'created_at' => $message->created_at?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
            'replies' => $message->replies->map(fn (SupportMessageReply $reply): array => [
                'id' => $reply->id,
                'body' => $reply->body,
                'is_admin_reply' => $reply->is_admin_reply,
                'author_name' => $reply->user instanceof User ? $reply->user->name : 'Utilisateur',
                'created_at' => $reply->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
