<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Services\NotifyLkSmsService;
use App\Services\ServiceReminderSender;
use App\Support\BranchQuery;
use App\Support\BusinessTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ServiceReminderController extends Controller
{
    public function index(Request $request, ServiceReminderSender $reminders): JsonResponse
    {
        abort_unless($request->user()?->tenant?->business_type === BusinessTypes::GARAGE, 403);

        $request->validate([
            'include_sent' => ['nullable', 'boolean'],
        ]);

        $upcomingUntil = today()->subDays(ServiceReminderSender::DAYS_AFTER_SERVICE)->addDays(14);

        $rows = Bill::query()
            ->with(['customer:id,name,phone,sms_opt_in', 'vehicle:id,number_plate,make,model'])
            ->where('job_kind', Bill::JOB_KIND_SERVICE)
            ->whereNotNull('admission_date')
            ->whereNotIn('status', ['quotation', 'rejected'])
            ->whereDate('admission_date', '<=', $upcomingUntil)
            ->when(! $request->boolean('include_sent'), fn ($query) => $query->whereNull('service_reminder_sent_at'))
            ->tap(fn ($query) => BranchQuery::constrain($query))
            ->orderBy('admission_date')
            ->get()
            ->reject(fn (Bill $bill) => $reminders->hasNewerService($bill))
            ->values()
            ->map(function (Bill $bill) use ($reminders) {
                $bill->setAttribute('reminder_due_on', $reminders->reminderDueOn($bill)?->toDateString());
                $bill->setAttribute('reminder_is_due', $reminders->isDue($bill));

                return $bill;
            });

        return $this->moneyJson(['data' => $rows]);
    }

    public function send(Request $request, Bill $bill, ServiceReminderSender $reminders, NotifyLkSmsService $sms): JsonResponse
    {
        abort_unless($request->user()?->tenant?->business_type === BusinessTypes::GARAGE, 403);
        abort_unless($bill->job_kind === Bill::JOB_KIND_SERVICE, 422, 'Reminders are only for service jobs.');
        abort_if(in_array($bill->status, ['quotation', 'rejected'], true), 422, 'Reminders are not sent for quotations or rejected jobs.');
        abort_unless($bill->admission_date, 422, 'This job has no service date.');
        abort_if($reminders->hasNewerService($bill), 422, 'This vehicle already has a newer service job.');

        $bill->loadMissing(['customer', 'tenant', 'vehicle']);
        $phone = $bill->customer?->phone;
        if (! filled($phone)) {
            return response()->json(['message' => 'This bill has no customer phone number.'], 422);
        }
        if ($bill->customer && $bill->customer->sms_opt_in === false) {
            return response()->json(['message' => 'This customer has opted out of SMS.'], 422);
        }

        $message = $reminders->message($bill);
        $whatsapp = $reminders->whatsappUrl($phone, $message);
        $channel = $request->string('channel', 'sms')->toString();

        if ($channel === 'whatsapp') {
            $reminders->markSent($bill);

            return response()->json([
                'message' => 'WhatsApp reminder ready.',
                'whatsapp_url' => $whatsapp,
                'service_reminder_sent_at' => $bill->service_reminder_sent_at,
            ]);
        }

        try {
            $reminders->sendSms($bill);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => '50-day service reminder sent by SMS.',
            'whatsapp_url' => $whatsapp,
            'to' => $sms->normalizePhone($phone),
            'service_reminder_sent_at' => $bill->fresh()->service_reminder_sent_at,
        ]);
    }
}
