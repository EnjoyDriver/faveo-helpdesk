<?php

namespace App\Listeners;

use App\Events\FaveoAfterReply;
use App\Model\helpdesk\Ticket\Tickets;
use App\Services\WhatsAppService;

/**
 * Deliberately NOT ShouldQueue: queueing a listener makes Laravel serialize the
 * event before running it, even on the sync driver, and FaveoAfterReply carries
 * the live Request object -- which holds closures and throws "Serialization of
 * 'Closure' is not allowed". That breaks the whole listener chain for a reply,
 * including the platform sync, and no try/catch inside a handler can catch it.
 */
class SendWhatsAppNotifications
{
    public function __construct(
        protected WhatsAppService $whatsAppService
    ) {
    }

    /** Tells the ticket owner and the main platform's admins. */
    public function handleTicketCreated(array|Tickets $data): void
    {
        $ticket = $data instanceof Tickets ? $data : $data['ticket'] ?? null;
        if (! $ticket) {
            return;
        }

        try {
            /*
             * after.ticket.created fires more than once per ticket. Send only
             * on the first fire. add() is atomic: it writes the key only if
             * absent and returns false when it already exists.
             */
            $guardKey = 'wa_ticket_created_'.$ticket->ticket_number;
            if (! \Cache::add($guardKey, true, now()->addHours(6))) {
                return;
            }

            $owner = $ticket->user;
            $ownerPhone = $this->ownerPhone($owner);
            $ownerName = $owner ? $owner->name() : '';

            $ownerMessage = "تم إنشاء تذكرتك رقم {$ticket->ticket_number} بنجاح";
            // Same wording as the driving app's own alert.
            $adminMessage = "تم إنشاء تذكرة جديدة بواسطة {$ownerName} برقم {$ownerPhone}";

            $this->afterResponse(function () use ($ownerPhone, $ownerMessage, $adminMessage) {
                if ($ownerPhone) {
                    $this->deliver($ownerPhone, $ownerMessage);
                }

                foreach ($this->adminPhones() as $phone) {
                    $this->deliver($phone, $adminMessage);
                }
            });
        } catch (\Throwable $e) {
            \Log::error('whatsapp ticket created notification failed: '.$e->getMessage());
        }
    }

    /** Tells the ticket owner that support has replied. */
    public function handleTicketReply(FaveoAfterReply $event): void
    {
        /*
         * The two places that fire this event disagree on the argument order,
         * so the ticket is resolved by type rather than by position.
         */
        try {
            $ticket = $this->firstOfType($event, Tickets::class);
            $phone = $ticket ? $this->ownerPhone($ticket->user) : null;
            if (! $phone) {
                return;
            }

            $message = "تم الرد على تذكرتك رقم {$ticket->ticket_number}";
            $this->afterResponse(fn () => $this->deliver($phone, $message));
        } catch (\Throwable $e) {
            /*
             * A notification is not worth losing a reply over: listeners run in
             * a chain, so anything thrown here would stop the ones after it.
             */
            \Log::error('whatsapp reply notification failed: '.$e->getMessage());
        }
    }

    /** Resolve an event argument by type rather than by position. */
    protected function firstOfType(FaveoAfterReply $event, string $class)
    {
        foreach ([$event->para1, $event->para2, $event->para3, $event->para4, $event->para5, $event->para6] as $para) {
            if ($para instanceof $class) {
                return $para;
            }
        }

        return null;
    }

    /**
     * Run once the response has been sent, so a slow gateway or platform does
     * not keep the person creating or answering the ticket waiting.
     */
    protected function afterResponse(\Closure $callback): void
    {
        app()->terminating(function () use ($callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                \Log::error('whatsapp notification failed: '.$e->getMessage());
            }
        });
    }

    protected function deliver(string $phone, string $message): void
    {
        if (! $this->whatsAppService->send($phone, $message)) {
            \Log::warning('whatsapp message not delivered to number ending '.substr($phone, -4));
        }
    }

    /** Admin numbers from the JSON list in config/whatsapp_admins.json. */
    protected function adminPhones(): array
    {
        $admins = json_decode((string) @file_get_contents(config('whatsapp.admins_file')), true);

        if (! is_array($admins)) {
            \Log::error('whatsapp admins file missing or not valid JSON');

            return [];
        }

        $phones = array_map(fn ($admin) => preg_replace('/\D/', '', (string) ($admin['phone'] ?? '')), $admins);

        return array_values(array_unique(array_filter($phones)));
    }

    /** The owner's number as country code + local number, digits only. */
    protected function ownerPhone($user): ?string
    {
        if (! $user) {
            return null;
        }

        $phone = preg_replace('/\D/', '', (string) ($user->mobile ?: $user->phone_number));
        $code = ltrim(preg_replace('/\D/', '', (string) $user->country_code), '0');

        if (str_starts_with($phone, '00')) {
            $phone = substr($phone, 2);
        }
        if ($code !== '' && str_starts_with($phone, $code)) {
            $phone = substr($phone, strlen($code));
        }

        $phone = ltrim($phone, '0');

        return $phone === '' ? null : $code.$phone;
    }
}
