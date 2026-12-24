<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\NotifyLkSmsService;
use App\Services\ServiceReminderSender;
use Illuminate\Console\Command;
use RuntimeException;

class SendServiceRemindersCommand extends Command
{
    protected $signature = 'service-reminders:send';

    protected $description = 'SMS garage customers 50 days after a service job.';

    public function handle(NotifyLkSmsService $sms, ServiceReminderSender $reminders): int
    {
        if (! $sms->configured()) {
            $this->warn('Notify.lk SMS is not configured.');

            return self::SUCCESS;
        }

        $sent = 0;

        $bills = $reminders->dueQuery(true)
            ->with(['customer', 'tenant.features', 'vehicle'])
            ->whereNull('service_reminder_sent_at')
            ->get();

        foreach ($bills as $bill) {
            $tenant = $bill->tenant;
            if (! $reminders->tenantCanSend($tenant instanceof Tenant ? $tenant : null)) {
                continue;
            }
            if ($reminders->hasNewerService($bill)) {
                continue;
            }

            $phone = $bill->customer?->phone;
            if (! filled($phone) || $bill->customer?->sms_opt_in === false) {
                continue;
            }

            try {
                $reminders->sendSms($bill);
                $sent++;
                $this->info("Sent reminder for bill {$bill->bill_number}");
            } catch (RuntimeException $exception) {
                $this->warn("Skipped {$bill->bill_number}: {$exception->getMessage()}");
            }
        }

        $this->info($sent.' reminder(s) sent.');

        return self::SUCCESS;
    }
}
