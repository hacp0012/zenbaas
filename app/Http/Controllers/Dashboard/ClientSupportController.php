<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Mail\SupportMessageMail;
use App\Models\App;
use App\Models\PlatformSetting;
use App\Models\SupportMessage;
use App\Models\SupportMessageReply;
use App\Models\User;
use App\Services\DashboardRealtimeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ClientSupportController extends Controller
{
    public function __construct(
        public DashboardRealtimeService $dashboardRealtime,
    ) {}

    /**
     * Display the client support center, email contact form, and internal messaging threads.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->is_admin) {
            return redirect()->route('admin.support.index');
        }

        $status = trim((string) $request->query('status', 'all'));
        if (! in_array($status, ['all', ...SupportMessage::STATUSES], true)) {
            $status = 'all';
        }

        $selectedId = $request->integer('message', 0);
        $preselectedAppId = trim((string) $request->query('app', ''));

        $query = $user->supportMessages()
            ->with(['app:id,name'])
            ->withCount('replies')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $messages = $query->get();

        $activeMessageModel = null;
        if ($selectedId > 0) {
            $activeMessageModel = $user->supportMessages()
                ->with(['app:id,name', 'replies.user:id,name,email,is_admin'])
                ->find($selectedId);

            if ($activeMessageModel instanceof SupportMessage && $activeMessageModel->client_read_at === null) {
                $activeMessageModel->forceFill(['client_read_at' => now()])->save();
            }
        } elseif ($messages->isNotEmpty()) {
            $firstId = (int) $messages->first()->id;
            $activeMessageModel = $user->supportMessages()
                ->with(['app:id,name', 'replies.user:id,name,email,is_admin'])
                ->find($firstId);
        }

        $apps = $user->apps()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (App $app): array => [
                'id' => $app->id,
                'name' => $app->name,
            ])
            ->values()
            ->all();

        $validPreselectedAppId = collect($apps)->contains('id', $preselectedAppId)
            ? $preselectedAppId
            : '';

        $stats = [
            'total' => $user->supportMessages()->count(),
            'unread' => $user->supportMessages()
                ->whereNull('client_read_at')
                ->whereHas('replies')
                ->count(),
            'open' => $user->supportMessages()
                ->whereIn('status', [SupportMessage::STATUS_OPEN, SupportMessage::STATUS_IN_PROGRESS])
                ->count(),
            'resolved' => $user->supportMessages()
                ->whereIn('status', [SupportMessage::STATUS_RESOLVED, SupportMessage::STATUS_CLOSED])
                ->count(),
        ];

        return Inertia::render('client/support/index', [
            'supportEmail' => PlatformSetting::supportEmail(),
            'apps' => $apps,
            'preselectedAppId' => $validPreselectedAppId,
            'stats' => $stats,
            'filters' => [
                'status' => $status,
            ],
            'messages' => $messages->map(fn (SupportMessage $msg): array => [
                'id' => $msg->id,
                'category' => $msg->category,
                'priority' => $msg->priority,
                'status' => $msg->status,
                'subject' => $msg->subject,
                'body_preview' => mb_strimwidth($msg->body, 0, 110, '…'),
                'app_name' => $msg->app instanceof App ? $msg->app->name : null,
                'sent_via_email' => $msg->sent_via_email,
                'email_recipient' => $msg->email_recipient,
                'replies_count' => (int) ($msg->replies_count ?? 0),
                'has_unread_reply' => $msg->client_read_at === null && (int) ($msg->replies_count ?? 0) > 0,
                'created_at' => $msg->created_at?->toIso8601String(),
                'updated_at' => $msg->updated_at?->toIso8601String(),
            ])->values()->all(),
            'activeMessage' => $activeMessageModel instanceof SupportMessage
                ? $this->serializeActiveMessage($activeMessageModel)
                : null,
        ]);
    }

    /**
     * Store a new internal support message / feature request and optionally send it by e-mail.
     */
    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->is_admin) {
            abort(403);
        }

        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(SupportMessage::CATEGORIES)],
            'priority' => ['required', 'string', Rule::in(SupportMessage::PRIORITIES)],
            'app_id' => ['nullable', 'string'],
            'subject' => ['required', 'string', 'min:3', 'max:160'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
            'send_email' => ['sometimes', 'boolean'],
        ]);

        $app = null;
        if (! empty($validated['app_id'])) {
            $app = $user->apps()->where('id', $validated['app_id'])->first();
            if (! $app instanceof App) {
                return back()->withErrors(['app_id' => 'Application sélectionnée introuvable.']);
            }
        }

        $supportEmail = PlatformSetting::supportEmail();
        $wantsEmail = $request->boolean('send_email', false);

        $message = $user->supportMessages()->create([
            'app_id' => $app?->id,
            'category' => $validated['category'],
            'priority' => $validated['priority'],
            'status' => SupportMessage::STATUS_OPEN,
            'subject' => trim($validated['subject']),
            'body' => trim($validated['body']),
            'sent_via_email' => false,
            'email_recipient' => null,
            'admin_read_at' => null,
            'client_read_at' => now(),
        ]);

        $this->dashboardRealtime->notifySupportUpdated($user->id, $message->id, 'created');
        $this->dashboardRealtime->notifyAdminSupervision('support.created', ['message_id' => $message->id]);

        if ($wantsEmail && $supportEmail !== null) {
            try {
                Mail::to($supportEmail)->send(new SupportMessageMail(
                    supportMessage: $message,
                    senderName: $user->name,
                    senderEmail: $user->email,
                    appName: $app?->name,
                ));

                $message->forceFill([
                    'sent_via_email' => true,
                    'email_recipient' => $supportEmail,
                ])->save();

                return redirect()
                    ->route('dashboard.support.index', ['message' => $message->id])
                    ->with('success', "Message enregistré dans la messagerie et transmis par e-mail à {$supportEmail}.");
            } catch (Throwable) {
                return redirect()
                    ->route('dashboard.support.index', ['message' => $message->id])
                    ->with('warning', "Votre message a été enregistré dans la messagerie interne, mais l'envoi e-mail vers {$supportEmail} a échoué (vérifiez la configuration SMTP).");
            }
        }

        return redirect()
            ->route('dashboard.support.index', ['message' => $message->id])
            ->with('success', 'Votre message a bien été transmis à l\'administrateur.');
    }

    /**
     * Post a client follow-up reply on their own support thread.
     */
    public function reply(Request $request, SupportMessage $supportMessage): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($supportMessage->user_id !== $user->id) {
            abort(404);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
        ]);

        $supportMessage->replies()->create([
            'user_id' => $user->id,
            'is_admin_reply' => false,
            'body' => trim($validated['body']),
        ]);

        $supportMessage->forceFill([
            'status' => $supportMessage->status === SupportMessage::STATUS_CLOSED
                ? SupportMessage::STATUS_OPEN
                : $supportMessage->status,
            'admin_read_at' => null,
            'client_read_at' => now(),
        ])->save();

        $this->dashboardRealtime->notifySupportUpdated($user->id, $supportMessage->id, 'client_reply');
        $this->dashboardRealtime->notifyAdminSupervision('support.reply', ['message_id' => $supportMessage->id]);

        return redirect()
            ->route('dashboard.support.index', ['message' => $supportMessage->id])
            ->with('success', 'Réponse envoyée.');
    }

    /**
     * Serialize a full support message with replies for the client view.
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
            'app_name' => $message->app instanceof App ? $message->app->name : null,
            'sent_via_email' => $message->sent_via_email,
            'email_recipient' => $message->email_recipient,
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
